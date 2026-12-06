<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\OAuthAuthCode;
use App\Models\SsoClient;
use App\Models\User;
use App\Services\OAuth2Service;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Issue #20, S4: the authorization code must not be persisted in plaintext,
 * and it must be redeemable only once.
 *
 * The assertions target observable effects: what the database holds, what the
 * token endpoint answers, and how many times a code can be exchanged.
 */
class AuthorizationCodeHashingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private SsoClient $client;

    private string $verifier;

    private string $challenge;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create([
            'email' => 'authcode@example.com',
            'password' => bcrypt('password123'),
        ]);

        $this->client = SsoClient::create([
            'name' => 'Code App',
            'client_id' => 'code-app',
            'client_secret' => 'code-secret',
            'redirect_url' => 'https://rp.example.com/auth/callback',
            'allowed_origins' => ['https://rp.example.com'],
            'grant_types' => ['authorization_code'],
            'active' => true,
        ]);

        $this->verifier = str_repeat('a', 64);
        $this->challenge = rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '=');
    }

    private function issueCode(): string
    {
        $auth = app(OAuth2Service::class)->createAuthorizationCode($this->user, $this->client, [
            'redirect_uri' => 'https://rp.example.com/auth/callback',
            'code_challenge' => $this->challenge,
            'code_challenge_method' => 'S256',
        ]);

        return $auth['code'];
    }

    private function redeem(string $code)
    {
        return $this->postJson('/api/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => 'code-app',
            'client_secret' => 'code-secret',
            'code' => $code,
            'redirect_uri' => 'https://rp.example.com/auth/callback',
            'code_verifier' => $this->verifier,
        ]);
    }

    private function storedCode(): ?string
    {
        return DB::table('oauth_auth_codes')->where('user_id', $this->user->id)->value('code');
    }

    public function test_authorization_code_is_not_persisted_in_plaintext(): void
    {
        $code = $this->issueCode();

        $stored = $this->storedCode();

        $this->assertNotSame($code, $stored, 'The authorization code is still stored in plaintext.');
        $this->assertSame(hash('sha256', $code), $stored);
    }

    public function test_authorization_code_is_redeemed_successfully(): void
    {
        $code = $this->issueCode();

        $this->redeem($code)->assertOk();
    }

    public function test_authorization_code_cannot_be_redeemed_twice(): void
    {
        $code = $this->issueCode();

        $this->redeem($code)->assertOk();

        $response = $this->redeem($code);

        $response->assertStatus(400);
        $response->assertJsonPath('code', ApiError::AUTH_CREDENTIALS_NOT_FOUND);
    }

    public function test_second_redemption_does_not_touch_the_first_consumption(): void
    {
        $code = $this->issueCode();

        $this->redeem($code)->assertOk();

        $consumedAt = DB::table('oauth_auth_codes')->where('user_id', $this->user->id)->value('used_at');

        $this->assertNotNull($consumedAt, 'The redeemed code was not marked as used.');

        $this->redeem($code)->assertStatus(400);

        $this->assertSame(
            $consumedAt,
            DB::table('oauth_auth_codes')->where('user_id', $this->user->id)->value('used_at'),
            'A rejected redemption overwrote the consumption timestamp of the first one.',
        );
    }

    public function test_code_consumed_by_another_request_is_rejected(): void
    {
        $code = $this->issueCode();

        // Simulates a concurrent redemption that claimed the code first.
        OAuthAuthCode::where('user_id', $this->user->id)->update(['used_at' => now()]);

        $response = $this->redeem($code);

        $response->assertStatus(400);
        $response->assertJsonPath('code', ApiError::AUTH_CREDENTIALS_NOT_FOUND);
    }

    public function test_expired_code_is_rejected(): void
    {
        $code = $this->issueCode();

        OAuthAuthCode::where('user_id', $this->user->id)->update(['expires_at' => now()->subSecond()]);

        $this->redeem($code)->assertStatus(400);
    }
}
