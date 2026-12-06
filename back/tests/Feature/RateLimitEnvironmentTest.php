<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\SsoClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #20, S1 and S2: the generic `throttle:N,M` middleware must enforce its
 * limit in every environment except `local`, and the endpoints that had no
 * rate limit at all must have a verifiable one.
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

    public function test_generic_throttle_is_skipped_in_local(): void
    {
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
}
