<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Http\Resources\SsoClientResource;
use App\Models\SsoClient;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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

        // The resource must not expose the secret, but the absence of the
        // key only proves something if the client really holds one.
        $digest = DB::table('sso_clients')->where('client_id', 'machine-app')->value('client_secret_hash');

        $this->assertIsString($digest);
        $this->assertSame(64, strlen($digest));
        $this->assertTrue($client->hasSecret());

        $resource = (new SsoClientResource($client))->resolve(request());

        $this->assertIsArray($resource);
        $this->assertArrayNotHasKey('client_secret', $resource);
        $this->assertArrayNotHasKey('client_secret_hash', $resource);
    }

    /**
     * F4: the digest and the legacy plaintext can disagree when the secret
     * was rotated between the migration and this deploy: the previous code
     * wrote the new plaintext while the digest still held the old secret.
     *
     * The plaintext is the newer write, so it is the source of truth: the
     * new secret must authenticate and the digest must converge to it.
     */
    public function test_legacy_plaintext_wins_over_a_stale_digest(): void
    {
        DB::table('sso_clients')->insert([
            'name' => 'Rotated App',
            'client_id' => 'rotated-app',
            'client_secret' => 'new-secret-value',
            'client_secret_hash' => hash('sha256', 'old-secret-value'),
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => json_encode(['https://example.com']),
            'grant_types' => json_encode(['client_credentials']),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'rotated-app',
            'client_secret' => 'new-secret-value',
        ])->assertOk();

        $row = DB::table('sso_clients')->where('client_id', 'rotated-app')->first();

        $this->assertNull($row->client_secret, 'The legacy plaintext survived the authentication.');
        $this->assertSame(
            hash('sha256', 'new-secret-value'),
            $row->client_secret_hash,
            'The digest did not converge to the live secret.',
        );
    }

    public function test_stale_digest_does_not_authenticate_the_old_secret(): void
    {
        DB::table('sso_clients')->insert([
            'name' => 'Rotated App',
            'client_id' => 'rotated-app',
            'client_secret' => 'new-secret-value',
            'client_secret_hash' => hash('sha256', 'old-secret-value'),
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => json_encode(['https://example.com']),
            'grant_types' => json_encode(['client_credentials']),
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->postJson('/api/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => 'rotated-app',
            'client_secret' => 'old-secret-value',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('code', ApiError::CLIENT_INVALID_CREDENTIALS);
    }

    /**
     * F1: rolling the migration back must not strip the secret of a client
     * that was already upgraded (its plaintext is gone, so only the digest
     * is left).
     */
    public function test_rollback_keeps_the_digest_of_an_upgraded_client(): void
    {
        $this->makeClient();

        $digest = DB::table('sso_clients')->where('client_id', 'machine-app')->value('client_secret_hash');

        $this->assertIsString($digest);
        $this->assertSame(64, strlen($digest));

        $migration = require database_path('migrations/2026_11_18_000000_add_client_secret_hash_to_sso_clients_table.php');
        $migration->down();

        $this->assertTrue(
            Schema::hasColumn('sso_clients', 'client_secret_hash'),
            'The rollback dropped the digest column, leaving the client without a secret.',
        );

        $row = DB::table('sso_clients')->where('client_id', 'machine-app')->first();

        $this->assertSame($digest, $row->client_secret_hash, 'The rollback changed the digest value.');
        $this->assertNull($row->client_secret);
    }
}
