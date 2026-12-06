<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Http\Resources\SsoClientResource;
use App\Models\SsoClient;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Issue #20, S3: the client secret must not be persisted in plaintext, and the
 * comparison must be constant-time.
 *
 * The assertions target observable effects, not the storage layout: the
 * persisted column holds no plaintext, the correct secret still authenticates,
 * a wrong secret is rejected with the existing contract, and a row written
 * before the change keeps working and is cleaned up on first use.
 */
class ClientSecretHashingTest extends TestCase
{
    use RefreshDatabase;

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

    private function persistedSecret(string $clientId): ?string
    {
        $row = DB::table('sso_clients')->where('client_id', $clientId)->first();

        return $row?->client_secret;
    }

    public function test_client_secret_is_not_persisted_in_plaintext(): void
    {
        $this->makeClient();

        $this->assertNull(
            $this->persistedSecret('machine-app'),
            'The client secret is still stored in plaintext.',
        );
    }

    public function test_correct_client_secret_authenticates(): void
    {
        $this->makeClient();

        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'machine-app',
            'client_secret' => 'super-secret-value',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['token', 'token_type', 'expires_in']);
    }

    public function test_wrong_client_secret_is_rejected_with_the_existing_contract(): void
    {
        $this->makeClient();

        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'machine-app',
            'client_secret' => 'not-the-secret',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('code', ApiError::CLIENT_INVALID_CREDENTIALS);
    }

    public function test_legacy_plaintext_client_still_authenticates_and_is_upgraded(): void
    {
        // A row written before the change: the secret sits in the column.
        DB::table('sso_clients')->insert([
            'name' => 'Legacy App',
            'client_id' => 'legacy-app',
            'client_secret' => 'legacy-secret-value',
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => json_encode(['https://example.com']),
            'grant_types' => json_encode(['client_credentials']),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'legacy-app',
            'client_secret' => 'legacy-secret-value',
        ]);

        $response->assertOk();

        $this->assertNull(
            $this->persistedSecret('legacy-app'),
            'The legacy plaintext secret survived a successful authentication.',
        );
    }

    public function test_legacy_plaintext_client_with_wrong_secret_is_rejected(): void
    {
        DB::table('sso_clients')->insert([
            'name' => 'Legacy App',
            'client_id' => 'legacy-app',
            'client_secret' => 'legacy-secret-value',
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => json_encode(['https://example.com']),
            'grant_types' => json_encode(['client_credentials']),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'legacy-app',
            'client_secret' => 'wrong-secret-value',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('code', ApiError::CLIENT_INVALID_CREDENTIALS);
    }

    public function test_client_without_secret_stays_public(): void
    {
        $client = $this->makeClient(['client_secret' => null]);

        $this->assertTrue($client->isPublic());
    }

    public function test_admin_resource_never_exposes_the_secret(): void
    {
        $client = $this->makeClient();

        $resource = (new SsoClientResource($client))->resolve(request());

        $this->assertIsArray($resource);
        $this->assertArrayNotHasKey('client_secret', $resource);
        $this->assertArrayNotHasKey('client_secret_hash', $resource);
    }
}
