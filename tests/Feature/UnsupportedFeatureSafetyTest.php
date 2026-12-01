<?php

use App\Jobs\BroadcastRealtimeEventJob;
use App\Jobs\SendPushNotificationJob;
use App\Models\AppPlugin;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use App\Models\User;
use App\Services\Push\PushService;
use App\Support\Plugins\PluginManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\Installation;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * REL-06: features Core 1.0 does not serve -- push, Cloud Code, payments, billing -- and the
 * conditional ones -- realtime, DevTools -- refuse plainly, cause no side effect, disclose
 * nothing, and never take a supported operation (record writes) down with them.
 */
function ufs(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => null,
    ]);

    return [$owner, $app, $collection];
}

function ufsHook(App $app, Collection $collection, string $event = CloudHook::EVENT_BEFORE_SAVE, bool $active = true): CloudHook
{
    CloudFunction::query()->firstOrCreate(
        ['app_id' => $app->id, 'name' => 'validateOrder'],
        ['code' => 'return $params;'],
    );

    return CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => $event,
        'function_name' => 'validateOrder',
        'active' => $active,
    ]);
}

/** The opt-in a deployment makes with MOZIA_PAYMENTS_ENABLED=true, applied after boot. */
function ufsEnablePayments(): void
{
    config(['mozia.payments.enabled' => true]);
    config(['mozia.plugins.enabled' => [...config('mozia.plugins.enabled'), \Plugins\Payments\PaymentsPlugin::class]]);

    $manager = app(PluginManager::class);
    $manager->discover();
    Route::middleware('api')->group(fn () => $manager->get('payments')->routes());
    app('router')->getRoutes()->refreshNameLookups();
}

function ufsTransport(): void
{
    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', 'test-key');
    config()->set('broadcasting.connections.reverb.secret', 'test-secret');
    config()->set('broadcasting.connections.reverb.app_id', 'test-app-id');
}

// --- Push -----------------------------------------------------------------------------

test('push send answers 501 PUSH_UNAVAILABLE and queues no delivery job', function (): void {
    Queue::fake();
    config(['mozia.push.fcm.server_key' => 'ufs-fcm-server-key-value']);
    [$owner, $app] = ufs();
    Installation::factory()->count(2)->create([
        'app_id' => $app->id,
        'device_token' => fn () => 'token_'.fake()->unique()->uuid(),
        'push_type' => 'fcm',
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Sale', 'body' => 'Now on', 'broadcast' => true]);

    $response->assertStatus(501)
        ->assertJsonPath('code', 'PUSH_UNAVAILABLE')
        ->assertJsonPath('success', false)
        ->assertJsonMissingPath('data');
    expect(str_contains($response->getContent(), 'ufs-fcm-server-key-value'))->toBeFalse('credential disclosed');
    Queue::assertNothingPushed();
});

test('push refusal is JSON even for a client that did not ask for JSON', function (): void {
    Queue::fake();
    [$owner, $app] = ufs();

    $this->actingAs($owner, 'sanctum')
        ->post("/api/apps/{$app->id}/push/send", ['title' => 'Sale', 'body' => 'Now on', 'broadcast' => true])
        ->assertStatus(501)
        ->assertJsonPath('code', 'PUSH_UNAVAILABLE');
    Queue::assertNothingPushed();
});

test('a push job queued before the upgrade makes no call to the obsolete providers', function (): void {
    Http::fake();
    config([
        'mozia.push.fcm.server_key' => 'ufs-fcm-server-key-value',
        'mozia.push.apns.team_id' => 'TEAM',
        'mozia.push.apns.key_id' => 'KEY',
    ]);
    [, $app] = ufs();

    foreach (['fcm', 'apns'] as $type) {
        $installation = Installation::factory()->create([
            'app_id' => $app->id,
            'device_token' => "token_{$type}",
            'push_type' => $type,
        ]);

        (new SendPushNotificationJob($installation->id, ['title' => 'Old', 'body' => 'Queued']))
            ->handle(app(PushService::class));
    }

    Http::assertNothingSent();
});

// --- Cloud Code -----------------------------------------------------------------------

test('a hook cannot be created against another app\'s collection', function (): void {
    [$owner, $app] = ufs();
    [, , $foreign] = ufs();
    CloudFunction::query()->create(['app_id' => $app->id, 'name' => 'validateOrder', 'code' => 'return 1;']);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/hooks", [
            'collection_id' => $foreign->id,
            'event_type' => 'beforeSave',
            'function_name' => 'validateOrder',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('collection_id');

    expect(CloudHook::query()->where('collection_id', $foreign->id)->exists())->toBeFalse();
});

test('creating a hook is refused with 503 CLOUD_CODE_DISABLED and stores nothing', function (): void {
    [$owner, $app, $collection] = ufs();
    CloudFunction::query()->create(['app_id' => $app->id, 'name' => 'validateOrder', 'code' => 'return 1;']);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/hooks", [
            'collection_id' => $collection->id,
            'event_type' => 'beforeSave',
            'function_name' => 'validateOrder',
        ])
        ->assertStatus(503)
        ->assertJsonPath('code', 'CLOUD_CODE_DISABLED');

    expect(CloudHook::query()->where('app_id', $app->id)->exists())->toBeFalse();
});

