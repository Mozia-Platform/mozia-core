<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\ResolveAppContext;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use App\Models\AppPlugin;
use App\Models\User;
use App\Support\Plugins\PluginManager;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Plugins\Payments\PaymentsPlugin;
use Plugins\Payments\StripePaymentIntents;

uses()->group('rate-limit');

/**
 * Core 1.1.2 RC2 — plugin routes and the analytics module routes.
 *
 *  - MZ-2026-008 (module routes): GET /analytics and /analytics/summary, and the Dashboard
 *    analytics page, authorized on membership (`view`), so a member whose custom role
 *    lacks `analytics.read` still read the app's events; `?limit=-1` (or any huge value)
 *    returned every event in one page. They now need `analytics.read` and the page size is
 *    clamped to 1..1000.
 *  - Payments: create-intent and config ran `mozia.context` alone, with no rate limit, on
 *    a route that calls the payment provider. They now run the SDK stack; every refusal
 *    (401, 403, 422, 429, plugin disabled) answers without a provider call. The provider is
 *    always the fake below -- no test here talks to Stripe.
 *  - Rate-limit plugin: `requests_per_minute` was stored and reported but enforced
 *    nowhere. It now lowers -- never raises -- the per-principal SDK limit of its app, and a
 *    value it could not enforce is refused when saved.
 */
dataset('prs public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

/** An app with three analytics events of its own. */
function prsApp(): App
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    Analytic::factory()->count(3)->create([
        'app_id' => $app->id,
        'event' => 'prs_event',
        'payload' => ['marker' => 'PRS-PAYLOAD'],
    ]);

    return $app;
}

function prsKey(App $app, AppKeyType $type, ?array $scopes = null): array
{
    $factory = AppKey::factory()->ofType($type);

    if ($scopes !== null) {
        $factory = $factory->withScopes($scopes);
    }

    return ['X-Mozia-App-Key' => $factory->create(['app_id' => $app->id])->rawKey];
}

function prsSession(App $app): array
{
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $raw = 'mz_session_'.bin2hex(random_bytes(16));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/**
 * A dashboard member of $app holding exactly $permissions through a custom role.
 *
 * @param  array<Permission>  $permissions
 */
function prsMember(App $app, string $slug, array $permissions): User
{
    $member = User::factory()->create();

    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
        'name' => ucfirst($slug),
        'is_system' => false,
        'permissions' => array_fill_keys(array_map(fn (Permission $p): string => $p->value, $permissions), true),
    ]);
    $app->users()->attach($member->id, ['role' => $slug]);

    return $member;
}

function prsLimits(int $perPrincipal, int $app = 6000, int $unauthenticated = 60): void
{
    config([
        'mozia.rate_limit.sdk_requests_per_minute' => $perPrincipal,
        'mozia.rate_limit.app_requests_per_minute' => $app,
        'mozia.rate_limit.unauthenticated_requests_per_minute' => $unauthenticated,
    ]);
}

function prsAssertRateLimited(TestResponse $response, int $limit): void
{
    $response->assertStatus(429)
        ->assertJson(['success' => false, 'message' => 'Rate limit exceeded', 'code' => 'RATE_LIMIT'])
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', (string) $limit)
        ->assertHeader('X-RateLimit-Remaining', '0');
}

function prsAnalytics(App $app, string $path, array $headers = []): TestResponse
{
    return test()->getJson("/api/apps/{$app->id}/analytics{$path}", $headers);
}

/** The list answered with this app's events only. */
function prsAssertListed(TestResponse $response, App $app, int $count = 3): void
{
    $response->assertOk()->assertJsonPath('success', true)->assertJsonCount($count, 'data');

    foreach ($response->json('data') as $event) {
        expect((int) $event['app_id'])->toBe($app->id)
            ->and($event['event'])->toBe('prs_event');
    }
}

/** The summary answered with this app's counts. */
function prsAssertSummarized(TestResponse $response): void
{
    $response->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.prs_event', 3);
}

/** Refused, with nothing of the app's events in the body. */
function prsAssertDenied(TestResponse $response, int $status = 403): void
{
    $response->assertStatus($status)->assertJsonPath('success', false);

    expect($response->getContent())->not->toContain('PRS-PAYLOAD')
        ->and($response->getContent())->not->toContain('prs_event');
}

