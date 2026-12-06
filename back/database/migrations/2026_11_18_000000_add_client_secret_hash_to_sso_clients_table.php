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
        Schema::table('sso_clients', function (Blueprint $table) {
            $table->string('client_secret_hash', 64)->nullable()->after('client_secret');
        });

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

    public function down(): void
    {
        Schema::table('sso_clients', function (Blueprint $table) {
            $table->dropColumn('client_secret_hash');
        });
    }
};