test('an inactive hook cannot be activated, and an active one can be switched off', function (): void {
    [$owner, $app, $collection] = ufs();
    $inactive = ufsHook($app, $collection, CloudHook::EVENT_BEFORE_SAVE, active: false);
    $active = ufsHook($app, $collection, CloudHook::EVENT_BEFORE_DELETE);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/hooks/{$inactive->id}", ['active' => true])
        ->assertStatus(503)
        ->assertJsonPath('code', 'CLOUD_CODE_DISABLED');
    expect($inactive->fresh()->active)->toBeFalse();

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/hooks/{$active->id}", ['active' => false])
        ->assertOk()
        ->assertJsonPath('data.active', false);
});

test('an active hook cannot be re-pointed at another collection', function (): void {
    [$owner, $app, $collection] = ufs();
    $other = Collection::factory()->create(['app_id' => $app->id, 'name' => 'invoices', 'schema' => null]);
    $hook = ufsHook($app, $collection);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/hooks/{$hook->id}", ['collection_id' => $other->id])
        ->assertStatus(503);

    expect($hook->fresh()->collection_id)->toBe($collection->id);
});

test('another app\'s hook cannot be read, changed or deleted through this app', function (): void {
    [$owner, $app] = ufs();
    [, $otherApp, $otherCollection] = ufs();
    $foreign = ufsHook($otherApp, $otherCollection);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/hooks/{$foreign->id}", ['active' => false])
        ->assertNotFound();
    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/hooks/{$foreign->id}")
        ->assertNotFound();
    expect(collect($this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/hooks")->json('data'))->pluck('id'))
        ->not->toContain($foreign->id);

    expect($foreign->fresh()->active)->toBeTrue();
});

test('an existing active hook keeps failing writes closed, as JSON even without an Accept header', function (): void {
    [$owner, $app, $collection] = ufs();
    ufsHook($app, $collection);

    $this->actingAs($owner, 'sanctum')
        ->post("/api/apps/{$app->id}/collections/{$collection->id}/records", ['data' => ['total' => 5]])
        ->assertStatus(503)
        ->assertJsonPath('code', 'CLOUD_CODE_DISABLED');

    expect(Record::query()->where('collection_id', $collection->id)->exists())->toBeFalse();
});

test('the hooks command reports and dry-runs without changing anything', function (): void {
    Log::spy();
    [, $app, $collection] = ufs();
    [, , $foreign] = ufs();
    $blocking = ufsHook($app, $collection);
    $stray = CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $foreign->id,
        'event_type' => 'afterDelete',
        'function_name' => 'validateOrder',
        'active' => true,
    ]);

    $this->artisan('mozia:cloud-code-hooks')
        ->expectsOutputToContain('creates and updates refused')
        ->expectsOutputToContain('none: collection belongs to another app')
        ->expectsOutputToContain('2 active hook(s); 1 collection(s) refuse writes')
        ->expectsOutputToContain('Nothing was changed')
        ->assertExitCode(0);

    $this->artisan('mozia:cloud-code-hooks', ['--deactivate' => true, '--dry-run' => true])
        ->expectsOutputToContain('Dry run: 2 hook(s) would be deactivated. Nothing was changed.')
        ->assertExitCode(0);

    expect($blocking->fresh()->active)->toBeTrue()
        ->and($stray->fresh()->active)->toBeTrue();
    Log::shouldNotHaveReceived('notice');
});

