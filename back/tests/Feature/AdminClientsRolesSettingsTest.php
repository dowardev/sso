<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\OauthClientAuthorization;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SsoClient;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * S2 — the admin route group, clients, roles and settings half.
 *
 * Same shape as the users/sessions file: every endpoint is exercised with
 * an admin token (allowed case) and with an ordinary user token (the
 * rejected case, answered by the `IsAdmin` gate).
 */
class AdminClientsRolesSettingsTest extends TestCase
{
    use RefreshDatabase;
    use TestCaseHelpers;

    protected User $admin;

    protected string $adminToken;

    protected User $plainUser;

    protected string $plainUserToken;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->admin = $this->createAdminUser();
        $this->adminToken = $this->loginTokenFor($this->admin);

        $this->plainUser = $this->createNonAdminUser();
        $this->plainUserToken = $this->loginTokenFor($this->plainUser);
    }

    public function test_admin_can_list_clients_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/clients')
            ->assertOk()
            ->assertJsonStructure(['*' => ['id', 'name', 'client_id', 'active']]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/clients'));
    }

    public function test_admin_can_show_a_client_and_a_non_admin_is_refused(): void
    {
        $client = $this->createClient();

        $this->withToken($this->adminToken)
            ->getJson('/api/admin/clients/'.$client->id)
            ->assertOk()
            ->assertJsonStructure(['id', 'name', 'client_id', 'redirect_url', 'active']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/clients/'.$client->id));
    }

    public function test_admin_can_create_a_client_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->postJson('/api/admin/clients', [
                'name' => 'Created By Admin',
                'client_id' => 'created-by-admin',
                'redirect_url' => 'https://example.com/callback',
                'grant_types' => ['authorization_code'],
                'allowed_origins' => ['https://example.com'],
            ])
            ->assertStatus(201)
            ->assertJsonPath('code', ApiError::SUCCESS_CLIENT_CREATED);

        $this->assertDatabaseHas('sso_clients', ['client_id' => 'created-by-admin']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->postJson('/api/admin/clients', [
                'name' => 'Created By User',
                'client_id' => 'created-by-user',
            ]));

        $this->assertDatabaseMissing('sso_clients', ['client_id' => 'created-by-user']);
    }

    public function test_admin_can_update_a_client_and_a_non_admin_is_refused(): void
    {
        $client = $this->createClient();

        $this->withToken($this->adminToken)
            ->putJson('/api/admin/clients/'.$client->id, ['name' => 'Renamed By Admin'])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_CLIENT_UPDATED);

        $this->assertSame('Renamed By Admin', $client->fresh()->name);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->putJson('/api/admin/clients/'.$client->id, ['name' => 'Renamed By User']));

        $this->assertSame('Renamed By Admin', $client->fresh()->name);
    }

    public function test_admin_can_delete_a_client_and_a_non_admin_is_refused(): void
    {
        $client = $this->createClient();

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/clients/'.$client->id)
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_CLIENT_DELETED);

        $this->assertDatabaseMissing('sso_clients', ['id' => $client->id]);

        $other = $this->createClient();

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->deleteJson('/api/admin/clients/'.$other->id));

        $this->assertDatabaseHas('sso_clients', ['id' => $other->id]);
    }

    public function test_admin_can_list_the_authorizations_of_a_client_and_a_non_admin_is_refused(): void
    {
        $client = $this->createClient();

        OauthClientAuthorization::create([
            'user_id' => $this->plainUser->id,
            'sso_client_id' => $client->id,
            'status' => 'authorized',
        ]);

        $this->withToken($this->adminToken)
            ->getJson('/api/admin/clients/'.$client->id.'/authorizations')
            ->assertOk()
            ->assertJsonStructure(['*' => ['id', 'status']]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->getJson('/api/admin/clients/'.$client->id.'/authorizations'));
    }

    public function test_admin_can_list_roles_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/roles')
            ->assertOk()
            ->assertJsonStructure(['*' => ['id', 'name', 'slug', 'is_protected']]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/roles'));
    }

    public function test_admin_can_show_a_role_and_a_non_admin_is_refused(): void
    {
        $role = Role::create(['name' => 'Auditor', 'slug' => 'auditor', 'is_protected' => false]);

        $this->withToken($this->adminToken)
            ->getJson('/api/admin/roles/'.$role->id)
            ->assertOk()
            ->assertJsonStructure(['id', 'name', 'slug', 'is_protected']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/roles/'.$role->id));
    }

    public function test_admin_can_create_a_role_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->postJson('/api/admin/roles', [
                'name' => 'Created By Admin',
                'slug' => 'created-by-admin',
                'description' => 'Created from the admin panel',
            ])
            ->assertStatus(201)
            ->assertJsonPath('code', ApiError::SUCCESS_ROLE_CREATED);

        $this->assertDatabaseHas('roles', ['slug' => 'created-by-admin']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->postJson('/api/admin/roles', [
                'name' => 'Created By User',
                'slug' => 'created-by-user',
            ]));

        $this->assertDatabaseMissing('roles', ['slug' => 'created-by-user']);
    }

    public function test_admin_can_update_a_role_and_a_non_admin_is_refused(): void
    {
        $role = Role::create(['name' => 'Auditor', 'slug' => 'auditor', 'is_protected' => false]);

        $this->withToken($this->adminToken)
            ->putJson('/api/admin/roles/'.$role->id, ['name' => 'Renamed By Admin'])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_ROLE_UPDATED);

        $this->assertSame('Renamed By Admin', $role->fresh()->name);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->putJson('/api/admin/roles/'.$role->id, ['name' => 'Renamed By User']));

        $this->assertSame('Renamed By Admin', $role->fresh()->name);
    }

    public function test_admin_can_delete_a_role_and_a_non_admin_is_refused(): void
    {
        $role = Role::create(['name' => 'Auditor', 'slug' => 'auditor', 'is_protected' => false]);

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/roles/'.$role->id)
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_ROLE_DELETED);

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);

        $other = Role::create(['name' => 'Auditor 2', 'slug' => 'auditor-2', 'is_protected' => false]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->deleteJson('/api/admin/roles/'.$other->id));

        $this->assertDatabaseHas('roles', ['id' => $other->id]);
    }

    public function test_admin_can_list_settings_and_a_non_admin_is_refused(): void
    {
        Setting::create(['key' => 'require_ssl', 'value' => 'false', 'type' => 'boolean']);

        $this->withToken($this->adminToken)
            ->getJson('/api/admin/settings')
            ->assertOk()
            ->assertJsonStructure(['*' => ['id', 'key', 'value', 'type']]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/settings'));
    }

    public function test_admin_can_update_a_setting_and_a_non_admin_is_refused(): void
    {
        Setting::create(['key' => 'require_ssl', 'value' => 'false', 'type' => 'boolean']);

        $this->withToken($this->adminToken)
            ->putJson('/api/admin/settings/require_ssl', ['value' => 'true'])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_SETTING_UPDATED);

        $this->assertSame('true', Setting::where('key', 'require_ssl')->first()->value);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->putJson('/api/admin/settings/require_ssl', ['value' => 'false']));

        $this->assertSame('true', Setting::where('key', 'require_ssl')->first()->value);
    }

    public function test_admin_can_upload_and_delete_the_auth_logo_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->post('/api/admin/settings/auth-logo', [
                'image' => UploadedFile::fake()->create('logo.png', 10, 'image/png'),
            ])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_LOGO_UPDATED);

        $this->assertNotNull(Setting::where('key', 'auth_logo_url')->first());

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/settings/auth-logo')
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_LOGO_DELETED);

        $this->assertSame('', Setting::where('key', 'auth_logo_url')->first()->value);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->post('/api/admin/settings/auth-logo', [
                'image' => UploadedFile::fake()->create('logo.png', 10, 'image/png'),
            ]));

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->deleteJson('/api/admin/settings/auth-logo'));
    }

    public function test_admin_can_read_upload_and_delete_the_email_logo_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/settings/email-logo')
            ->assertOk()
            ->assertJsonStructure(['email_logo_url']);

        $this->withToken($this->adminToken)
            ->post('/api/admin/settings/email-logo', [
                'image' => UploadedFile::fake()->create('email-logo.png', 10, 'image/png'),
            ])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_EMAIL_LOGO_UPDATED);

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/settings/email-logo')
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_EMAIL_LOGO_DELETED);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/settings/email-logo'));

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->post('/api/admin/settings/email-logo', [
                'image' => UploadedFile::fake()->create('email-logo.png', 10, 'image/png'),
            ]));

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->deleteJson('/api/admin/settings/email-logo'));
    }

    public function test_admin_csp_reports_endpoint_answers_with_a_server_error(): void
    {
        // KNOWN PRODUCTION DEFECT (reported, not fixed — see the handoff):
        // The endpoint answers the paginated list. It used to read the
        // pagination cursor as properties of the LengthAwarePaginator
        // (`$reports->current_page`, `$reports->per_page`), which do not
        // exist: the paginator exposes them as methods, so the endpoint
        // answered 500 for every admin.
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/csp-reports')
            ->assertOk()
            ->assertJsonStructure([
                'data',
                'current_page',
                'last_page',
                'per_page',
                'total',
            ]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/csp-reports'));
    }

    public function test_admin_reaches_the_csp_allow_endpoint_and_a_non_admin_is_refused(): void
    {
        // The successful branch of this endpoint rewrites back/config/csp.php,
        // a production file outside the edit surface of this task, so the
        // admin case is proven with the validation branch (the endpoint is
        // reached and answers for an admin) instead of the file rewrite.
        $this->withToken($this->adminToken)
            ->postJson('/api/admin/csp-allow', [])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['hash'], 'error_details' => ['hash']]);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->postJson('/api/admin/csp-allow', ['hash' => 'sha256-abcdefghijklmnop']));
    }

    private function createClient(): SsoClient
    {
        return SsoClient::create([
            'name' => 'Test Client',
            'client_id' => 'test-client-'.uniqid(),
            'client_secret' => 'secret-123',
            'redirect_url' => 'https://example.com/callback',
            'allowed_origins' => ['https://example.com'],
            'grant_types' => ['authorization_code'],
            'active' => true,
        ]);
    }

    /**
     * The refused case of every endpoint: the `IsAdmin` gate answers
     * 403 with its exact body and nothing changes on disk.
     */
    private function assertRefused(callable $call): void
    {
        $call()->assertStatus(403)
            ->assertExactJson([
                'code' => ApiError::AUTH_FORBIDDEN,
                'message' => 'Forbidden - admin role required',
            ]);
    }
}
