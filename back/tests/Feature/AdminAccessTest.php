<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Http\Middleware\IsAdmin;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * S3 — the `IsAdmin` gate on its own.
 *
 * The gate is exercised directly (so every branch of the middleware is
 * observable) and through the public HTTP interface (so the wiring is
 * observable too).
 */
class AdminAccessTest extends TestCase
{
    use RefreshDatabase;
    use TestCaseHelpers;

    public function test_gate_lets_an_admin_through(): void
    {
        $admin = $this->createAdminUser();

        [$status, $body] = $this->runGate($admin->id);

        $this->assertSame(200, $status);
        $this->assertSame(['passed' => true], $body);
    }

    public function test_gate_refuses_a_non_admin(): void
    {
        $user = $this->createNonAdminUser();

        [$status, $body] = $this->runGate($user->id);

        $this->assertSame(403, $status);
        $this->assertSame([
            'code' => ApiError::AUTH_FORBIDDEN,
            'message' => 'Forbidden - admin role required',
        ], $body);
    }

    public function test_gate_refuses_an_unauthenticated_request(): void
    {
        [$status, $body] = $this->runGate(null);

        $this->assertSame(401, $status);
        $this->assertSame([
            'code' => ApiError::AUTH_UNAUTHENTICATED,
            'message' => 'Unauthorized',
        ], $body);
    }

    public function test_gate_reports_a_user_that_no_longer_exists(): void
    {
        [$status, $body] = $this->runGate(999999);

        $this->assertSame(404, $status);
        $this->assertSame([
            'code' => ApiError::AUTH_USER_NOT_FOUND,
            'message' => 'User not found',
        ], $body);
    }

    public function test_admin_route_group_allows_an_admin_over_http(): void
    {
        $token = $this->loginTokenFor($this->createAdminUser());

        $this->withToken($token)
            ->getJson('/api/admin/users')
            ->assertOk();
    }

    public function test_admin_route_group_refuses_a_non_admin_over_http(): void
    {
        $token = $this->loginTokenFor($this->createNonAdminUser());

        $this->withToken($token)
            ->getJson('/api/admin/users')
            ->assertStatus(403)
            ->assertExactJson([
                'code' => ApiError::AUTH_FORBIDDEN,
                'message' => 'Forbidden - admin role required',
            ]);
    }

    public function test_admin_route_group_refuses_an_unauthenticated_request_over_http(): void
    {
        // Without a bearer token the JWT middleware answers first: the
        // admin gate never runs, and the request is rejected as
        // unauthenticated.
        $this->getJson('/api/admin/users')
            ->assertStatus(401)
            ->assertExactJson([
                'code' => ApiError::AUTH_TOKEN_MISSING,
                'message' => 'Token no proporcionado',
            ]);
    }

    /**
     * Run the `IsAdmin` middleware in isolation.
     *
     * @param  int|null  $ssoUserId  The user id the JWT middleware would have
     *                               put on the request; null means "no token".
     */
    private function runGate(?int $ssoUserId): array
    {
        $request = Request::create('/api/admin/users', 'GET');

        if ($ssoUserId !== null) {
            $request->merge(['sso_user_id' => $ssoUserId]);
        }

        $response = (new IsAdmin)->handle($request, fn () => response()->json(['passed' => true]));

        return [$response->getStatusCode(), $response->getData(true)];
    }
}
