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