test('the hooks command deactivates only on confirmation, logs identifiers only, and is idempotent', function (): void {
    Log::spy();
    [$owner, $app, $collection] = ufs();
    $hook = ufsHook($app, $collection);

    $this->artisan('mozia:cloud-code-hooks', ['--deactivate' => true])
        ->expectsConfirmation('Deactivate these 1 hook(s)?', 'no')
        ->assertExitCode(1);
    expect($hook->fresh()->active)->toBeTrue();

    $this->artisan('mozia:cloud-code-hooks', ['--deactivate' => true])
        ->expectsConfirmation('Deactivate these 1 hook(s)?', 'yes')
        ->expectsOutputToContain('Deactivated 1 hook(s)')
        ->assertExitCode(0);

    expect($hook->fresh()->active)->toBeFalse()
        ->and(CloudHook::query()->whereKey($hook->id)->exists())->toBeTrue();
    Log::shouldHaveReceived('notice')->once()->withArgs(function (string $message, array $context) use ($hook, $app): bool {
        return $context['hook_ids'] === [$hook->id]
            && $context['app_ids'] === [$app->id]
            && ! str_contains(json_encode($context), 'return $params');
    });

    $this->artisan('mozia:cloud-code-hooks', ['--deactivate' => true, '--force' => true])
        ->expectsOutputToContain('No active Cloud Code hooks')
        ->assertExitCode(0);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", ['data' => ['total' => 5]])
        ->assertCreated();
});

test('the hooks command limited to one app leaves other apps\' hooks alone', function (): void {
    [, $app, $collection] = ufs();
    [, $otherApp, $otherCollection] = ufs();
    $mine = ufsHook($app, $collection);
    $theirs = ufsHook($otherApp, $otherCollection);

    $this->artisan('mozia:cloud-code-hooks', ['--app' => $app->id, '--deactivate' => true, '--force' => true])
        ->assertExitCode(0);

    expect($mine->fresh()->active)->toBeFalse()
        ->and($theirs->fresh()->active)->toBeTrue();
});

// --- Payments and billing -------------------------------------------------------------