/** The opt-in a deployment makes with MOZIA_PAYMENTS_ENABLED=true, applied after boot. */
function prsEnablePayments(): void
{
    config(['mozia.payments.enabled' => true]);
    config(['mozia.plugins.enabled' => [...config('mozia.plugins.enabled'), PaymentsPlugin::class]]);

    $manager = app(PluginManager::class);
    $manager->discover();
    Route::middleware('api')->group(fn () => $manager->get('payments')->routes());
    app('router')->getRoutes()->refreshNameLookups();
}

/**
 * The payment provider, faked: it records every PaymentIntent it is asked to create and
 * never leaves the process.
 */
function prsFakeProvider(): StripePaymentIntents
{
    $fake = new class extends StripePaymentIntents
    {
        /** @var array<int, array{secret: string, params: array<string, mixed>}> */
        public array $calls = [];

        public function available(): bool
        {
            return true;
        }

        public function create(string $secretKey, array $params): array
        {
            $this->calls[] = ['secret' => $secretKey, 'params' => $params];
            $n = count($this->calls);

            return ['client_secret' => "pi_prs_{$n}_secret_fake", 'id' => "pi_prs_{$n}"];
        }
    };

    app()->instance(StripePaymentIntents::class, $fake);

    return $fake;
}

/** An app with the payments plugin installed (enabled unless told otherwise). */
function prsPaymentsApp(bool $enabled = true): App
{
    $app = prsApp();

    AppPlugin::query()->create([
        'app_id' => $app->id,
        'plugin_id' => 'payments',
        'enabled' => $enabled,
        'config' => ['stripe_publishable_key' => 'pk_test_prs_publishable', 'stripe_secret_key' => 'sk_test_prs_secret'],
    ]);

    return $app;
}

function prsIntent(App $app, array $headers = [], array $body = ['amount' => 500]): TestResponse
{
    return test()->postJson("/api/apps/{$app->id}/payments/create-intent", $body, $headers);
}

/** Refused before the provider: no intent, no secret, and the fake was never called. */
function prsAssertNoCharge(TestResponse $response, StripePaymentIntents $provider, int $status): void
{
    $response->assertStatus($status)->assertJsonPath('success', false);

    expect($provider->calls)->toBe([])
        ->and($response->getContent())->not->toContain('pi_prs_')
        ->and($response->getContent())->not->toContain('sk_test_prs_secret');
}

function prsRateLimitPlugin(App $app, mixed $requestsPerMinute, bool $enabled = true): void
{
    AppPlugin::query()->create([
        'app_id' => $app->id,
        'plugin_id' => 'rate-limit',
        'enabled' => $enabled,
        'config' => ['requests_per_minute' => $requestsPerMinute],
    ]);
}

/*
|--------------------------------------------------------------------------
| Analytics module routes: analytics.read, not membership
|--------------------------------------------------------------------------
*/

test('keys holding analytics.read list and summarize the app analytics', function (AppKeyType $type, ?array $scopes): void {
    $app = prsApp();
    prsApp(); // another app's events must not appear
    $headers = prsKey($app, $type, $scopes);

    prsAssertListed(prsAnalytics($app, '', $headers), $app);
    prsAssertSummarized(prsAnalytics($app, '/summary', $headers));
})->with([
    'master key' => [AppKeyType::MasterKey, null],
    'rest api key' => [AppKeyType::RestApiKey, null],
    'rest api key scoped to analytics.read' => [AppKeyType::RestApiKey, ['analytics.read']],
    'read key' => [AppKeyType::Read, null],
]);

test('the owner and members whose role holds analytics.read list and summarize', function (string $who): void {
    $app = prsApp();

    $user = match ($who) {
        'owner' => User::query()->findOrFail($app->owner_id),
        'system viewer role' => tap(User::factory()->create(), fn (User $u) => $app->users()->attach($u->id, ['role' => 'viewer'])),
        'custom role with analytics.read only' => prsMember($app, 'analyst', [Permission::AnalyticsRead]),
    };

    test()->actingAs($user, 'sanctum');

    prsAssertListed(prsAnalytics($app, ''), $app);
    prsAssertSummarized(prsAnalytics($app, '/summary'));
})->with(['owner', 'system viewer role', 'custom role with analytics.read only']);

