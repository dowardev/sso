<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Tests\Feature;

use App\Models\User;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * S4 — the login lockout (`ThrottleLoginAttempts`).
 *
 * The middleware counts the failed logins of an identifier+IP pair, locks
 * the pair on the fourth failure for 15 minutes, reports the lock with a
 * 429 and clears the counter on a successful login.
 */
class LoginLockoutTest extends TestCase
{
    use RefreshDatabase;
    use TestCaseHelpers;

    protected const IP = '127.0.0.1';

    protected User $user;

    protected string $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser(['email' => 'lockout@example.com']);
        $this->email = $this->user->email;
    }

    public function test_failed_attempts_are_counted(): void
    {
        for ($expected = 1; $expected <= 3; $expected++) {
            $this->postJson('/api/login', [
                'email' => $this->email,
                'password' => 'wrong-password',
            ])->assertStatus(401);

            $this->assertSame($expected, (int) $this->attemptRow()->attempts);
            $this->assertNull($this->attemptRow()->locked_until);
        }
    }

    public function test_the_lock_engages_on_the_fourth_failure(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->failedLogin();
        }

        $this->assertNull($this->attemptRow()->locked_until);

        // The fourth failure still answers 401 (the lock is written after
        // the response) and arms the lock for 15 minutes.
        $this->failedLogin()->assertStatus(401);

        $row = $this->attemptRow();

        $this->assertSame(4, (int) $row->attempts);
        $this->assertNotNull($row->locked_until);

        $lockedUntil = Carbon::parse($row->locked_until);
        $this->assertTrue($lockedUntil->isFuture());
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $lockedUntil->timestamp, 120);
    }

    public function test_the_lock_is_reported_and_blocks_the_correct_password(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->failedLogin();
        }

        // Even the correct password is refused while the lock holds.
        $response = $this->postJson('/api/login', [
            'email' => $this->email,
            'password' => static::$helperPassword,
        ]);

        $response->assertStatus(429);
        $response->assertJsonPath('code', ApiError::AUTH_TOO_MANY_ATTEMPTS);
        $response->assertJsonPath('message', 'Too many attempts. The account is temporarily locked.');
        $this->assertArrayHasKey('locked_until', $response->json());

        $lockedUntil = Carbon::parse($response->json('locked_until'));
        $this->assertTrue($lockedUntil->isFuture());
    }

    public function test_a_successful_login_clears_the_counter(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->failedLogin();
        }

        $this->assertSame(3, (int) $this->attemptRow()->attempts);

        $this->postJson('/api/login', [
            'email' => $this->email,
            'password' => static::$helperPassword,
        ])->assertOk();

        $this->assertSame(0, DB::table('login_attempts')->where('identifier', $this->email)->count());
    }

    public function test_the_counter_is_keyed_by_identifier_and_ip(): void
    {
        $this->failedLogin();

        $this->assertSame(1, (int) $this->attemptRow()->attempts);

        // The same identifier from another IP is a different pair: the
        // first attempt there is counted on its own row.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/login', [
                'email' => $this->email,
                'password' => 'wrong-password',
            ])
            ->assertStatus(401);

        $other = DB::table('login_attempts')
            ->where('identifier', $this->email)
            ->where('ip', '203.0.113.7')
            ->first();

        $this->assertNotNull($other);
        $this->assertSame(1, (int) $other->attempts);
    }

    /**
     * One failed login for the pair under test.
     */
    private function failedLogin(): TestResponse
    {
        return $this->postJson('/api/login', [
            'email' => $this->email,
            'password' => 'wrong-password',
        ])->assertStatus(401);
    }

    /**
     * The counter row of the pair under test.
     */
    private function attemptRow(): object
    {
        $row = DB::table('login_attempts')
            ->where('identifier', $this->email)
            ->where('ip', self::IP)
            ->first();

        $this->assertNotNull($row, 'The failed attempt was not counted.');

        return $row;
    }
}
