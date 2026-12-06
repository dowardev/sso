<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\OAuthAuthCode;
use App\Models\SsoClient;
use App\Models\User;
use App\Services\OAuth2Service;
use App\Support\ApiError;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Issue #20, S1 and S2: the generic `throttle:N,M` middleware must enforce its
 * limit in every environment except `local`, and the endpoints that had no
 * rate limit at all must have a verifiable one.
 *
 * It also hosts the atomic-claim regression test of the authorization code
 * (S4): the file lives here because the sibling test file that covers the
 * hashed authorization code is owned by another writer.
 */
class RateLimitEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private function makeClient(array $overrides = []): SsoClient
    {
        return SsoClient::create(array_merge([
            'name' => 'Test Client',
            'client_id' => 'test_client',
            'client_secret' => 'super_secret',
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => ['https://example.com'],
            'grant_types' => ['authorization_code', 'client_credentials', 'refresh_token'],
            'active' => true,
        ], $overrides));
    }

    public function test_generic_throttle_is_enforced_in_testing(): void
    {
        // /api/register carries throttle:3,1. An empty payload is rejected by
        // validation (422), but the request still counts against the limiter.
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/register', [])->assertStatus(422);
        }

        $this->postJson('/api/register', [])->assertStatus(429);
    }

    public function test_generic_throttle_answers_with_the_app_error_contract(): void
    {
        // The generic limiter used to answer with the framework body
        // `{"message":"Too Many Attempts."}`, which carries no `code`, so the
        // SPA could not resolve its own copy for the limit. Every other 429
        // of this API answers with the app contract.
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/register', [])->assertStatus(422);
        }

        $response = $this->postJson('/api/register', []);

        $response->assertStatus(429);
        $response->assertJsonPath('code', ApiError::AUTH_TOO_MANY_ATTEMPTS);
        $response->assertJsonStructure(['message', 'code', 'retry_after']);
        $this->assertTrue($response->headers->has('Retry-After'));
    }

    public function test_generic_throttle_is_skipped_in_local(): void
    {
        // The limiter must exist: the route still carries the generic
        // throttle middleware, and the alias still points at the app's own
        // limiter (the one that honours the `local` exemption).
        $registerRoute = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($route) => $route->uri() === 'api/register' && in_array('POST', $route->methods(), true));

        $this->assertNotNull($registerRoute, 'The /api/register route disappeared.');
        $this->assertContains('throttle:3,1', $registerRoute->gatherMiddleware());
        $this->assertSame(
            \App\Http\Middleware\ThrottleRequests::class,
            app('router')->getMiddleware()['throttle'] ?? null,
            'The `throttle` alias no longer points at the app limiter.'
        );

        $this->app->instance('env', 'local');

        // Same endpoint, same payload, far past the limit: local development
        // must not be interrupted by "Too Many Attempts".
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/register', [])->assertStatus(422);
        }
    }

    public function test_refresh_token_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $response = $this->postJson('/api/refresh-token', []);

            $this->assertNotEquals(
                429,
                $response->getStatusCode(),
                "Request {$i} was throttled before reaching the limit.",
            );
        }

        $this->postJson('/api/refresh-token', [])->assertStatus(429);
    }

    /**
     * F2: the refresh limiter answers with the app error contract, not with
     * the framework's bare `{"message":"Too Many Attempts."}`.
     */
    public function test_refresh_token_limiter_answers_with_the_app_error_contract(): void
    {
        // Under the limit the endpoint answers normally (the request has no
        // refresh token, so the refresh middleware rejects it with 401).
        $underLimit = $this->postJson('/api/refresh-token', []);

        $this->assertNotEquals(429, $underLimit->getStatusCode());
        $underLimit->assertHeader('X-RateLimit-Limit', '10');

        for ($i = 0; $i < 9; $i++) {
            $this->postJson('/api/refresh-token', [])->assertStatus(401);
        }

        $limited = $this->postJson('/api/refresh-token', []);

        $limited->assertStatus(429);
        $limited->assertJsonPath('code', ApiError::AUTH_TOO_MANY_ATTEMPTS);
        $limited->assertJsonStructure(['message', 'code', 'retry_after']);
        $limited->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $limited->headers->get('Retry-After'));
        $limited->assertHeader('X-RateLimit-Limit', '10');
        $limited->assertHeader('X-RateLimit-Remaining', '0');
    }

    /**
     * F2: the refresh limiter owns its bucket. A burst on another throttled
     * route must not consume the refresh allowance.
     */
    public function test_refresh_token_limiter_has_its_own_bucket(): void
    {
        // /api/register carries the generic throttle (3/min, shared with
        // every other throttled route). Exhausting it must not limit the
        // refresh endpoint.
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/register', [])->assertStatus(422);
        }

        $this->postJson('/api/register', [])->assertStatus(429);

        // The refresh limiter still has its full allowance.
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/refresh-token', [])->assertStatus(401);
        }
    }

    /**
     * F2: and the other way round — exhausting the refresh allowance must not
     * limit the routes that share the generic bucket.
     */
    public function test_refresh_token_limiter_does_not_consume_the_generic_bucket(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/refresh-token', [])->assertStatus(401);
        }

        $this->postJson('/api/refresh-token', [])->assertStatus(429);

        // The generic bucket of /api/register is untouched by the refresh
        // requests above.
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/register', [])->assertStatus(422);
        }

        $this->postJson('/api/register', [])->assertStatus(429);
    }

    public function test_authorization_code_grant_is_rate_limited(): void
    {
        $client = $this->makeClient();

        for ($i = 0; $i < 10; $i++) {
            $response = $this->postJson('/api/oauth/token', [
                'grant_type' => 'authorization_code',
                'client_id' => $client->client_id,
                'code' => 'fake_code',
                'redirect_uri' => $client->redirect_url,
                'code_verifier' => str_repeat('a', 64),
            ]);

            $this->assertNotEquals(
                429,
                $response->getStatusCode(),
                "Request {$i} was throttled before reaching the limit.",
            );
        }

        $this->postJson('/api/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->client_id,
            'code' => 'fake_code',
            'redirect_uri' => $client->redirect_url,
            'code_verifier' => str_repeat('a', 64),
        ])->assertStatus(429);
    }

    /**
     * S4 / F3: the atomic claim of the authorization code must be reachable.
     *
     * The service reads the code, then claims it with a conditional update
     * (`WHERE used_at IS NULL`). The `$claimed === 0` branch is the race
     * protection: it only fires when another request consumed the code
     * between the read and the claim.
     *
     * The race is simulated deterministically: the first time the service
     * SELECTs the authorization code, the row is marked as used right after
     * that read, so the conditional claim finds no unused row. The service
     * must then reject the redemption exactly like any other invalid code.
     *
     * If the claim were reverted to a plain `update(['used_at' => now()])`,
     * the row would be consumed again and the redemption would succeed with
     * 200 — this test fails.
     */
    public function test_authorization_code_claim_rejects_a_concurrently_consumed_code(): void
    {
        $user = User::factory()->create([
            'email' => 'claim-race@example.com',
            'password' => bcrypt('password123'),
        ]);

        $client = $this->makeClient([
            'client_id' => 'claim-race-client',
            'grant_types' => ['authorization_code'],
        ]);

        $issued = app(OAuth2Service::class)->createAuthorizationCode($user, $client, [
            'redirect_uri' => $client->redirect_url,
        ]);

        $code = $issued['code'];
        $executed = [];
        $raceArmed = false;

        DB::listen(function ($query) use (&$executed, &$raceArmed, $code): void {
            $executed[] = $query->sql;

            if ($raceArmed) {
                return;
            }

            // The first SELECT on the authorization codes is the service
            // reading the code it is about to redeem.
            if (! str_contains($query->sql, 'oauth_auth_codes')) {
                return;
            }

            if (! str_starts_with(strtolower(trim($query->sql)), 'select')) {
                return;
            }

            // Another request consumes the code right after the read.
            $raceArmed = true;

            DB::table('oauth_auth_codes')
                ->where('code', OAuthAuthCode::hashCode($code))
                ->update(['used_at' => now()]);
        });

        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->client_id,
            'code' => $code,
            'redirect_uri' => $client->redirect_url,
        ]);

        $this->assertTrue($raceArmed, 'The race was never simulated: the service never read the authorization code.');

        $response->assertStatus(400);
        $response->assertJsonPath('code', ApiError::AUTH_CREDENTIALS_NOT_FOUND);

        // The conditional claim is what rejected the redemption.
        $this->assertTrue(
            collect($executed)->contains(
                fn (string $sql) => str_contains($sql, 'oauth_auth_codes')
                    && str_starts_with(strtolower(trim($sql)), 'update')
                    && str_contains($sql, 'is null')
            ),
            'The authorization code was never claimed with a conditional update.'
        );
    }
}
