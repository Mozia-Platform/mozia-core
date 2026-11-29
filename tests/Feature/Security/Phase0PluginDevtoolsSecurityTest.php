<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Events\PluginConfigurationChanged;
use App\Models\ApiRequestLog;
use App\Models\AppPlugin;
use App\Models\User;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
 * Payments is the only bundled plugin with a secret config field, so the secret-handling
 * tests below run against it. Since REL-06 it is opt-in (MOZIA_PAYMENTS_ENABLED), so this
 * file loads it the way an opted-in deployment would.
 */
beforeEach(function (): void {
    config(['mozia.payments.enabled' => true]);
    config(['mozia.plugins.enabled' => [...config('mozia.plugins.enabled'), \Plugins\Payments\PaymentsPlugin::class]]);
    app(\App\Support\Plugins\PluginManager::class)->discover();
});

function phase0Cs2Member(App $app, string $role): User
{
    $user = User::factory()->create();
    $app->users()->attach($user->id, ['role' => $role]);

    return $user;
}

function phase0Cs2Key(App $app, AppKeyType $type, ?array $scopes = null): string
{
    $rawKey = AppKey::generateKeyValue($type);

    AppKey::query()->create([
        'app_id' => $app->id,
        'name' => "Change Set 2 {$type->value}",
        'key_type' => $type,
        'key_value' => $rawKey,
        'key_hash' => AppKey::hashKeyValue($rawKey),
        'scopes' => $scopes,
    ]);

    return $rawKey;
}

it('stores plugin secrets encrypted and returns presence metadata only', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $secret = 'synthetic_plugin_secret_cs2';

    $response = $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => 'payments',
        'config' => [
            'stripe_publishable_key' => 'pk_test_synthetic',
            'stripe_secret_key' => $secret,
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.config.stripe_publishable_key', 'pk_test_synthetic')
        ->assertJsonPath('data.secret_fields.stripe_secret_key.configured', true)
        ->assertJsonMissing(['stripe_secret_key' => $secret]);
    expect($response->getContent())->not->toContain($secret);

    $stored = (string) DB::table('app_plugins')->where('app_id', $app->id)->value('config');
    expect($stored)->not->toContain($secret);
    expect(AppPlugin::query()->where('app_id', $app->id)->firstOrFail()->config['stripe_secret_key'])
        ->toBe($secret);
});

it('preserves rotates and explicitly removes plugin secrets without disclosure', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $original = 'synthetic_original_cs2';
    $rotated = 'synthetic_rotated_cs2';

    $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => 'payments',
        'config' => ['stripe_secret_key' => $original],
    ])->assertCreated();

    $partial = $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/plugins/payments", [
        'config' => ['stripe_publishable_key' => 'pk_test_changed'],
    ]);
    $partial->assertOk()->assertJsonPath('data.secret_fields.stripe_secret_key.configured', true);
    expect($app->plugins()->where('plugin_id', 'payments')->firstOrFail()->config['stripe_secret_key'])
        ->toBe($original);

    $rotation = $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/plugins/payments", [
        'config' => ['stripe_secret_key' => $rotated],
    ]);
    expect($rotation->getContent())->not->toContain($rotated);
    expect($app->plugins()->where('plugin_id', 'payments')->firstOrFail()->config['stripe_secret_key'])
        ->toBe($rotated);

    $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/plugins/payments", [
        'remove_secret_fields' => ['stripe_secret_key'],
    ])->assertOk()->assertJsonPath('data.secret_fields.stripe_secret_key.configured', false);
    expect($app->plugins()->where('plugin_id', 'payments')->firstOrFail()->config)
        ->not->toHaveKey('stripe_secret_key');
});

it('does not disclose plugin secrets through validation responses request logs or audit events', function (): void {
    Event::fake([PluginConfigurationChanged::class]);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $secret = 'synthetic_no_log_cs2';

    $response = $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => 'payments',
        'config' => ['stripe_secret_key' => $secret],
    ]);

    $response->assertCreated();
    expect($response->getContent())->not->toContain($secret);

    $logPayload = ApiRequestLog::query()
        ->where('app_id', $app->id)
        ->get(['request_body', 'response_body'])
        ->toJson();
    expect($logPayload)->not->toContain($secret);

    Event::assertDispatched(PluginConfigurationChanged::class, function (PluginConfigurationChanged $event) use ($secret): bool {
        return ! str_contains(json_encode($event) ?: '', $secret);
    });

    $invalid = $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => ['invalid'],
        'config' => ['stripe_secret_key' => $secret],
    ]);
    $invalid->assertUnprocessable();
    expect($invalid->getContent())->not->toContain($secret);

    $unavailable = $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => 'unavailable-plugin',
        'config' => ['stripe_secret_key' => $secret],
    ]);
    $unavailable->assertNotFound();
    expect($unavailable->getContent())->not->toContain($secret)
        ->and($unavailable->getContent())->not->toContain('unavailable-plugin');
});

