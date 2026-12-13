<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\Role;
use App\Models\SsoClient;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #50, S2 and S4: a backend that holds a client registration has to be
 * able to resolve the roles of an authenticated user over a service-to-service
 * channel, without depending on a browser-held DPoP key.
 *
 * The assertions go through the public interface: the token endpoint issues
 * the service credential, the service endpoint answers the role query, and
 * every refusal keeps the existing error contract. The service credential
 * carries no `cnf` claim, so these requests travel without a DPoP proof and
 * prove that the service path does not need the browser key.
 */
class ServiceRoleResolutionTest extends TestCase
{
    use RefreshDatabase;
    use TestCaseHelpers;

    private function makeClient(array $overrides = []): SsoClient
    {
        return SsoClient::create(array_merge([
            'name' => 'Machine App',
            'client_id' => 'machine-app',
            'client_secret' => 'super-secret-value',
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => ['https://example.com'],
            'grant_types' => ['client_credentials'],
            'active' => true,
        ], $overrides));
    }

    private function serviceToken(SsoClient $client): string
    {
        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->client_id,
            'client_secret' => 'super-secret-value',
        ]);

        $response->assertOk();

        $token = $response->json('token');

        $this->assertIsString($token);

        return $token;
    }

    private function userWithRole(string $slug = 'editor'): User
    {
        $user = $this->createUser(['name' => 'Service User']);

        $role = Role::firstOrCreate(
            ['slug' => $slug],
            [
                'name' => 'Editor',
                'description' => 'Can edit content',
                'is_protected' => false,
            ]
        );

        $user->roles()->attach($role->id, ['sso_client_id' => null]);

        return $user->fresh();
    }

    public function test_a_client_credential_can_read_the_roles_of_a_user(): void
    {
        $client = $this->makeClient();
        $user = $this->userWithRole('editor');

        $response = $this->withToken($this->serviceToken($client))
            ->getJson("/api/users/{$user->id}/roles");

        $response->assertOk();
        $response->assertJsonPath('roles.0.slug', 'editor');
        $response->assertJsonStructure([
            'roles' => [['id', 'name', 'slug', 'description', 'is_protected']],
        ]);
    }

    public function test_a_user_token_is_refused_on_the_service_endpoint(): void
    {
        $user = $this->userWithRole('editor');

        $response = $this->withToken($this->loginTokenFor($user))
            ->getJson("/api/users/{$user->id}/roles");

        $response->assertStatus(403);
        $response->assertJsonPath('code', ApiError::AUTH_FORBIDDEN);
    }

    public function test_an_unknown_user_is_reported_with_the_existing_contract(): void
    {
        $client = $this->makeClient();

        $response = $this->withToken($this->serviceToken($client))
            ->getJson('/api/users/999999/roles');

        $response->assertStatus(404);
        $response->assertJsonPath('code', ApiError::AUTH_USER_NOT_FOUND);
    }

    public function test_a_request_without_a_token_is_refused(): void
    {
        $response = $this->getJson('/api/users/1/roles');

        $response->assertStatus(401);
        $response->assertJsonPath('code', ApiError::AUTH_TOKEN_MISSING);
    }

    public function test_the_me_endpoint_keeps_its_role_shape(): void
    {
        // The service endpoint and `/me` answer the same role set with the
        // same keys: the package reads `slug` and `name`, and the SSO is the
        // only source of truth for both shapes.
        $user = $this->userWithRole('editor');

        $response = $this->withToken($this->loginTokenFor($user))->getJson('/api/me');

        $response->assertOk();

        $role = $response->json('roles.0');

        $this->assertIsArray($role);
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'slug', 'description', 'is_protected'],
            array_keys($role),
        );
    }
}
