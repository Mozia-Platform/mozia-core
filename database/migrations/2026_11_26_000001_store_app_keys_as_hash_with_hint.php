<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * API keys P0: keys are stored as a SHA-256 hash plus a short, non-secret hint.
 *
 * Additive only. Existing rows keep their id, app, type, revocation, expiry and their
 * plaintext value, so every key that authenticates today still authenticates. New keys
 * are written without a plaintext value, which is why `key_value` becomes nullable.
 * Clearing the plaintext of existing rows is a separate, owner-run command
 * (`mozia:keys:purge-plaintext`), never part of a migration.
 *
 * Backfill, for existing rows that have a plaintext value:
 *  - `key_hint`: the key's prefix and last four characters (`mz_rest_…9c1e`), so keys of
 *    the same type can be told apart in the dashboard without revealing them;
 *  - `key_hash`: only where it is missing (rows created before hashing existed), so the
 *    same key authenticates through the hash lookup instead of the plaintext fallback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_keys', function (Blueprint $table): void {
            $table->string('key_hint', 40)->nullable()->after('key_hash');
        });

        Schema::table('app_keys', function (Blueprint $table): void {
            $table->string('key_value', 128)->nullable()->change();
        });

        DB::table('app_keys')
            ->whereNotNull('key_value')
            ->where(fn ($query) => $query->whereNull('key_hint')->orWhereNull('key_hash'))
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $updates = [];

                    if ($row->key_hint === null) {
                        $updates['key_hint'] = self::hint((string) $row->key_value);
                    }

                    if ($row->key_hash === null) {
                        $updates['key_hash'] = hash('sha256', (string) $row->key_value);
                    }

                    DB::table('app_keys')->where('id', $row->id)->update($updates);
                }
            });
    }

    public function down(): void
    {
        // A row without a plaintext value cannot be given one back: refuse rather than
        // invent values or delete keys. Restore from the pre-migration backup instead.
        if (DB::table('app_keys')->whereNull('key_value')->exists()) {
            throw new RuntimeException(
                'Cannot roll back: some app keys are stored as a hash only. Restore the database from the backup taken before this migration.'
            );
        }

        Schema::table('app_keys', function (Blueprint $table): void {
            $table->string('key_value', 128)->nullable(false)->change();
        });

        Schema::table('app_keys', function (Blueprint $table): void {
            $table->dropColumn('key_hint');
        });
    }

    /**
     * Same format as AppKey::hintFor(); duplicated so this migration keeps working if the
     * model changes later.
     */
    private static function hint(string $raw): string
    {
        $prefix = preg_match('/^(mz_[a-z]+_)/', $raw, $matches) === 1 ? $matches[1] : '';

        return $prefix.'…'.substr($raw, -4);
    }
};
