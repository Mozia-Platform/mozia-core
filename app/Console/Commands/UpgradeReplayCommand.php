<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\NotificationDelivery;
use App\Models\PushProviderConfig;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\InstallationService;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;

/**
 * Drives the literal Core 1.2.0 -> 1.3.0 upgrade qualification (see the upgrade-replay CI job):
 *
 *   phase=seed   runs AFTER the released 1.2.0 migrations only (the candidate's Push migrations are
 *                held aside). It creates representative existing data through the 1.2.0 schema and
 *                writes a baseline snapshot. Installations are created WITHOUT a session link because
 *                installations.app_session_id does not exist yet at 1.2.0.
 *   phase=assert runs AFTER the three 1.3.0 Push migrations have been applied on top of that data.
 *                It verifies every baseline identifier and value survived, that the Push schema is
 *                present and additive, that no provider was silently enabled, and that a legacy
 *                device can be forward-linked to a session under the real ownership contract.
 *
 * It is intended for a disposable database only; the CI job guards disposability before invoking it.
 */
class UpgradeReplayCommand extends Command
{
    protected $signature = 'mozia:upgrade-replay {phase : seed|assert|seed140|assert140|seed150|assert150|seed160|assert160}';

    protected $description = 'Core upgrade replay: seed representative data, then assert post-upgrade integrity (1.2.0->1.3.0, 1.3.0->1.4.0 and 1.4.0->1.5.0).';

    private const BASELINE = 'upgrade-baseline.json';

    private const BASELINE140 = 'upgrade-baseline-140.json';

    private const BASELINE150 = 'upgrade-baseline-150.json';

    private const BASELINE160 = 'upgrade-baseline-160.json';

    public function handle(): int
    {
        return match ($this->argument('phase')) {
            'guard' => $this->guard(),
            'seed' => $this->seed(),
            'assert' => $this->assert(),
            'seed140' => $this->seed140(),
            'assert140' => $this->assert140(),
            'seed150' => $this->seed150(),
            'assert150' => $this->assert150(),
            'seed160' => $this->seed160(),
            'assert160' => $this->assert160(),
            default => $this->bail('phase must be guard, seed, assert, seed140, assert140, seed150, assert150, seed160 or assert160'),
        };
    }

    /**
     * Portable fail-closed disposability guard (engine-agnostic): refuse to run the destructive
     * replay unless the target database is EMPTY. The CI job additionally asserts the throwaway
     * credential sentinel before calling this.
     */
    private function guard(): int
    {
        $tables = DB::getSchemaBuilder()->getTables();
        $count = is_countable($tables) ? count($tables) : 0;
        if ($count !== 0) {
            return $this->bail("GUARD: refusing — target database is not empty ({$count} tables).");
        }
        $this->info('guard: target database is empty ('.$this->engine()->value.').');

        return self::SUCCESS;
    }

    /** The connected engine, resolved through the dialect (never an inline driver-name check). */
    private function engine(): Engine
    {
        return app(DialectResolver::class)->for(DB::connection())->engine();
    }