test('payments are not loaded by default: routes absent, not offered, stored config untouched', function (): void {
    [$owner, $app] = ufs();
    $plugin = AppPlugin::query()->create([
        'app_id' => $app->id,
        'plugin_id' => 'payments',
        'enabled' => true,
        'config' => ['stripe_publishable_key' => 'pk_test_ufs', 'stripe_secret_key' => 'sk_test_ufs_secret'],
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/payments/create-intent", ['amount' => 500]);

    $response->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    expect(str_contains($response->getContent(), 'sk_test_ufs_secret'))->toBeFalse('credential disclosed');

    expect(collect($this->getJson('/api/plugins')->json('data'))->pluck('id'))->not->toContain('payments');
    expect(collect($this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/plugins")->json('data'))->pluck('id'))
        ->not->toContain('payments');

    expect($plugin->fresh()->config['stripe_secret_key'])->toBe('sk_test_ufs_secret');
});

test('opted-in payments without the Stripe SDK answer 501, not 500, and charge nothing', function (): void {
    expect(class_exists(\Stripe\Stripe::class))->toBeFalse('this test assumes stripe/stripe-php is absent');
    ufsEnablePayments();
    [$owner, $app] = ufs();
    AppPlugin::query()->create([
        'app_id' => $app->id,
        'plugin_id' => 'payments',
        'enabled' => true,
        'config' => ['stripe_secret_key' => 'sk_test_ufs_secret'],
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/payments/create-intent", ['amount' => 500]);

    $response->assertStatus(501)->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
    expect(str_contains($response->getContent(), 'sk_test_ufs_secret'))->toBeFalse('credential disclosed')
        ->and(str_contains($response->getContent(), 'composer'))->toBeFalse('operator detail disclosed');
});

test('opted-in payments without a secret key answer 503 PAYMENTS_NOT_CONFIGURED', function (): void {
    ufsEnablePayments();
    [$owner, $app] = ufs();
    AppPlugin::query()->create(['app_id' => $app->id, 'plugin_id' => 'payments', 'enabled' => true, 'config' => []]);

    // The SDK check comes first; without the SDK this is 501. With it, a missing key is 503.
    $status = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/payments/create-intent", ['amount' => 500])
        ->status();

    expect($status)->toBe(class_exists(\Stripe\Stripe::class) ? 503 : 501);
});

test('Core boots and serves without the private billing package, and exposes no billing route', function (): void {
    [$owner, $app] = ufs();

    expect(config('mozia.hosted'))->toBeFalse()
        ->and(config('billing.enabled'))->toBeFalsy();

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/billing/usage")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/billing/checkout")
        ->assertNotFound();
});

// --- Realtime -------------------------------------------------------------------------

test('with no realtime transport a record write queues no broadcast job', function (): void {
    Queue::fake();
    [$owner, $app, $collection] = ufs();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", ['data' => ['total' => 5]])
        ->assertCreated();

    Queue::assertNotPushed(BroadcastRealtimeEventJob::class);
});

test('a broken realtime queue does not turn a committed record write into an error', function (): void {
    ufsTransport();
    config([
        'queue.realtime_connection' => 'ufs-broken',
        'queue.connections.ufs-broken' => ['driver' => 'redis', 'connection' => 'ufs-missing', 'queue' => 'realtime'],
    ]);
    Log::spy();
    [$owner, $app, $collection] = ufs();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", ['data' => ['total' => 5]])
        ->assertCreated();

    expect(Record::query()->where('collection_id', $collection->id)->count())->toBe(1);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'Realtime event not queued'));
});

test('an unavailable realtime still authenticates before it refuses', function (): void {
    [, $app, $collection] = ufs();

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection_id' => $collection->id])
        ->assertUnauthorized();
});

// --- DevTools and the Dashboard -------------------------------------------------------

test('disabled DevTools answer 404 to the app owner on the API and the pages', function (): void {
    config(['mozia.devtools.enabled' => false]);
    [$owner, $app] = ufs();

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")
        ->assertNotFound()
        ->assertJsonPath('code', 'DEVTOOLS_DISABLED');
    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => 1])
        ->assertNotFound();
    $this->actingAs($owner)->get("/apps/{$app->id}/devtools/api-debugger")->assertNotFound();
});

test('enabled DevTools keep working for a member allowed to use them', function (): void {
    config(['mozia.devtools.enabled' => true]);
    [$owner, $app] = ufs();

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs")
        ->assertOk();
});

test('the Dashboard is told which features this server cannot serve', function (): void {
    config(['mozia.devtools.enabled' => false]);
    [$owner, $app] = ufs();

    $this->withoutVite()
        ->actingAs($owner)
        ->get("/apps/{$app->id}/push")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            // Push CAN be served since Core 1.3.0 (the engine ships); cloudCode and devtools
            // remain unavailable here, so the page is still told the truth about them.
            ->where('features.push', true)
            ->where('features.cloudCode', false)
            ->where('features.devtools', false));
});

test('push availability is a deployment kill switch', function (): void {
    [$owner, $app] = ufs();

    config(['mozia.push.available' => false]);
    $this->withoutVite()
        ->actingAs($owner)
        ->get("/apps/{$app->id}/push")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('features.push', false));
});