test('a member whose role lacks analytics.read cannot list or summarize', function (array $permissions): void {
    $app = prsApp();
    test()->actingAs(prsMember($app, 'limited', $permissions), 'sanctum');

    prsAssertDenied(prsAnalytics($app, ''));
    prsAssertDenied(prsAnalytics($app, '/summary'));
})->with([
    'no permissions' => [[]],
    'records.read only' => [[Permission::RecordsRead]],
    'analytics.write only' => [[Permission::AnalyticsWrite]],
]);

test('an app user session cannot list or summarize analytics', function (): void {
    $app = prsApp();
    $session = prsSession($app);

    prsAssertDenied(prsAnalytics($app, '', $session));
    prsAssertDenied(prsAnalytics($app, '/summary', $session));
});

test('an app user session is refused even when the request also carries a dashboard login', function (): void {
    $app = prsApp();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    prsAssertDenied(prsAnalytics($app, '', prsSession($app)));
});

test('public key types cannot read analytics, even scoped to analytics.read', function (AppKeyType $type): void {
    $app = prsApp();

    prsAssertDenied(prsAnalytics($app, '', prsKey($app, $type)));
    prsAssertDenied(prsAnalytics($app, '/summary', prsKey($app, $type, ['analytics.read'])));
})->with('prs public key types');

test('analytics.write records events but reads nothing', function (): void {
    $app = prsApp();
    $writer = prsKey($app, AppKeyType::RestApiKey, ['analytics.write']);

    test()->postJson("/api/apps/{$app->id}/analytics", ['event' => 'prs_event'], $writer)->assertCreated();
    prsAssertDenied(prsAnalytics($app, '', $writer));
    prsAssertDenied(prsAnalytics($app, '/summary', $writer));

    // Public keys hold analytics.write too.
    test()->postJson("/api/apps/{$app->id}/analytics", ['event' => 'prs_event'], prsKey($app, AppKeyType::JavascriptKey))
        ->assertCreated();

    // A member whose role holds analytics.write only still tracks (membership) but reads nothing.
    test()->actingAs(prsMember($app, 'tracker', [Permission::AnalyticsWrite]), 'sanctum');
    test()->postJson("/api/apps/{$app->id}/analytics", ['event' => 'prs_event'])->assertCreated();
    prsAssertDenied(prsAnalytics($app, ''));
});

test('callers of another app are refused', function (): void {
    $app = prsApp();
    $other = prsApp();

    prsAssertDenied(prsAnalytics($app, '', prsKey($other, AppKeyType::MasterKey)), 403);
    prsAssertDenied(prsAnalytics($app, '/summary', prsSession($other)), 401);
    prsAssertDenied(prsAnalytics($app, ''), 401);

    test()->actingAs(User::query()->findOrFail($other->owner_id), 'sanctum');
    prsAssertDenied(prsAnalytics($app, '/summary'), 403);

    // Control: the same user reads their own app.
    prsAssertSummarized(prsAnalytics($other, '/summary'));
});

test('the Dashboard analytics page needs analytics.read too', function (): void {
    $app = prsApp();

    test()->actingAs(prsMember($app, 'limited', [Permission::RecordsRead]))
        ->get("/apps/{$app->id}/analytics")
        ->assertForbidden();

    test()->actingAs(prsMember($app, 'analyst', [Permission::AnalyticsRead]))
        ->get("/apps/{$app->id}/analytics")
        ->assertOk();
});

/*
|--------------------------------------------------------------------------
| Analytics list: the page size is bounded
|--------------------------------------------------------------------------
*/