it('requires dedicated app permissions for plugin reads and management', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $admin = phase0Cs2Member($app, 'admin');
    $viewer = phase0Cs2Member($app, 'viewer');

    $this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/plugins")->assertOk();
    $this->actingAs($admin, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => 'search',
    ])->assertCreated();

    $this->actingAs($viewer, 'sanctum')->getJson("/api/apps/{$app->id}/plugins")
        ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    $this->actingAs($viewer, 'sanctum')->postJson("/api/apps/{$app->id}/plugins", [
        'plugin_id' => 'analytics',
    ])->assertForbidden();
    $this->actingAs($viewer, 'sanctum')->putJson("/api/apps/{$app->id}/plugins/search", [
        'enabled' => false,
    ])->assertForbidden();
    $this->actingAs($viewer, 'sanctum')->deleteJson("/api/apps/{$app->id}/plugins/search")
        ->assertForbidden();
});

it('rejects cross-app plugin access and every app key including custom scope escalation', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $otherApp = App::factory()->create();
    $master = phase0Cs2Key($app, AppKeyType::MasterKey);
    $public = phase0Cs2Key($app, AppKeyType::JavascriptKey, ['plugin.manage', 'plugin.read']);

    $this->withHeader('X-Mozia-Api-Key', $master)
        ->getJson("/api/apps/{$app->id}/plugins")->assertForbidden();
    $this->withHeader('X-Mozia-Api-Key', $public)
        ->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'search'])->assertForbidden();
    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$otherApp->id}/plugins")->assertForbidden();
});

it('keeps devtools disabled by default', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")
        ->assertNotFound()
        ->assertJsonPath('code', 'DEVTOOLS_DISABLED');
});

it('requires explicit devtools permissions when intentionally enabled', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $admin = phase0Cs2Member($app, 'admin');
    $viewer = phase0Cs2Member($app, 'viewer');

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")->assertOk();
    $this->actingAs($admin, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")->assertOk();
    $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")->assertForbidden();
});

it('denies devtools to app keys and rejects cross-app dashboard access', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $otherApp = App::factory()->create();
    $master = phase0Cs2Key($app, AppKeyType::MasterKey);
    $public = phase0Cs2Key($app, AppKeyType::ClientKey, ['devtools.read', 'devtools.replay']);

    $this->withHeader('X-Mozia-Api-Key', $master)
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")->assertForbidden();
    $this->withHeader('X-Mozia-Api-Key', $public)
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")->assertForbidden();
    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$otherApp->id}/devtools/api-logs")->assertForbidden();
});

it('sanitizes sensitive devtools diagnostics and replay output', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $secret = 'synthetic_diagnostic_secret_cs2';
    $log = ApiRequestLog::query()->create([
        'app_id' => $app->id,
        'method' => 'POST',
        'endpoint' => 'api/apps/example/plugins',
        'status_code' => 201,
        'request_headers' => ['authorization' => "Bearer {$secret}"],
        'request_body' => ['config' => ['stripe_secret_key' => $secret]],
        'response_body' => ['token' => $secret],
        'created_at' => now(),
    ]);

    $logs = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs");
    $logs->assertOk();
    expect($logs->getContent())->not->toContain($secret);

    $replay = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => $log->id]);
    $replay->assertOk();
    expect($replay->getContent())->not->toContain($secret);
});

