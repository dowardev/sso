<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\UserSession;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S2 — the admin route group, users and sessions half.
 *
 * Every endpoint of the group is exercised twice: once with an admin
 * token (the allowed case) and once with a token of an ordinary user
 * (the rejected case, answered by the `IsAdmin` gate).
 */
class AdminUsersAndSessionsTest extends TestCase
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

        $this->admin = $this->createAdminUser();
        $this->adminToken = $this->loginTokenFor($this->admin);

        $this->plainUser = $this->createNonAdminUser();
        $this->plainUserToken = $this->loginTokenFor($this->plainUser);
    }

    public function test_admin_can_list_users_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'total']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/users'));
    }

    public function test_admin_can_show_a_user_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/users/'.$this->plainUser->id)
            ->assertOk()
            ->assertJsonStructure(['id', 'name', 'email', 'is_admin', 'sessions']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/users/'.$this->plainUser->id));
    }

    public function test_admin_can_update_a_user_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->putJson('/api/admin/users/'.$this->plainUser->id, ['name' => 'Renamed By Admin'])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_USER_UPDATED);

        $this->assertSame('Renamed By Admin', $this->plainUser->fresh()->name);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->putJson('/api/admin/users/'.$this->plainUser->id, ['name' => 'Renamed By User']));
    }

    public function test_admin_can_delete_a_user_and_a_non_admin_is_refused(): void
    {
        $victim = $this->createNonAdminUser();

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/users/'.$victim->id)
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_USER_DELETED);

        $this->assertDatabaseMissing('users', ['id' => $victim->id]);

        $victim2 = $this->createNonAdminUser();

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->deleteJson('/api/admin/users/'.$victim2->id));

        $this->assertDatabaseHas('users', ['id' => $victim2->id]);
    }

    public function test_admin_can_toggle_the_admin_flag_and_a_non_admin_is_refused(): void
    {
        $target = $this->createNonAdminUser();

        $this->withToken($this->adminToken)
            ->postJson('/api/admin/users/'.$target->id.'/toggle', ['action' => 'assign'])
            ->assertOk()
            ->assertJsonPath('is_admin', true);

        $this->assertTrue($target->fresh()->hasRole('admin'));

        $other = $this->createNonAdminUser();

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->postJson('/api/admin/users/'.$other->id.'/toggle', ['action' => 'assign']));

        $this->assertFalse($other->fresh()->hasRole('admin'));
    }

    public function test_admin_can_list_the_roles_of_a_user_and_a_non_admin_is_refused(): void
    {
        $editor = Role::create(['name' => 'Auditor', 'slug' => 'auditor', 'is_protected' => false]);

        $this->withToken($this->adminToken)
            ->getJson('/api/admin/users/'.$this->plainUser->id.'/roles')
            ->assertOk()
            ->assertJsonCount(0);

        $this->plainUser->roles()->attach($editor->id, ['sso_client_id' => null]);

        $this->withToken($this->adminToken)
            ->getJson('/api/admin/users/'.$this->plainUser->id.'/roles')
            ->assertOk()
            ->assertJsonPath('0.slug', 'auditor');

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->getJson('/api/admin/users/'.$this->plainUser->id.'/roles'));
    }

    public function test_admin_can_update_the_roles_of_a_user_and_a_non_admin_is_refused(): void
    {
        $editor = Role::create(['name' => 'Auditor', 'slug' => 'auditor', 'is_protected' => false]);

        $this->withToken($this->adminToken)
            ->putJson('/api/admin/users/'.$this->plainUser->id.'/roles', [
                'roles' => [
                    ['role_id' => $editor->id, 'sso_client_id' => null],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_USER_ROLES_UPDATED);

        $this->assertTrue($this->plainUser->fresh()->hasRole('auditor'));

        $other = $this->createNonAdminUser();

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->putJson('/api/admin/users/'.$other->id.'/roles', [
                'roles' => [
                    ['role_id' => $editor->id, 'sso_client_id' => null],
                ],
            ]));

        $this->assertFalse($other->fresh()->hasRole('auditor'));
    }

    public function test_admin_can_list_sessions_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/sessions')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'total']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)->getJson('/api/admin/sessions'));
    }

    public function test_admin_can_list_the_sessions_of_a_user_and_a_non_admin_is_refused(): void
    {
        $this->withToken($this->adminToken)
            ->getJson('/api/admin/users/'.$this->plainUser->id.'/sessions')
            ->assertOk()
            ->assertJsonStructure(['user' => ['id', 'email'], 'sessions', 'total', 'active']);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->getJson('/api/admin/users/'.$this->plainUser->id.'/sessions'));
    }

    public function test_admin_can_revoke_a_session_and_a_non_admin_is_refused(): void
    {
        $session = UserSession::where('user_id', $this->plainUser->id)->firstOrFail();

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/sessions/'.$session->id)
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_SESSION_REVOKED);

        $this->assertDatabaseMissing('user_sessions', ['id' => $session->id]);

        $victim = $this->createNonAdminUser();
        $this->loginTokenFor($victim);
        $otherSession = UserSession::where('user_id', $victim->id)->firstOrFail();

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->deleteJson('/api/admin/sessions/'.$otherSession->id));

        $this->assertDatabaseHas('user_sessions', ['id' => $otherSession->id]);
    }

    public function test_admin_can_revoke_all_the_sessions_of_a_user_and_a_non_admin_is_refused(): void
    {
        $target = $this->createNonAdminUser();
        $this->loginTokenFor($target);

        $this->assertGreaterThan(0, UserSession::where('user_id', $target->id)->count());

        $this->withToken($this->adminToken)
            ->deleteJson('/api/admin/users/'.$target->id.'/sessions')
            ->assertOk()
            ->assertJsonPath('code', ApiError::SUCCESS_USER_SESSIONS_REVOKED);

        $this->assertSame(0, UserSession::where('user_id', $target->id)->count());

        $other = $this->createNonAdminUser();
        $this->loginTokenFor($other);

        $this->assertRefused(fn () => $this->withToken($this->plainUserToken)
            ->deleteJson('/api/admin/users/'.$other->id.'/sessions'));

        $this->assertGreaterThan(0, UserSession::where('user_id', $other->id)->count());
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