test('the list page size is clamped to 1..1000 and meta reports the applied values', function (): void {
    $app = prsApp();
    $now = now();
    Analytic::query()->insert(array_fill(0, 1000, [
        'app_id' => $app->id,
        'event' => 'prs_bulk',
        'created_at' => $now->subMinute(),
        'updated_at' => $now->subMinute(),
    ]));
    $headers = prsKey($app, AppKeyType::MasterKey);

    // A negative limit used to drop the LIMIT clause: all 1003 events in one page.
    prsAnalytics($app, '?limit=-1', $headers)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.limit', 1)
        ->assertJsonPath('meta.total', 1003);

    prsAnalytics($app, '?limit=0', $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.limit', 1);

    prsAnalytics($app, '?limit=99999', $headers)->assertOk()
        ->assertJsonCount(1000, 'data')
        ->assertJsonPath('meta.limit', 1000)
        ->assertJsonPath('meta.total', 1003);

    prsAnalytics($app, '?limit=2&skip=-5', $headers)->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.skip', 0);

    // The default page is unchanged.
    prsAnalytics($app, '', $headers)->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.limit', 20);
});

test('a member is rate limited on the analytics list and summary', function (): void {
    prsLimits(perPrincipal: 2);
    $app = prsApp();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    prsAnalytics($app, '')->assertOk();
    prsAnalytics($app, '/summary')->assertOk();
    prsAssertRateLimited(prsAnalytics($app, ''), 2);
});

/*
|--------------------------------------------------------------------------
| Plugin routes run the SDK stack
|--------------------------------------------------------------------------
*/

test('the plugin routes run the address budget, authentication and the principal budget before binding', function (string $name): void {
    prsEnablePayments();

    $route = Route::getRoutes()->getByName($name);
    expect($route)->not->toBeNull();

    $middleware = app('router')->gatherRouteMiddleware($route);

    $guest = array_search(ThrottleUnauthenticatedSdkRequests::class, $middleware, true);
    $auth = array_search(AuthenticateAppUser::class, $middleware, true);
    $sdk = array_search(ThrottleSdkRequests::class, $middleware, true);
    $bindings = array_search(SubstituteBindings::class, $middleware, true);

    expect($guest)->not->toBeFalse()
        ->and($auth)->not->toBeFalse()
        ->and($sdk)->not->toBeFalse()
        ->and($bindings)->not->toBeFalse()
        ->and($guest < $auth && $auth < $sdk && $sdk < $bindings)->toBeTrue(implode(', ', $middleware))
        ->and($middleware)->not->toContain(ResolveAppContext::class);
})->with(['api.payments.create-intent', 'api.payments.config', 'api.rate-limit.config']);

test('the public plugin catalog is static and carries no app data', function (): void {
    $app = prsPaymentsApp();
    prsRateLimitPlugin($app, 7);

    $response = test()->getJson('/api/plugins')->assertOk();

    foreach ($response->json('data') as $plugin) {
        expect(array_keys($plugin))->toBe(['id', 'name', 'version', 'description', 'category']);
    }

    expect($response->getContent())->not->toContain('pk_test_prs')
        ->and($response->getContent())->not->toContain('sk_test_prs')
        ->and($response->getContent())->not->toContain('"enabled"');
});

/*
|--------------------------------------------------------------------------
| Payments: create-intent reaches the provider only when authorized and in budget
|--------------------------------------------------------------------------
*/

test('authorized principals create an intent through the provider', function (string $who): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();

    $headers = match ($who) {
        'javascript key' => prsKey($app, AppKeyType::JavascriptKey),
        'rest api key' => prsKey($app, AppKeyType::RestApiKey),
        'app user session' => prsSession($app),
        'owner' => [],
    };

    if ($who === 'owner') {
        test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');
    }

    prsIntent($app, $headers, ['amount' => 500, 'metadata' => ['app_id' => 'spoofed', 'order' => 'o-1']])
        ->assertOk()
        ->assertJsonPath('data.client_secret', 'pi_prs_1_secret_fake')
        ->assertJsonPath('data.id', 'pi_prs_1');

    expect($provider->calls)->toHaveCount(1)
        ->and($provider->calls[0]['secret'])->toBe('sk_test_prs_secret')
        ->and($provider->calls[0]['params']['amount'])->toBe(500)
        ->and($provider->calls[0]['params']['metadata'])->toBe(['app_id' => (string) $app->id, 'order' => 'o-1']);
})->with(['javascript key', 'rest api key', 'app user session', 'owner']);

