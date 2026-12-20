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
            // ADR 0001 (1.7.0): the generic parent-derived access policy. Mirrors
            // 2026_12_20_000001_add_access_policy_to_collections_table.
            $table->json('access_policy')->nullable();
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

        // Mirrors the three 1.4.0 webhook migrations. Like the FIX-02B collection columns above,
        // this hand-rolled schema must follow the real migrations: the RecordService outbox hook
        // writes webhook_events on every record create/update/delete when webhooks are available
        // (the default), so a record write through the application fails here without these tables.
        Schema::create('webhook_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name')->nullable();
            $table->text('url');
            $table->json('events');
            $table->foreignId('collection_id')->nullable()->constrained('collections')->nullOnDelete();
            $table->boolean('enabled')->default(true);
            $table->text('signing_secret');
            $table->unsignedInteger('secret_version')->default(1);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id');
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('type');
            $table->unsignedInteger('schema_version')->default(1);
            $table->string('resource_type');
            $table->string('resource_id');
            $table->foreignId('collection_id')->nullable()->constrained('collections')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->json('payload')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'event_id']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('webhook_event_id')->constrained('webhook_events')->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('event_id');
            $table->string('target_url', 2048)->nullable();
            $table->string('status')->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedInteger('last_status_code')->nullable();
            $table->string('last_error_code')->nullable();
            $table->text('response_summary')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique(['webhook_event_id', 'subscription_id']);
        });

        // Mirrors the three 1.5.0 lifecycle-hook migrations. Like the webhook tables above, this
        // hand-rolled schema must follow the real migrations: RecordService runs the before-hook
        // lookup (a `select * from lifecycle_hooks ...`) on every record create/update/delete when
        // the feature is available (the default), so a record write through the application fails
        // here without these tables even when no hook is configured.
        Schema::create('lifecycle_hooks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained('collections')->cascadeOnDelete();
            $table->string('event');
            $table->string('phase');
            $table->string('url', 2048);
            $table->string('target_kind')->default('url');
            $table->unsignedBigInteger('target_function_id')->nullable();
            $table->char('url_hash', 64);
            $table->text('signing_secret');
            $table->unsignedInteger('secret_version')->default(1);
            $table->boolean('active')->default(true);
            $table->integer('priority')->default(0);
            $table->unsignedInteger('timeout_ms')->nullable();
            $table->boolean('transform_allowed')->default(false);
            $table->string('description')->nullable();
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();

            $table->unique(['app_id', 'collection_id', 'event', 'url_hash'], 'lifecycle_hooks_unique_target');
            $table->index(['app_id', 'collection_id', 'event', 'active'], 'lifecycle_hooks_lookup');
            $table->index(['app_id', 'phase', 'active']);
            $table->index(['app_id', 'target_kind'], 'lifecycle_hooks_target_kind');
        });

        Schema::create('lifecycle_hook_executions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hook_id')->nullable()->constrained('lifecycle_hooks')->nullOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('event');
            $table->string('phase');
            $table->string('url', 2048);
            $table->string('record_id')->nullable();
            $table->string('outcome');
            $table->unsignedInteger('status_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('attempt')->default(1);
            $table->string('error_reason')->nullable();
            $table->uuid('correlation_id');
            $table->timestamp('created_at')->nullable();

            $table->index(['app_id', 'event', 'created_at'], 'lifecycle_exec_app_event');
            $table->index(['hook_id', 'id']);
            $table->index('correlation_id');
            $table->index('created_at');
        });

        Schema::create('lifecycle_hook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hook_id')->constrained('lifecycle_hooks')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('event');
            $table->string('target_url', 2048);
            $table->string('record_id')->nullable();
            $table->longText('payload');
            $table->uuid('correlation_id');
            $table->string('status')->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedInteger('last_status_code')->nullable();
            $table->string('last_error_code')->nullable();
            $table->text('response_summary')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['app_id', 'event']);
            $table->index(['hook_id', 'id']);
        });

        // Mirrors the four 1.6.0 OSS Functions Runtime migrations. Functions are a SEPARATE subsystem
        // that does NOT hook the record-write path, but any sqlite-backed test that drives the
        // functions API needs these tables.
        Schema::create('functions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->string('runtime')->default('javascript');
            $table->string('description')->nullable();
            $table->unsignedBigInteger('active_revision_id')->nullable();
            $table->text('env')->nullable();
            $table->json('allow_env')->nullable();
            $table->unsignedInteger('timeout_ms')->default(5000);
            $table->unsignedInteger('memory_mb')->default(128);
            $table->unsignedInteger('max_concurrency')->default(5);
            $table->string('invoke_auth')->default('server');
            $table->json('app_user_access')->nullable();
            $table->string('execution_identity')->default('caller');
            $table->json('service_grants')->nullable();
            $table->boolean('allow_net')->default(false);
            $table->boolean('active')->default(false);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['app_id', 'name'], 'functions_app_name_unique');
            $table->index(['app_id', 'active'], 'functions_app_active');
        });

        Schema::create('function_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('function_id')->constrained('functions')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->char('digest', 64);
            $table->string('entrypoint')->default('main.js');
            $table->longText('source');
            $table->unsignedInteger('size_bytes')->default(0);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['function_id', 'revision'], 'function_revisions_fn_rev_unique');
            $table->unique(['function_id', 'digest'], 'function_revisions_fn_digest_unique');
            $table->index(['function_id', 'id']);
        });

        Schema::create('function_secrets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('function_id')->constrained('functions')->cascadeOnDelete();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name');
            $table->text('value');
            $table->unsignedInteger('secret_version')->default(1);
            $table->string('created_by_type')->nullable();
            $table->string('created_by_id')->nullable();
            $table->timestamps();
            $table->unique(['function_id', 'name'], 'function_secrets_fn_name_unique');
        });

        Schema::create('function_invocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('function_id')->constrained('functions')->cascadeOnDelete();
            $table->unsignedBigInteger('revision_id')->nullable();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->uuid('correlation_id');
            $table->string('mode')->default('async');
            $table->string('trigger')->default('api');
            $table->string('caller_type')->nullable();
            $table->string('caller_id')->nullable();
            $table->unsignedInteger('depth')->default(0);
            $table->longText('input')->nullable();
            $table->string('status')->default('queued');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->integer('exit_code')->nullable();
            $table->longText('result')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->longText('logs')->nullable();
            $table->boolean('truncated')->default(false);
            $table->timestamps();
            $table->index(['status', 'next_attempt_at'], 'function_invocations_claimable');
            $table->index(['app_id', 'function_id'], 'function_invocations_app_fn');
            $table->index('correlation_id');
            $table->index(['function_id', 'id']);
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
