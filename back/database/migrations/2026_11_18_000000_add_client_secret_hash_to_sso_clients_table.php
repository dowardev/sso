<?php

// SPDX-License-Identifier: AGPL-3.0-only

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Issue #20, S3: store the OAuth client secret as a hash instead of
     * plaintext.
     *
     * The column is added alongside the existing one and populated from the
     * plaintext values already stored, so clients keep working across the
     * deploy. The legacy plaintext is deliberately left in place here: the
     * application removes it lazily, the first time a client authenticates
     * successfully, which is also the moment the hash is proven to work.
     * Keeping this migration reversible is why it does not blank the column
     * itself.
     */
    public function up(): void
    {
        // The migration must be re-runnable: a second `migrate` after a
        // partial or already-applied run must not fail on a duplicate
        // column. The population step below is idempotent on its own.
        if (! Schema::hasColumn('sso_clients', 'client_secret_hash')) {
            Schema::table('sso_clients', function (Blueprint $table) {
                $table->string('client_secret_hash', 64)->nullable()->after('client_secret');
            });
        }

        DB::table('sso_clients')
            ->select(['id', 'client_secret'])
            ->whereNotNull('client_secret')
            ->where('client_secret', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($clients) {
                foreach ($clients as $client) {
                    DB::table('sso_clients')
                        ->where('id', $client->id)
                        ->update([
                            'client_secret_hash' => hash('sha256', (string) $client->client_secret),
                        ]);
                }
            });
    }

    /**
     * Intentionally a no-op: the digest column and its values survive a
     * rollback.
     *
     * The plaintext cannot be restored, because a hash is irreversible. A
     * client that has already been upgraded by the lazy path has
     * `client_secret = NULL`, so dropping the digest column would leave it
     * with no secret at all.
     *
     * Keeping the column has a second purpose: rolling forward again needs
     * no re-migration, because the digests are still there.
     *
     * What this does NOT make safe is a rollback of the *application*. The
     * previous release reads a missing `client_secret` as "public client"
     * (`isPublic()` returns true for NULL), so a client that was already
     * upgraded would silently stop being confidential. That is inherent to
     * storing a digest instead of the secret: rolling the application back
     * requires re-registering the client secrets. See DEPLOY.md.
     */
    public function down(): void
    {
        // Intentionally empty: the digest cannot be reversed, and dropping
        // the column would silently strip the secret of every client that
        // has already been upgraded.
    }
};