test('refused callers never reach the provider', function (string $who, int $status): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();
    $other = prsPaymentsApp();

    $headers = match ($who) {
        'no credentials' => [],
        'unknown key' => ['X-Mozia-App-Key' => 'mz_unknown_'.str_repeat('0', 40)],
        'key of another app' => prsKey($other, AppKeyType::RestApiKey),
        'session of another app' => prsSession($other),
        'read key (no payments.create)' => prsKey($app, AppKeyType::Read),
        'file key' => prsKey($app, AppKeyType::FileKey),
        'webhook key' => prsKey($app, AppKeyType::WebhookKey),
        'rest key scoped without payments.create' => prsKey($app, AppKeyType::RestApiKey, ['records.read', 'payments.read']),
        'non-member dashboard user' => [],
    };

    if ($who === 'non-member dashboard user') {
        test()->actingAs(User::query()->findOrFail($other->owner_id), 'sanctum');
    }

    prsAssertNoCharge(prsIntent($app, $headers), $provider, $status);
})->with([
    ['no credentials', 401],
    ['unknown key', 401],
    ['key of another app', 403],
    ['session of another app', 401],
    ['read key (no payments.create)', 403],
    ['file key', 403],
    ['webhook key', 403],
    ['rest key scoped without payments.create', 403],
    ['non-member dashboard user', 403],
]);

test('a disabled or absent payments plugin and invalid input never reach the provider', function (): void {
    prsEnablePayments();
    $provider = prsFakeProvider();

    $disabled = prsPaymentsApp(enabled: false);
    prsAssertNoCharge(prsIntent($disabled, prsKey($disabled, AppKeyType::JavascriptKey)), $provider, 403);

    $absent = prsApp();
    prsAssertNoCharge(prsIntent($absent, prsKey($absent, AppKeyType::JavascriptKey)), $provider, 403);

    $app = prsPaymentsApp();
    prsAssertNoCharge(prsIntent($app, prsKey($app, AppKeyType::JavascriptKey), ['amount' => 10]), $provider, 422);
});

test('create-intent is limited per principal, and over-budget requests never reach the provider', function (): void {
    prsLimits(perPrincipal: 2);
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();
    $first = prsKey($app, AppKeyType::JavascriptKey);

    prsIntent($app, $first)->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    prsIntent($app, $first)->assertOk();
    prsAssertRateLimited(prsIntent($app, $first), 2);
    prsAssertRateLimited(prsIntent($app, $first), 2);

    expect($provider->calls)->toHaveCount(2);

    // Another principal of the app keeps its own budget.
    prsIntent($app, prsSession($app))->assertOk();
    expect($provider->calls)->toHaveCount(3);
});

test('unauthenticated create-intent requests are limited by address and never reach the provider', function (): void {
    prsLimits(perPrincipal: 5, app: 5, unauthenticated: 2);
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();

    prsIntent($app)->assertUnauthorized();
    prsIntent($app)->assertUnauthorized();
    prsAssertRateLimited(prsIntent($app), 2);
    prsAssertRateLimited(prsIntent($app, ['X-Mozia-App-Key' => 'mz_unknown_'.str_repeat('0', 40)]), 2);

    expect($provider->calls)->toBe([]);

    // A valid key at the same address is served.
    prsIntent($app, prsKey($app, AppKeyType::JavascriptKey))->assertOk();
    expect($provider->calls)->toHaveCount(1);
});

test('without the Stripe SDK an authorized request still answers 501 and charges nothing', function (): void {
    expect(class_exists(\Stripe\Stripe::class))->toBeFalse('this test assumes stripe/stripe-php is absent');
    prsEnablePayments();
    $app = prsPaymentsApp();

    prsIntent($app, prsKey($app, AppKeyType::JavascriptKey))
        ->assertStatus(501)
        ->assertJsonPath('code', 'PAYMENTS_UNAVAILABLE');
});

