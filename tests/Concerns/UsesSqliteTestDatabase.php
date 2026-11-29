<?php

namespace Tests\Concerns;

use App\Enums\AppKeyType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\AppKey;

trait UsesSqliteTestDatabase
{
    protected string $sqliteDatabasePath;

    protected function useSqliteTestDatabase(): void
    {
        $directory = storage_path('framework/testing');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $this->sqliteDatabasePath = $directory.'/mozia-test.sqlite';

        if (file_exists($this->sqliteDatabasePath)) {
            unlink($this->sqliteDatabasePath);
        }

        touch($this->sqliteDatabasePath);

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $this->sqliteDatabasePath);

        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');
    }

    protected function cleanupSqliteTestDatabase(): void
    {
        DB::disconnect('sqlite');

        if (isset($this->sqliteDatabasePath) && file_exists($this->sqliteDatabasePath)) {
            unlink($this->sqliteDatabasePath);
        }
    }

    protected function createCoreTestSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        Schema::create('apps', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->text('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('app_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->string('key_type');
            $table->string('key_value', 128)->nullable();
            $table->string('key_hash', 64)->nullable();
            $table->string('key_hint', 40)->nullable();
            $table->json('scopes')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_revoked')->default(false);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('key_hash');
        });

        Schema::create('collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->json('schema')->nullable();
            // FIX-02B / FIX-02B.1 added these to the real migration. This hand-rolled
            // schema did not follow, so anything inserting a collection through the
            // application failed here -- which is how the cloud suite went red without
            // any cloud change.
            $table->json('app_user_permissions')->nullable();
            $table->json('public_key_permissions')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'name']);
        });

        // Mirrors 2026_03_15_021449_create_app_plugins_table. Since 1.1.2 every
        // authenticated SDK request reads it: the `sdk` limiter asks the rate-limit
        // plugin for the app's setting (AppServiceProvider::perPrincipalSdkLimit).
        Schema::create('app_plugins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('plugin_id', 64)->index();
            $table->json('config')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['app_id', 'plugin_id']);
        });
    }

    /**
     * @return array{app_id: int, collection_id: int, sdk_key: string, api_key: string}
     */
    protected function seedAppFixture(): array
    {
        $ownerId = DB::table('users')->insertGetId([
            'name' => 'Mozia Test Owner',
            'email' => 'owner@example.test',
            'password' => 'secret',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $appId = DB::table('apps')->insertGetId([
            'name' => 'Mozia Test App',
            'slug' => 'mozia-test-app',
            'owner_id' => $ownerId,
            'description' => 'SQLite-backed test fixture.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $collectionId = DB::table('collections')->insertGetId([
            'app_id' => $appId,
            'name' => 'posts',
            'schema' => json_encode(['title' => ['type' => 'string']]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sdkKey = 'mz_master_sdk_test_key';
        $apiKey = 'mz_admin_api_test_key';

        DB::table('app_keys')->insert([
            [
                'app_id' => $appId,
                'name' => 'SDK Master Key',
                'key_type' => AppKeyType::MasterKey->value,
                'key_value' => $sdkKey,
                'key_hash' => AppKey::hashKeyValue($sdkKey),
                'scopes' => json_encode([]),
                'is_revoked' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'app_id' => $appId,
                'name' => 'Admin API Key',
                'key_type' => AppKeyType::Admin->value,
                'key_value' => $apiKey,
                'key_hash' => AppKey::hashKeyValue($apiKey),
                'scopes' => json_encode([]),
                'is_revoked' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        return [
            'app_id' => $appId,
            'collection_id' => $collectionId,
            'sdk_key' => $sdkKey,
            'api_key' => $apiKey,
        ];
    }
}
