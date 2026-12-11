<?php

// SPDX-License-Identifier: AGPL-3.0-only

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issue #20, S4: the authorization code is no longer persisted in plaintext.
 *
 * New codes are stored as `hash('sha256', $code)` by
 * `App\Models\OAuthAuthCode::hashCode()`. This migration converts the rows
 * that still hold a plaintext code so the redemption lookup keeps working
 * across the upgrade.
 *
 * The `code` column is already `string('code')->unique()` (VARCHAR 255), so a
 * 64-character hex digest fits and no schema change is needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('oauth_auth_codes')
            ->select(['id', 'code'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    if ($row->code === null || $row->code === '') {
                        // No code stored: nothing to hash and nothing to
                        // lose.
                        continue;
                    }

                    $code = (string) $row->code;

                    // Rows already hashed (idempotency: the migration may be
                    // re-run) are left untouched.
                    if (preg_match('/^[a-f0-9]{64}$/', $code) === 1) {
                        continue;
                    }

                    DB::table('oauth_auth_codes')
                        ->where('id', $row->id)
                        ->update(['code' => hash('sha256', $code)]);
                }
            });

        // Verification: a half-applied run leaves rows holding a plaintext
        // code, which the hash-only redemption lookup can never find — the
        // in-flight codes would be silently lost. Fail loudly instead, so
        // the deploy stops and the migration can be re-run (it is
        // idempotent).
        $this->assertAllCodesHashed();
    }

    /**
     * Guard against a half-applied run: every row that still holds a value
     * that is not a 64-character lowercase hex digest is a plaintext code
     * that the hash-only redemption lookup cannot find.
     *
     * @throws RuntimeException naming the number of offending rows.
     */
    public function assertAllCodesHashed(): void
    {
        $remaining = DB::table('oauth_auth_codes')
            ->whereNotNull('code')
            ->where('code', '!=', '')
            ->get()
            ->filter(fn ($row) => preg_match('/^[a-f0-9]{64}$/', (string) $row->code) !== 1)
            ->count();

        if ($remaining > 0) {
            throw new RuntimeException(
                "oauth_auth_codes: {$remaining} row(s) still hold a plaintext code after the hashing migration."
            );
        }
    }

    /**
     * The original codes cannot be recovered from their hash, so there is
     * nothing to restore: the rows keep their hashed value and the in-flight
     * codes (10 minute TTL) stop validating. No column is dropped or altered.
     */
    public function down(): void
    {
        // Intentionally empty: hashes are irreversible.
    }
};