test('payments config serves the publishable prefix to the app principals and is rate limited', function (): void {
    prsLimits(perPrincipal: 2);
    prsEnablePayments();
    $app = prsPaymentsApp();
    $headers = prsKey($app, AppKeyType::JavascriptKey);
    $url = "/api/apps/{$app->id}/payments/config";

    $response = test()->getJson($url, $headers)->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.stripe_publishable_key', 'pk_test_prs_...');
    expect($response->getContent())->not->toContain('sk_test_prs_secret');

    test()->getJson($url, $headers)->assertOk();
    prsAssertRateLimited(test()->getJson($url, $headers), 2);

    test()->getJson($url)->assertUnauthorized();
    test()->getJson($url, prsKey($app, AppKeyType::FileKey))->assertForbidden();
    test()->getJson($url, prsKey(prsPaymentsApp(), AppKeyType::MasterKey))->assertForbidden();

    $disabled = prsPaymentsApp(enabled: false);
    test()->getJson("/api/apps/{$disabled->id}/payments/config", prsKey($disabled, AppKeyType::JavascriptKey))
        ->assertForbidden()
        ->assertJsonPath('message', 'Payments plugin not enabled.');
});

/*
|--------------------------------------------------------------------------
| Rate-limit plugin: the setting is enforced, and can only tighten
|--------------------------------------------------------------------------
*/

test('the plugin setting lowers the per-principal SDK limit of its own app only', function (): void {
    prsLimits(perPrincipal: 5);
    $app = prsApp();
    prsRateLimitPlugin($app, 2);
    $other = prsApp();
    $headers = prsKey($app, AppKeyType::MasterKey);

    prsAnalytics($app, '/summary', $headers)->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    prsAnalytics($app, '/summary', $headers)->assertOk();
    prsAssertRateLimited(prsAnalytics($app, '/summary', $headers), 2);

    // It is one budget for the principal across the app's SDK routes, the plugin's own included.
    prsAssertRateLimited(test()->getJson("/api/apps/{$app->id}/rate-limit/config", $headers), 2);

    // Another app keeps the server's limit.
    $otherHeaders = prsKey($other, AppKeyType::MasterKey);
    foreach (range(1, 5) as $ignored) {
        prsAnalytics($other, '/summary', $otherHeaders)->assertOk()->assertHeader('X-RateLimit-Limit', '5');
    }
});

test('the plugin limit applies to every principal of the app, each in its own bucket', function (): void {
    prsLimits(perPrincipal: 5);
    $app = prsApp();
    prsRateLimitPlugin($app, 1);
    $config = "/api/apps/{$app->id}/rate-limit/config";

    $session = prsSession($app);
    test()->getJson($config, $session)->assertOk();
    prsAssertRateLimited(test()->getJson($config, $session), 1);

    $public = prsKey($app, AppKeyType::JavascriptKey);
    test()->postJson("/api/apps/{$app->id}/analytics", ['event' => 'prs_event'], $public)->assertCreated();
    prsAssertRateLimited(test()->postJson("/api/apps/{$app->id}/analytics", ['event' => 'prs_event'], $public), 1);

    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');
    prsAnalytics($app, '/summary')->assertOk();
    prsAssertRateLimited(prsAnalytics($app, '/summary'), 1);
});

test('the plugin cannot raise the server limit, even with a value stored before 1.1.2', function (): void {
    prsLimits(perPrincipal: 2);
    $app = prsApp();
    prsRateLimitPlugin($app, 50);
    $headers = prsKey($app, AppKeyType::MasterKey);

    prsAnalytics($app, '/summary', $headers)->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    prsAnalytics($app, '/summary', $headers)->assertOk();
    prsAssertRateLimited(prsAnalytics($app, '/summary', $headers), 2);
});

test('a disabled plugin or an unusable stored value leaves the server limit', function (mixed $value, bool $enabled): void {
    prsLimits(perPrincipal: 3);
    $app = prsApp();
    prsRateLimitPlugin($app, $value, $enabled);

    prsAnalytics($app, '/summary', prsKey($app, AppKeyType::MasterKey))
        ->assertOk()
        ->assertHeader('X-RateLimit-Limit', '3');
})->with([
    'disabled plugin' => [1, false],
    'zero' => [0, true],
    'negative' => [-5, true],
    'fraction' => [1.5, true],
    'text' => ['fast', true],
    'boolean' => [true, true],
    'null' => [null, true],
    'list' => [[1], true],
]);