it('migrates legacy plaintext plugin configuration idempotently without plaintext rollback', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $secret = 'synthetic_legacy_secret_cs2';
    $pluginId = DB::table('app_plugins')->insertGetId([
        'app_id' => $app->id,
        'plugin_id' => 'payments',
        'config' => json_encode(['stripe_secret_key' => $secret]),
        'enabled' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $migration = require database_path('migrations/2026_10_23_191628_encrypt_existing_plugin_configuration_and_add_security_permissions.php');

    $migration->up();
    $firstEncryptedValue = (string) DB::table('app_plugins')->where('id', $pluginId)->value('config');
    $migration->up();
    $secondEncryptedValue = (string) DB::table('app_plugins')->where('id', $pluginId)->value('config');

    expect($firstEncryptedValue)->not->toContain($secret)
        ->and($secondEncryptedValue)->toBe($firstEncryptedValue)
        ->and(AppPlugin::query()->findOrFail($pluginId)->config['stripe_secret_key'])->toBe($secret);

    $migration->down();
    expect((string) DB::table('app_plugins')->where('id', $pluginId)->value('config'))
        ->not->toContain($secret);
});

it('separates devtools read permission from replay permission', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = App::factory()->create();
    $reader = User::factory()->create();
    AppRole::query()->create([
        'app_id' => $app->id,
        'name' => 'Diagnostics Reader',
        'slug' => 'diagnostics-reader',
        'permissions' => [Permission::DevtoolsRead->value => true],
        'is_system' => false,
    ]);
    $app->users()->attach($reader->id, ['role' => 'diagnostics-reader']);
    $log = ApiRequestLog::query()->create([
        'app_id' => $app->id,
        'method' => 'GET',
        'endpoint' => 'api/example',
        'status_code' => 200,
        'created_at' => now(),
    ]);

    $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")->assertOk();
    $this->actingAs($reader, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => $log->id])
        ->assertForbidden();
});

it('protects every devtools dashboard page with the explicit permission', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $viewer = phase0Cs2Member($app, 'viewer');
    $paths = [
        'query-playground',
        'realtime-tester',
        'event-logs',
        'time-travel',
        'query-analyzer',
        'event-inspector',
        'subscription-visualizer',
        'api-debugger',
    ];

    foreach ($paths as $path) {
        $this->actingAs($viewer)->get("/apps/{$app->id}/devtools/{$path}")->assertForbidden();
    }
});

it('applies record and field ACLs to devtools record diagnostics', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = App::factory()->create();
    $reader = User::factory()->create();
    // Record diagnostics need records.read as well as devtools.read (RC2 refinement 5.7).
    AppRole::query()->create([
        'app_id' => $app->id,
        'name' => 'Diagnostics Reader',
        'slug' => 'diagnostics-reader',
        'permissions' => [Permission::DevtoolsRead->value => true, Permission::RecordsRead->value => true],
        'is_system' => false,
    ]);
    $app->users()->attach($reader->id, ['role' => 'diagnostics-reader']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Visible', 'internal_notes' => 'hidden-value-cs2'],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => [
                'hidden_fields' => ['roles' => ['diagnostics-reader' => ['internal_notes']]],
            ],
        ],
    ]);

    $response = $this->actingAs($reader, 'sanctum')->getJson(
        "/api/apps/{$app->id}/devtools/records-by-collection?collection_id={$collection->id}",
    );

    $response->assertOk()->assertJsonPath('data.0.data.title', 'Visible');
    expect($response->getContent())->not->toContain('hidden-value-cs2');
});

it('keeps internal plugin configuration readable without generic serialization disclosure', function (): void {
    $app = App::factory()->create();
    $secret = 'synthetic_internal_service_secret_cs2';
    $plugin = AppPlugin::query()->create([
        'app_id' => $app->id,
        'plugin_id' => 'payments',
        'config' => [
            'stripe_publishable_key' => 'pk_test_internal',
            'stripe_secret_key' => $secret,
            'internal_setting' => 'private-value-cs2',
        ],
        'enabled' => true,
    ]);

    expect($plugin->fresh()->config['stripe_secret_key'])->toBe($secret)
        ->and($plugin->fresh()->toJson())->not->toContain($secret)
        ->and($plugin->fresh()->toJson())->not->toContain('private-value-cs2');
});

it('separates plugin read permission from plugin management permission', function (): void {
    $app = App::factory()->create();
    $reader = User::factory()->create();
    AppRole::query()->create([
        'app_id' => $app->id,
        'name' => 'Plugin Reader',
        'slug' => 'plugin-reader',
        'permissions' => [Permission::PluginRead->value => true],
        'is_system' => false,
    ]);
    $app->users()->attach($reader->id, ['role' => 'plugin-reader']);

    $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/plugins")->assertOk();
    $this->actingAs($reader, 'sanctum')
        ->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'search'])
        ->assertForbidden();
});

it('grants no app key type plugin or devtools administration capabilities', function (): void {
    $registry = app(AppKeyCapabilityRegistry::class);

    foreach (AppKeyType::cases() as $type) {
        expect($registry->capabilitiesFor($type))
            ->not->toContain('plugin.read')
            ->not->toContain('plugin.manage')
            ->not->toContain('devtools.read')
            ->not->toContain('devtools.replay');
    }
});