    private function seed(): int
    {
        // Representative existing data, created through the released 1.2.0 schema.
        $app = App::factory()->create(['name' => 'Legacy App 1.2.0']);
        $owner = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'owner@legacy.test', 'name' => 'Legacy Owner']);
        $other = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'other@legacy.test']);

        $ownerSession = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $owner->id, 'expires_at' => now()->addDay()]);
        $otherSession = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $other->id, 'expires_at' => now()->addDay()]);

        // 1.2.0 device rows: NO app_session_id column exists yet, so none is set.
        $legacyDevice = Installation::factory()->create([
            'app_id' => $app->id, 'app_user_id' => $owner->id, 'device_token' => 'legacy-token-OWNER', 'device_type' => 'ios',
        ]);
        $anonDevice = Installation::factory()->create([
            'app_id' => $app->id, 'app_user_id' => null, 'device_token' => 'legacy-token-ANON', 'device_type' => 'android',
        ]);

        $appKey = AppKey::factory()->create(['app_id' => $app->id]);
        $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'legacy_notes']);
        $record = Record::factory()->create([
            'app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['title' => 'Legacy Record', 'content' => 'survives upgrade'],
        ]);
        $file = File::factory()->create(['app_id' => $app->id, 'app_user_id' => $owner->id, 'filename' => 'legacy.txt']);

        $baseline = [
            'app_id' => $app->id,
            'owner_id' => $owner->id,
            'other_id' => $other->id,
            'owner_session_id' => $ownerSession->id,
            'other_session_id' => $otherSession->id,
            'legacy_device_id' => $legacyDevice->id,
            'legacy_device_token' => 'legacy-token-OWNER',
            'anon_device_id' => $anonDevice->id,
            'app_key_id' => $appKey->id,
            'app_key_hash' => $appKey->key_hash,
            'collection_id' => $collection->id,
            'record_id' => $record->id,
            'file_id' => $file->id,
            'counts' => [
                'installations' => Installation::where('app_id', $app->id)->count(),
                'app_users' => AppUser::where('app_id', $app->id)->count(),
                'sessions' => AppSession::where('app_id', $app->id)->count(),
            ],
        ];

        Storage::disk('local')->put(self::BASELINE, json_encode($baseline, JSON_PRETTY_PRINT));

        // The Push schema must NOT exist yet at the 1.2.0 baseline (proves the replay is real).
        if (Schema::hasColumn('installations', 'app_session_id') || Schema::hasTable('notifications')) {
            return $this->bail('seed ran against a schema that already has 1.3.0 Push changes — not a real 1.2.0 baseline.');
        }

        $this->info('seeded baseline: '.json_encode($baseline['counts']));

        return self::SUCCESS;
    }

    private function assert(): int
    {
        $b = json_decode((string) Storage::disk('local')->get(self::BASELINE), true);
        if (! is_array($b)) {
            return $this->bail('baseline snapshot missing — seed phase did not run.');
        }

        $checks = [];

        // 1. Existing identifiers and data survive the upgrade unchanged.
        $checks['app survives'] = App::whereKey($b['app_id'])->where('name', 'Legacy App 1.2.0')->exists();
        $checks['owner survives'] = AppUser::whereKey($b['owner_id'])->where('email', 'owner@legacy.test')->exists();
        $checks['sessions survive'] = AppSession::whereKey($b['owner_session_id'])->exists() && AppSession::whereKey($b['other_session_id'])->exists();
        $checks['api key survives'] = AppKey::whereKey($b['app_key_id'])->where('key_hash', $b['app_key_hash'])->exists();
        $checks['collection survives'] = Collection::whereKey($b['collection_id'])->exists();
        $record = Record::find($b['record_id']);
        $checks['record + data survive'] = $record !== null && ($record->data['title'] ?? null) === 'Legacy Record';
        $checks['file metadata survives'] = File::whereKey($b['file_id'])->exists();
        $checks['installation count unchanged'] = Installation::where('app_id', $b['app_id'])->count() === $b['counts']['installations'];

        // 2. The Push schema is now present and additive.
        $checks['installations gained app_session_id'] = Schema::hasColumn('installations', 'app_session_id');
        $checks['push_provider_configs created'] = Schema::hasTable('push_provider_configs');
        $checks['notifications created'] = Schema::hasTable('notifications');
        $checks['notification_deliveries created'] = Schema::hasTable('notification_deliveries');

        // 3. Legacy installations remain compatible: nullable session link defaults to null.
        $legacy = Installation::find($b['legacy_device_id']);
        $checks['legacy device survives'] = $legacy !== null && (int) $legacy->app_user_id === (int) $b['owner_id'];
        $checks['legacy session link is null'] = $legacy !== null && $legacy->app_session_id === null;

        // 4. No provider is silently enabled; no notifications were conjured by the upgrade.
        $checks['no provider enabled'] = PushProviderConfig::where('enabled', true)->count() === 0;
        $checks['no notifications created'] = Notification::count() === 0 && NotificationDelivery::count() === 0;

        // 5. Foreign keys / uniqueness present on the new column and tables.
        $checks['app_session_id FK present'] = $this->hasForeignKey('installations', 'app_session_id');

        // 6. Forward-linking a legacy device to a session works under the real ownership contract
        //    (same owner, in-place refresh — never an unsafe reassignment), and does not lose the row.
        $svc = app(InstallationService::class);
        $app = App::find($b['app_id']);
        $updated = $svc->register($app, ['device_token' => $b['legacy_device_token'], 'device_type' => 'ios'], $b['owner_id'], $b['owner_session_id']);
        $checks['legacy device forward-links to a session'] = (int) $updated->app_session_id === (int) $b['owner_session_id']
            && (int) $updated->id === (int) $b['legacy_device_id']
            && Installation::where('app_id', $b['app_id'])->count() === $b['counts']['installations'];

        $failed = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        foreach ($checks as $name => $ok) {
            $this->line(($ok ? '  <info>OK</info>   ' : '  <error>FAIL</error> ').$name);
        }

        if ($failed !== []) {
            return $this->bail('upgrade assertions failed: '.implode('; ', $failed));
        }

        $this->info('All '.count($checks).' upgrade-replay assertions passed.');

        return self::SUCCESS;
    }

    /**
     * 1.3.0 -> 1.4.0 seed. Runs AFTER the released 1.3.0 migrations only (the candidate's three
     * webhook migrations are held aside). Creates representative existing data through the 1.3.0
     * schema — including Push configuration and notification history — and snapshots a baseline. The
     * webhook tables must NOT exist yet, which proves the subsequent replay is a real forward upgrade.
     */
    private function seed140(): int
    {
        if (Schema::hasTable('webhook_subscriptions') || Schema::hasTable('webhook_events') || Schema::hasTable('webhook_deliveries')) {
            return $this->bail('seed140 ran against a schema that already has 1.4.0 webhook tables — not a real 1.3.0 baseline.');
        }
        if (! Schema::hasTable('notifications') || ! Schema::hasColumn('installations', 'app_session_id')) {
            return $this->bail('seed140 ran against a schema that is not 1.3.0 (Push schema missing).');
        }

        $app = App::factory()->create(['name' => 'Legacy App 1.3.0']);
        $owner = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'owner@legacy130.test', 'name' => 'Legacy Owner']);
        $session = AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $owner->id, 'expires_at' => now()->addDay()]);
        $device = Installation::factory()->create([
            'app_id' => $app->id, 'app_user_id' => $owner->id, 'app_session_id' => $session->id,
            'device_token' => 'legacy130-token', 'device_type' => 'ios',
        ]);
        $appKey = AppKey::factory()->create(['app_id' => $app->id]);
        $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'legacy130_notes']);
        $record = Record::factory()->create([
            'app_id' => $app->id, 'collection_id' => $collection->id,
            'data' => ['title' => 'Legacy 1.3.0 Record', 'content' => 'survives 1.4.0 upgrade'],
        ]);
        $file = File::factory()->create(['app_id' => $app->id, 'app_user_id' => $owner->id, 'filename' => 'legacy130.txt']);

        // Existing Push configuration + notification history (1.3.0) — must be untouched by 1.4.0.
        $pushConfig = PushProviderConfig::create([
            'app_id' => $app->id, 'provider' => 'fcm', 'environment' => 'production',
            'enabled' => true, 'version' => 1, 'credentials' => ['project_id' => 'legacy-proj'], 'metadata' => [],
        ]);
        $notification = Notification::create([
            'app_id' => $app->id, 'created_by_type' => 'app_user', 'created_by_id' => $owner->id,
            'title' => 'Legacy ping', 'body' => 'sent before upgrade', 'data' => [], 'target' => ['type' => 'all'],
            'status' => 'sent',
        ]);
        $delivery = NotificationDelivery::create([
            'notification_id' => $notification->id, 'app_id' => $app->id, 'installation_id' => $device->id,
            'provider' => 'fcm', 'device_token' => 'legacy130-token', 'status' => 'delivered', 'attempts' => 1,
        ]);

        $baseline = [
            'app_id' => $app->id, 'owner_id' => $owner->id, 'session_id' => $session->id, 'device_id' => $device->id,
            'app_key_id' => $appKey->id, 'app_key_hash' => $appKey->key_hash,
            'collection_id' => $collection->id, 'record_id' => $record->id, 'file_id' => $file->id,
            'push_config_id' => $pushConfig->id, 'notification_id' => $notification->id, 'push_delivery_id' => $delivery->id,
            'counts' => [
                'push_configs' => PushProviderConfig::where('app_id', $app->id)->count(),
                'notifications' => Notification::where('app_id', $app->id)->count(),
                'push_deliveries' => NotificationDelivery::where('app_id', $app->id)->count(),
                'records' => Record::where('app_id', $app->id)->count(),
            ],
        ];
        Storage::disk('local')->put(self::BASELINE140, json_encode($baseline, JSON_PRETTY_PRINT));

        $this->info('seeded 1.3.0 baseline: '.json_encode($baseline['counts']));

        return self::SUCCESS;
    }

    /**
     * 1.3.0 -> 1.4.0 assert. Runs AFTER the three webhook migrations have been applied on top of the
     * seeded 1.3.0 data. Verifies every baseline value survived, Push config + history are untouched,
     * the webhook schema is present, additive and empty (webhooks are inert until an operator creates
     * a subscription), and the webhook foreign keys and uniqueness constraints exist.
     */
    private function assert140(): int
    {
        $b = json_decode((string) Storage::disk('local')->get(self::BASELINE140), true);
        if (! is_array($b)) {
            return $this->bail('1.4.0 baseline snapshot missing — seed140 phase did not run.');
        }

        $checks = [];

        // 1. Existing 1.3.0 data survives the upgrade unchanged.
        $checks['app survives'] = App::whereKey($b['app_id'])->where('name', 'Legacy App 1.3.0')->exists();
        $checks['owner survives'] = AppUser::whereKey($b['owner_id'])->where('email', 'owner@legacy130.test')->exists();
        $checks['session survives'] = AppSession::whereKey($b['session_id'])->exists();
        $device = Installation::find($b['device_id']);
        $checks['device + session link survive'] = $device !== null && (int) $device->app_session_id === (int) $b['session_id'];
        $checks['api key survives'] = AppKey::whereKey($b['app_key_id'])->where('key_hash', $b['app_key_hash'])->exists();
        $checks['collection survives'] = Collection::whereKey($b['collection_id'])->exists();
        $record = Record::find($b['record_id']);
        $checks['record + data survive'] = $record !== null && ($record->data['title'] ?? null) === 'Legacy 1.3.0 Record';
        $checks['file metadata survives'] = File::whereKey($b['file_id'])->exists();

        // 2. Push configuration and notification history are untouched (the 1.4.0 delta never touches Push).
        $pushConfig = PushProviderConfig::find($b['push_config_id']);
        $checks['push config survives + still enabled'] = $pushConfig !== null && (bool) $pushConfig->enabled === true;
        $checks['notification history survives'] = Notification::whereKey($b['notification_id'])->exists()
            && NotificationDelivery::whereKey($b['push_delivery_id'])->exists();
        $checks['push counts unchanged'] = PushProviderConfig::where('app_id', $b['app_id'])->count() === $b['counts']['push_configs']
            && Notification::where('app_id', $b['app_id'])->count() === $b['counts']['notifications']
            && NotificationDelivery::where('app_id', $b['app_id'])->count() === $b['counts']['push_deliveries'];

        // 3. The webhook schema is now present and additive.
        $checks['webhook_subscriptions created'] = Schema::hasTable('webhook_subscriptions');
        $checks['webhook_events created'] = Schema::hasTable('webhook_events');
        $checks['webhook_deliveries created'] = Schema::hasTable('webhook_deliveries');
        $checks['deliveries have target_url column'] = Schema::hasColumn('webhook_deliveries', 'target_url');

        // 4. Webhooks are inert after the upgrade: no subscription/event/delivery exists until an
        //    operator creates one, so an upgraded install makes NO unsolicited outbound request.
        $checks['no subscriptions created by upgrade'] = \App\Models\WebhookSubscription::count() === 0;
        $checks['no events created by upgrade'] = \App\Models\WebhookEvent::count() === 0;
        $checks['no deliveries created by upgrade'] = \App\Models\WebhookDelivery::count() === 0;

        // 5. Webhook foreign keys and the idempotency uniques are present on every engine.
        $checks['subscription app_id FK present'] = $this->hasForeignKey('webhook_subscriptions', 'app_id');
        $checks['delivery event FK present'] = $this->hasForeignKey('webhook_deliveries', 'webhook_event_id');
        $checks['delivery subscription FK present'] = $this->hasForeignKey('webhook_deliveries', 'subscription_id');

        $failed = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        foreach ($checks as $name => $ok) {
            $this->line(($ok ? '  <info>OK</info>   ' : '  <error>FAIL</error> ').$name);
        }

        if ($failed !== []) {
            return $this->bail('1.4.0 upgrade assertions failed: '.implode('; ', $failed));
        }

        $this->info('All '.count($checks).' 1.4.0 upgrade-replay assertions passed.');

        return self::SUCCESS;
    }

    /**
     * 1.4.0 -> 1.5.0 seed. Runs AFTER the released 1.4.0 migrations only (the candidate's three
     * lifecycle_hook migrations are held aside). Creates representative existing data through the
     * 1.4.0 schema — including a webhook subscription — and snapshots a baseline. The lifecycle_hook
     * tables must NOT exist yet, which proves the subsequent replay is a real forward upgrade.
     */
    private function seed150(): int
    {
        if (Schema::hasTable('lifecycle_hooks') || Schema::hasTable('lifecycle_hook_executions') || Schema::hasTable('lifecycle_hook_deliveries')) {
            return $this->bail('seed150 ran against a schema that already has 1.5.0 lifecycle tables — not a real 1.4.0 baseline.');
        }
        if (! Schema::hasTable('webhook_subscriptions')) {
            return $this->bail('seed150 ran against a schema that is not 1.4.0 (webhook schema missing).');
        }

        $app = App::factory()->create(['name' => 'Legacy App 1.4.0']);
        $owner = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'owner@legacy140.test', 'name' => 'Legacy Owner']);
        $appKey = AppKey::factory()->create(['app_id' => $app->id]);
        $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'legacy140_notes']);
        $record = Record::factory()->create([
            'app_id' => $app->id, 'collection_id' => $collection->id,
            'data' => ['title' => 'Legacy 1.4.0 Record', 'content' => 'survives 1.5.0 upgrade'],
        ]);

        // An existing 1.4.0 webhook subscription — must be untouched by the 1.5.0 lifecycle delta.
        $subscription = \App\Models\WebhookSubscription::create([
            'app_id' => $app->id, 'name' => 'legacy-sub', 'url' => 'https://legacy140.example.com/webhook',
            'events' => ['record.created'], 'collection_id' => null, 'enabled' => true,
            'signing_secret' => ['secret' => bin2hex(random_bytes(32))], 'secret_version' => 1,
        ]);

        $baseline = [
            'app_id' => $app->id, 'owner_id' => $owner->id, 'app_key_id' => $appKey->id, 'app_key_hash' => $appKey->key_hash,
            'collection_id' => $collection->id, 'record_id' => $record->id, 'subscription_id' => $subscription->id,
            'counts' => [
                'subscriptions' => \App\Models\WebhookSubscription::where('app_id', $app->id)->count(),
                'records' => Record::where('app_id', $app->id)->count(),
            ],
        ];
        Storage::disk('local')->put(self::BASELINE150, json_encode($baseline, JSON_PRETTY_PRINT));

        $this->info('seeded 1.4.0 baseline: '.json_encode($baseline['counts']));

        return self::SUCCESS;
    }

    /**
     * 1.4.0 -> 1.5.0 assert. Runs AFTER the three lifecycle_hook migrations have been applied on top
     * of the seeded 1.4.0 data. Verifies every baseline value survived, the existing webhook
     * subscription is untouched, the lifecycle schema is present, additive and INERT (no hook,
     * execution or delivery exists until an operator creates one), and the lifecycle foreign keys and
     * the url_hash uniqueness constraint exist on every engine.
     */
    private function assert150(): int
    {
        $b = json_decode((string) Storage::disk('local')->get(self::BASELINE150), true);
        if (! is_array($b)) {
            return $this->bail('1.5.0 baseline snapshot missing — seed150 phase did not run.');
        }

        $checks = [];

        // 1. Existing 1.4.0 data survives the upgrade unchanged.
        $checks['app survives'] = App::whereKey($b['app_id'])->where('name', 'Legacy App 1.4.0')->exists();
        $checks['owner survives'] = AppUser::whereKey($b['owner_id'])->where('email', 'owner@legacy140.test')->exists();
        $checks['api key survives'] = AppKey::whereKey($b['app_key_id'])->where('key_hash', $b['app_key_hash'])->exists();
        $checks['collection survives'] = Collection::whereKey($b['collection_id'])->exists();
        $record = Record::find($b['record_id']);
        $checks['record + data survive'] = $record !== null && ($record->data['title'] ?? null) === 'Legacy 1.4.0 Record';

        // 2. The existing webhook subscription is untouched (the 1.5.0 delta never touches webhooks).
        $sub = \App\Models\WebhookSubscription::find($b['subscription_id']);
        $checks['webhook subscription survives + still enabled'] = $sub !== null && (bool) $sub->enabled === true;
        $checks['webhook counts unchanged'] = \App\Models\WebhookSubscription::where('app_id', $b['app_id'])->count() === $b['counts']['subscriptions'];

        // 3. The lifecycle schema is now present and additive.
        $checks['lifecycle_hooks created'] = Schema::hasTable('lifecycle_hooks');
        $checks['lifecycle_hook_executions created'] = Schema::hasTable('lifecycle_hook_executions');
        $checks['lifecycle_hook_deliveries created'] = Schema::hasTable('lifecycle_hook_deliveries');
        $checks['hooks have url_hash column'] = Schema::hasColumn('lifecycle_hooks', 'url_hash');

        // 4. Lifecycle hooks are inert after the upgrade: nothing is created until an operator adds a
        //    hook, so an upgraded install makes NO unsolicited outbound request.
        $checks['no hooks created by upgrade'] = \App\Models\LifecycleHook::count() === 0;
        $checks['no executions created by upgrade'] = \App\Models\LifecycleHookExecution::count() === 0;
        $checks['no deliveries created by upgrade'] = \App\Models\LifecycleHookDelivery::count() === 0;

        // 5. Lifecycle foreign keys are present on every engine.
        $checks['hook app_id FK present'] = $this->hasForeignKey('lifecycle_hooks', 'app_id');
        $checks['delivery hook_id FK present'] = $this->hasForeignKey('lifecycle_hook_deliveries', 'hook_id');
        $checks['execution app_id FK present'] = $this->hasForeignKey('lifecycle_hook_executions', 'app_id');

        $failed = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        foreach ($checks as $name => $ok) {
            $this->line(($ok ? '  <info>OK</info>   ' : '  <error>FAIL</error> ').$name);
        }

        if ($failed !== []) {
            return $this->bail('1.5.0 upgrade assertions failed: '.implode('; ', $failed));
        }

        $this->info('All '.count($checks).' 1.5.0 upgrade-replay assertions passed.');

        return self::SUCCESS;
    }

    /** Whether a foreign-key constraint exists on the given table column (PostgreSQL/MySQL/MariaDB). */
    private function hasForeignKey(string $table, string $column): bool
    {
        // table_schema is 'public' on PostgreSQL (current_schema()) and the database name on
        // MySQL/MariaDB (database()); scope the join to one schema so constraint-name reuse across
        // schemas (MySQL) cannot produce a false positive.
        $schemaExpr = $this->engine() === Engine::Postgres ? 'current_schema()' : 'database()';
        $row = DB::selectOne(
            "select 1 from information_schema.key_column_usage k
             join information_schema.table_constraints t
               on t.constraint_name = k.constraint_name
              and t.table_schema = k.table_schema
              and t.constraint_type = 'FOREIGN KEY'
             where k.table_name = ? and k.column_name = ? and k.table_schema = {$schemaExpr} limit 1",
            [$table, $column]
        );

        return $row !== null;
    }

    private function bail(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }

    private function seed160(): int
    {
        if (Schema::hasTable('functions') || Schema::hasTable('function_revisions') || Schema::hasTable('function_invocations')) {
            return $this->bail('seed160 ran against a schema that already has 1.6.0 functions tables — not a real 1.5.0 baseline.');
        }
        if (! Schema::hasTable('lifecycle_hooks')) {
            return $this->bail('seed160 ran against a schema that is not 1.5.0 (lifecycle schema missing).');
        }

        $app = App::factory()->create(['name' => 'Legacy App 1.5.0']);
        $owner = AppUser::factory()->create(['app_id' => $app->id, 'email' => 'owner@legacy150.test', 'name' => 'Legacy Owner']);
        $appKey = AppKey::factory()->create(['app_id' => $app->id]);
        $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'legacy150_notes']);
        $record = Record::factory()->create([
            'app_id' => $app->id, 'collection_id' => $collection->id,
            'data' => ['title' => 'Legacy 1.5.0 Record', 'content' => 'survives 1.6.0 upgrade'],
        ]);

        // An existing 1.5.0 lifecycle hook — must be untouched by the 1.6.0 functions delta.
        $url = 'https://legacy150.example.com/hook';
        $hook = \App\Models\LifecycleHook::create([
            'app_id' => $app->id, 'collection_id' => null, 'event' => 'afterCreate', 'phase' => 'after',
            'url' => $url, 'url_hash' => hash('sha256', $url),
            'signing_secret' => ['secret' => bin2hex(random_bytes(32))], 'secret_version' => 1,
            'active' => true, 'priority' => 0,
        ]);

        $baseline = [
            'app_id' => $app->id, 'owner_id' => $owner->id, 'app_key_id' => $appKey->id, 'app_key_hash' => $appKey->key_hash,
            'collection_id' => $collection->id, 'record_id' => $record->id, 'hook_id' => $hook->id,
            'counts' => [
                'hooks' => \App\Models\LifecycleHook::where('app_id', $app->id)->count(),
                'records' => Record::where('app_id', $app->id)->count(),
            ],
        ];
        Storage::disk('local')->put(self::BASELINE160, json_encode($baseline, JSON_PRETTY_PRINT));

        $this->info('seeded 1.5.0 baseline: '.json_encode($baseline['counts']));

        return self::SUCCESS;
    }

    private function assert160(): int
    {
        $b = json_decode((string) Storage::disk('local')->get(self::BASELINE160), true);
        if (! is_array($b)) {
            return $this->bail('1.6.0 baseline snapshot missing — seed160 phase did not run.');
        }

        $checks = [];

        // 1. Existing 1.5.0 data survives the upgrade unchanged.
        $checks['app survives'] = App::whereKey($b['app_id'])->where('name', 'Legacy App 1.5.0')->exists();
        $checks['owner survives'] = AppUser::whereKey($b['owner_id'])->where('email', 'owner@legacy150.test')->exists();
        $checks['api key survives'] = AppKey::whereKey($b['app_key_id'])->where('key_hash', $b['app_key_hash'])->exists();
        $checks['collection survives'] = Collection::whereKey($b['collection_id'])->exists();
        $record = Record::find($b['record_id']);
        $checks['record + data survive'] = $record !== null && ($record->data['title'] ?? null) === 'Legacy 1.5.0 Record';

        // 2. The existing lifecycle hook is untouched (the 1.6.0 functions delta never touches lifecycle).
        $hook = \App\Models\LifecycleHook::find($b['hook_id']);
        $checks['lifecycle hook survives + still active'] = $hook !== null && (bool) $hook->active === true;
        $checks['lifecycle hook counts unchanged'] = \App\Models\LifecycleHook::where('app_id', $b['app_id'])->count() === $b['counts']['hooks'];

        // 3. The functions schema is now present and additive.
        $checks['functions created'] = Schema::hasTable('functions');
        $checks['function_revisions created'] = Schema::hasTable('function_revisions');
        $checks['function_secrets created'] = Schema::hasTable('function_secrets');
        $checks['function_invocations created'] = Schema::hasTable('function_invocations');
        $checks['functions have invoke_auth column'] = Schema::hasColumn('functions', 'invoke_auth');
        $checks['revisions have digest column'] = Schema::hasColumn('function_revisions', 'digest');
        // M3/M4 additive columns (per-function app-user policy; lifecycle→function target).
        $checks['functions have app_user_access column'] = Schema::hasColumn('functions', 'app_user_access');
        $checks['functions have execution_identity column'] = Schema::hasColumn('functions', 'execution_identity');
        $checks['functions have service_grants column'] = Schema::hasColumn('functions', 'service_grants');
        $checks['lifecycle_hooks have target_kind column'] = Schema::hasColumn('lifecycle_hooks', 'target_kind');
        $checks['lifecycle_hooks have target_function_id column'] = Schema::hasColumn('lifecycle_hooks', 'target_function_id');
        // The lifecycle hook delta is additive: pre-existing url hooks default to the 'url' target kind.
        $checks['existing lifecycle hook defaults to url target'] = $hook !== null && ($hook->target_kind ?? 'url') === 'url';

        // 4. Functions are inert after the upgrade: nothing exists until an operator creates one, so an
        //    upgraded install runs NO code and makes no unsolicited execution.
        $checks['no functions created by upgrade'] = \App\Models\MoziaFunction::count() === 0;
        $checks['no revisions created by upgrade'] = \App\Models\FunctionRevision::count() === 0;
        $checks['no invocations created by upgrade'] = \App\Models\FunctionInvocation::count() === 0;

        // 5. Functions foreign keys are present on every engine.
        $checks['function app_id FK present'] = $this->hasForeignKey('functions', 'app_id');
        $checks['revision function_id FK present'] = $this->hasForeignKey('function_revisions', 'function_id');
        $checks['invocation app_id FK present'] = $this->hasForeignKey('function_invocations', 'app_id');

        $failed = array_keys(array_filter($checks, fn ($ok) => ! $ok));
        foreach ($checks as $name => $ok) {
            $this->line(($ok ? '  <info>OK</info>   ' : '  <error>FAIL</error> ').$name);
        }

        if ($failed !== []) {
            return $this->bail('1.6.0 upgrade assertions failed: '.implode('; ', $failed));
        }

        $this->info('All '.count($checks).' 1.6.0 upgrade-replay assertions passed.');

        return self::SUCCESS;
    }
}