test('a numeric string stored before 1.1.2 is enforced as the number it reads as', function (): void {
    prsLimits(perPrincipal: 5);
    $app = prsApp();
    prsRateLimitPlugin($app, '1');
    $headers = prsKey($app, AppKeyType::MasterKey);

    prsAnalytics($app, '/summary', $headers)->assertOk()->assertHeader('X-RateLimit-Limit', '1');
    prsAssertRateLimited(prsAnalytics($app, '/summary', $headers), 1);
});

test('a setting the plugin cannot enforce is refused when saved', function (mixed $value): void {
    prsLimits(perPrincipal: 120);
    $app = prsApp();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    test()->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'rate-limit', 'config' => ['requests_per_minute' => $value]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(['config.requests_per_minute']);

    expect(AppPlugin::query()->where('app_id', $app->id)->where('plugin_id', 'rate-limit')->exists())->toBeFalse();
})->with([
    'above the server limit' => [121],
    'far above' => [100000],
    'zero' => [0],
    'negative' => [-1],
    'fraction' => [2.5],
    'text' => ['fast'],
    'boolean' => [true],
]);

test('the refusal names the server limit, and an update is refused the same way', function (): void {
    prsLimits(perPrincipal: 100);
    $app = prsApp();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    test()->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'rate-limit', 'config' => ['requests_per_minute' => 30]])
        ->assertCreated()
        ->assertJsonPath('data.config.requests_per_minute', 30);

    $refused = test()->putJson("/api/apps/{$app->id}/plugins/rate-limit", ['config' => ['requests_per_minute' => 500]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['config.requests_per_minute']);
    expect($refused->json('errors')['config.requests_per_minute'][0])->toContain('100');

    expect(AppPlugin::query()->where('app_id', $app->id)->where('plugin_id', 'rate-limit')->firstOrFail()->config['requests_per_minute'])
        ->toBe(30);

    test()->putJson("/api/apps/{$app->id}/plugins/rate-limit", ['config' => ['requests_per_minute' => 100]])->assertOk();
    test()->putJson("/api/apps/{$app->id}/plugins/rate-limit", ['config' => ['requests_per_minute' => null]])->assertOk();
    test()->putJson("/api/apps/{$app->id}/plugins/rate-limit", ['enabled' => false])->assertOk();
});

test('a raised server limit raises what the plugin accepts', function (): void {
    prsLimits(perPrincipal: 300);
    $app = prsApp();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    test()->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'rate-limit', 'config' => ['requests_per_minute' => 250]])
        ->assertCreated();
});

test('other plugins keep accepting their config as before', function (): void {
    $app = prsApp();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    test()->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'search', 'config' => ['requests_per_minute' => 100000]])
        ->assertCreated();
});

test('rate-limit config reports the limit actually enforced', function (mixed $stored, ?bool $enabled, bool $reportsEnabled, int $limit): void {
    prsLimits(perPrincipal: 100);
    $app = prsApp();

    if ($enabled !== null) {
        prsRateLimitPlugin($app, $stored, $enabled);
    }

    test()->getJson("/api/apps/{$app->id}/rate-limit/config", prsKey($app, AppKeyType::RestApiKey))
        ->assertOk()
        ->assertExactJson(['success' => true, 'data' => ['enabled' => $reportsEnabled, 'requests_per_minute' => $limit]]);
})->with([
    'not installed' => [null, null, false, 100],
    'installed, 30' => [30, true, true, 30],
    'installed, above the server limit' => [500, true, true, 100],
    'installed, unusable value' => ['fast', true, true, 100],
    'installed but disabled' => [30, false, false, 100],
]);

test('rate-limit config keeps its authorization', function (): void {
    $app = prsApp();
    $url = "/api/apps/{$app->id}/rate-limit/config";

    test()->getJson($url, prsKey($app, AppKeyType::MasterKey))->assertOk();
    test()->getJson($url, prsSession($app))->assertOk();
    test()->getJson($url, prsKey($app, AppKeyType::JavascriptKey))->assertForbidden();
    test()->getJson($url, prsKey($app, AppKeyType::RestApiKey, ['records.read']))->assertForbidden();
    test()->getJson($url, prsKey(prsApp(), AppKeyType::MasterKey))->assertForbidden();
    test()->getJson($url, prsSession(prsApp()))->assertUnauthorized();
    test()->getJson($url)->assertUnauthorized();
});
