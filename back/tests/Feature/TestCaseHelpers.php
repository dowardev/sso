<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Shared helpers for the admin-surface feature tests.
 *
 * The admin flag of this application is NOT a column on `users`: the
 * `is_admin` column was dropped (migration
 * `2026_05_08_000002_drop_is_admin_column`) and the flag is now derived
 * from the `admin` role of the `user_roles` pivot (see `User::isAdmin()`
 * and `User::hasRole()`). These helpers therefore grant the role
 * through the same relation the application checks.
 */
trait TestCaseHelpers
{
    /**
     * Password used by every user created through these helpers.
     */
    protected static string $helperPassword = 'Helper-Password-123';

    /**
     * The `admin` role, created on demand (the test database is not seeded).
     */
    protected function adminRole(): Role
    {
        return Role::firstOrCreate(
            ['slug' => 'admin'],
            [
                'name' => 'Administrador',
                'description' => 'Acceso completo al sistema',
                'is_protected' => true,
            ]
        );
    }

    /**
     * Create a user that carries the `admin` role (allowed on the admin group).
     */
    protected function createAdminUser(array $attributes = []): User
    {
        $user = $this->createUser($attributes);

        $user->roles()->attach($this->adminRole()->id, ['sso_client_id' => null]);

        return $user->fresh();
    }

    /**
     * Create a user without any role (refused on the admin group).
     */
    protected function createNonAdminUser(array $attributes = []): User
    {
        return $this->createUser($attributes);
    }

    /**
     * Create a plain user with a known password.
     */
    protected function createUser(array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'name' => 'Test User',
            'user' => 'testuser'.uniqid(),
            'email' => uniqid().'@example.com',
            'email_verified_at' => now(),
            'password' => Hash::make(static::$helperPassword),
        ], $attributes));
    }

    /**
     * Log a user in through the public endpoint and return its access token.
     */
    protected function loginTokenFor(User $user): string
    {
        $response = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => static::$helperPassword,
        ]);

        $response->assertOk();

        $token = $response->json('token');

        $this->assertIsString($token);

        return $token;
    }
}
