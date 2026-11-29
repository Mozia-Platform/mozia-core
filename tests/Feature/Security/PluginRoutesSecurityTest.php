<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\ResolveAppContext;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use App\Models\ApiRequestLog;
use App\Models\AppPlugin;
use App\Models\User;
use App\Support\Plugins\PluginManager;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Analytics\app\Http\Requests\StoreAnalyticRequest;
use Modules\Analytics\app\Models\Analytic;
use Modules\Analytics\app\Services\AnalyticsService;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Plugins\Payments\PaymentIntentRules;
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

/**
 * JSON_PRESERVE_ZERO_FRACTION keeps a PHP float a JSON float on the wire: without it
 * json_encode(500.0) is `500`, a JSON integer, and a float case would test nothing.
 */
function prsIntent(App $app, array $headers = [], array $body = ['amount' => 500]): TestResponse
{
    return test()->postJson("/api/apps/{$app->id}/payments/create-intent", $body, $headers, JSON_PRESERVE_ZERO_FRACTION);
}

/** A create-intent request whose JSON body is sent exactly as written. */
function prsRawIntent(App $app, array $headers, string $json): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', "/api/apps/{$app->id}/payments/create-intent", [], [], [], $server, $json);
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

    // A member whose role holds analytics.write only tracks (RC2 5.7: the permission, not
    // membership) but reads nothing.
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

/*
|--------------------------------------------------------------------------
| RC2 refinement 5.7: analytics ingestion (POST /analytics)
|--------------------------------------------------------------------------
|
| A client ingestion endpoint: keys holding analytics.write (public client keys included)
| and members whose role holds analytics.write. App users stay refused. Authorization
| runs before validation; the app comes from the route; names under `platform.` are
| Core's own; event names and payloads have limits.
*/

function prsTrack(App $app, array $body, array $headers = []): TestResponse
{
    return test()->postJson("/api/apps/{$app->id}/analytics", $body, $headers);
}

function prsTracked(App $app, string $event = 'ing_event'): int
{
    return Analytic::query()->where('app_id', $app->id)->where('event', $event)->count();
}

test('keys holding analytics.write ingest into their own app only', function (AppKeyType $type, ?array $scopes): void {
    $app = prsApp();
    $other = prsApp();

    prsTrack($app, ['event' => 'ing_event', 'payload' => ['page' => '/home'], 'app_id' => $other->id], prsKey($app, $type, $scopes))
        ->assertCreated()
        ->assertJsonPath('data.event', 'ing_event')
        ->assertJsonPath('data.app_id', $app->id);

    // The body's app_id is ignored: the event belongs to the route's app.
    expect(prsTracked($app))->toBe(1)
        ->and(prsTracked($other))->toBe(0);
})->with([
    'javascript key' => [AppKeyType::JavascriptKey, null],
    'client key' => [AppKeyType::ClientKey, null],
    'dotnet key' => [AppKeyType::DotnetKey, null],
    'rest api key' => [AppKeyType::RestApiKey, null],
    'rest api key scoped to analytics.write' => [AppKeyType::RestApiKey, ['analytics.write']],
    'write key' => [AppKeyType::Write, null],
    'admin key' => [AppKeyType::Admin, null],
    'master key' => [AppKeyType::MasterKey, null],
]);

test('keys without analytics.write, app users and outsiders cannot ingest', function (string $who, int $status): void {
    $app = prsApp();
    $other = prsApp();

    $headers = match ($who) {
        'read key' => prsKey($app, AppKeyType::Read),
        'file key' => prsKey($app, AppKeyType::FileKey),
        'webhook key' => prsKey($app, AppKeyType::WebhookKey),
        'rest key scoped to records.read' => prsKey($app, AppKeyType::RestApiKey, ['records.read']),
        'app user session' => prsSession($app),
        'app user session with a dashboard login' => prsSession($app),
        'key of another app' => prsKey($other, AppKeyType::MasterKey),
        'session of another app' => prsSession($other),
        'non-member dashboard user', 'no credentials' => [],
    };

    if ($who === 'app user session with a dashboard login') {
        test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');
    }

    if ($who === 'non-member dashboard user') {
        test()->actingAs(User::query()->findOrFail($other->owner_id), 'sanctum');
    }

    prsTrack($app, ['event' => 'ing_event'], $headers)->assertStatus($status)->assertJsonPath('success', false);

    expect(prsTracked($app))->toBe(0);
})->with([
    ['read key', 403],
    ['file key', 403],
    ['webhook key', 403],
    ['rest key scoped to records.read', 403],
    ['app user session', 403],
    ['app user session with a dashboard login', 403],
    ['key of another app', 403],
    ['session of another app', 401],
    ['non-member dashboard user', 403],
    ['no credentials', 401],
]);

test('members need analytics.write to ingest, not membership', function (string $who, bool $allowed): void {
    $app = prsApp();

    $member = match ($who) {
        'owner' => User::query()->findOrFail($app->owner_id),
        'custom role with analytics.write' => prsMember($app, 'tracker', [Permission::AnalyticsWrite]),
        'custom role with analytics.read' => prsMember($app, 'analyst', [Permission::AnalyticsRead]),
        'custom role with records.read' => prsMember($app, 'reader', [Permission::RecordsRead]),
        default => tap(User::factory()->create(), fn (User $u) => $app->users()->attach($u->id, ['role' => $who])),
    };

    test()->actingAs($member, 'sanctum');
    $response = prsTrack($app, ['event' => 'ing_event']);

    if ($allowed) {
        $response->assertCreated();
        expect(prsTracked($app))->toBe(1);
    } else {
        $response->assertForbidden()->assertJsonPath('success', false);
        expect(prsTracked($app))->toBe(0);
    }
})->with([
    ['owner', true],
    ['admin', true],
    ['custom role with analytics.write', true],
    ['editor', false],
    ['viewer', false],
    ['custom role with analytics.read', false],
    ['custom role with records.read', false],
]);

test('a refused caller gets 403 for an invalid body too, never a 422', function (): void {
    $app = prsApp();
    test()->actingAs(tap(User::factory()->create(), fn (User $u) => $app->users()->attach($u->id, ['role' => 'viewer'])), 'sanctum');

    prsTrack($app, [])->assertForbidden();
    prsTrack($app, ['event' => str_repeat('x', 300)])->assertForbidden();
    prsTrack($app, ['event' => 'ing_event'], prsKey($app, AppKeyType::Read))->assertForbidden();
});

test('invalid events are refused with 422 and nothing is stored', function (array $body, string $field): void {
    $app = prsApp();

    prsTrack($app, $body, prsKey($app, AppKeyType::JavascriptKey))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    expect(Analytic::query()->where('app_id', $app->id)->count())->toBe(3);
})->with([
    'no event' => [['payload' => ['a' => 1]], 'event'],
    'event not a string' => [['event' => ['x']], 'event'],
    'event too long' => [['event' => str_repeat('e', StoreAnalyticRequest::MAX_EVENT_LENGTH + 1)], 'event'],
    'event with a control character' => [['event' => "ing\u{0007}event"], 'event'],
    'event with a newline inside' => [['event' => "ing\nevent"], 'event'],
    'reserved platform. prefix' => [['event' => 'platform.RecordCreated', 'payload' => ['app_user_id' => 1]], 'event'],
    'reserved prefix, other case' => [['event' => 'Platform.RecordCreated'], 'event'],
    'payload not an object' => [['event' => 'ing_event', 'payload' => 'text'], 'payload'],
    'payload too many fields' => [['event' => 'ing_event', 'payload' => array_fill_keys(array_map(fn (int $i): string => "f{$i}", range(1, StoreAnalyticRequest::MAX_PAYLOAD_FIELDS + 1)), 1)], 'payload'],
    'payload too deep' => [['event' => 'ing_event', 'payload' => ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => 1]]]]]]], 'payload'],
    'payload too large' => [['event' => 'ing_event', 'payload' => ['blob' => str_repeat('x', StoreAnalyticRequest::MAX_PAYLOAD_BYTES)]], 'payload'],
]);

test('events at the limits are accepted and stored as sent', function (): void {
    $app = prsApp();
    $payload = [
        'a' => ['b' => ['c' => ['d' => ['e' => 'deepest allowed']]]],
        'user_id' => 'client-asserted-42',
        'blob' => str_repeat('x', StoreAnalyticRequest::MAX_PAYLOAD_BYTES - 200),
    ];

    prsTrack($app, ['event' => 'Checkout: step 2 / ünïcode', 'payload' => $payload], prsKey($app, AppKeyType::JavascriptKey))
        ->assertCreated();
    prsTrack($app, ['event' => str_repeat('e', StoreAnalyticRequest::MAX_EVENT_LENGTH)], prsKey($app, AppKeyType::JavascriptKey))
        ->assertCreated();
    // `platform` without the dot is an ordinary name.
    prsTrack($app, ['event' => 'platform_tour_started'], prsKey($app, AppKeyType::JavascriptKey))
        ->assertCreated();

    $stored = Analytic::query()->where('app_id', $app->id)->where('event', 'Checkout: step 2 / ünïcode')->firstOrFail();

    // Stored as data, no identity derived from it.
    expect($stored->payload['user_id'])->toBe('client-asserted-42')
        ->and(array_keys($stored->getAttributes()))->not->toContain('user_id')
        ->and(StoreAnalyticRequest::depth($payload))->toBe(StoreAnalyticRequest::MAX_PAYLOAD_DEPTH);
});

test('the server still records its own platform. events', function (): void {
    $app = prsApp();

    app(AnalyticsService::class)->track($app, [
        'event' => 'platform.RecordCreated',
        'payload' => ['app_user_id' => 7],
    ]);

    expect(prsTracked($app, 'platform.RecordCreated'))->toBe(1);
});

test('ingestion is rate limited per principal', function (): void {
    prsLimits(perPrincipal: 2);
    $app = prsApp();
    $key = prsKey($app, AppKeyType::JavascriptKey);

    prsTrack($app, ['event' => 'ing_event'], $key)->assertCreated();
    prsTrack($app, ['event' => 'ing_event'], $key)->assertCreated();
    prsAssertRateLimited(prsTrack($app, ['event' => 'ing_event'], $key), 2);

    expect(prsTracked($app))->toBe(2);
});

/*
|--------------------------------------------------------------------------
| RC2 refinement 5.7: DevTools contract
|--------------------------------------------------------------------------
|
| Logged request and response bodies are other callers' traffic: only a reader who can
| read all of the app's data anyway gets them -- one who may create a master key
| (AppPolicy::manageMasterKeys: the owner, the system Admin role, super admins). A
| custom role with keys.manage cannot create a master key, so it does not. Record
| diagnostics need records.read, the event log page analytics.read. The log list is
| clamped to 1..200. Credentials never leave.
*/

function prsDevtoolsReader(App $app, array $permissions): User
{
    return prsMember($app, 'diag-'.substr(md5(serialize($permissions)), 0, 8), $permissions);
}

/** A member of the app's system Admin role, optionally with keys.manage taken from the role. */
function prsSystemAdmin(App $app, bool $keysManage = true): User
{
    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'admin']);

    if (! $keysManage) {
        $role = AppRole::query()->where('app_id', $app->id)->where('slug', 'admin')->firstOrFail();
        $role->update(['permissions' => [...$role->permissions, Permission::KeysManage->value => false]]);
    }

    return $member;
}

function prsLoggedRequest(App $app): ApiRequestLog
{
    return ApiRequestLog::query()->create([
        'app_id' => $app->id,
        'method' => 'POST',
        'endpoint' => "api/apps/{$app->id}/collections/1/records",
        'status_code' => 201,
        'duration_ms' => 3.5,
        'request_headers' => ['accept' => 'application/json'],
        'request_body' => ['data' => ['diary' => 'REQ-BODY-CANARY']],
        'response_body' => ['data' => ['diary' => 'RESP-BODY-CANARY']],
        'ip_address' => '203.0.113.9',
        'created_at' => now(),
    ]);
}

test('logged bodies are shown only to readers who can read all of the app data', function (string $who, bool $bodies): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    prsLoggedRequest($app);

    $reader = match ($who) {
        'owner' => User::query()->findOrFail($app->owner_id),
        'admin role' => prsSystemAdmin($app),
        'super admin, not a member' => User::factory()->superAdmin()->create(),
        'custom role with devtools.read and keys.manage' => prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::KeysManage]),
        'custom role with every permission' => prsDevtoolsReader($app, Permission::cases()),
        'admin role without keys.manage' => prsSystemAdmin($app, keysManage: false),
        'devtools.read only' => prsDevtoolsReader($app, [Permission::DevtoolsRead]),
        'devtools.read and records.read' => prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::RecordsRead]),
    };

    $response = test()->actingAs($reader, 'sanctum')->getJson("/api/apps/{$app->id}/devtools/api-logs");

    $response->assertOk()
        ->assertJsonPath('data.0.method', 'POST')
        ->assertJsonPath('data.0.ip_address', '203.0.113.9')
        ->assertJsonPath('data.0.bodies_withheld', ! $bodies);

    if ($bodies) {
        expect($response->getContent())->toContain('REQ-BODY-CANARY')->toContain('RESP-BODY-CANARY');
    } else {
        $response->assertJsonPath('data.0.request_body', null)->assertJsonPath('data.0.response_body', null);
        expect($response->getContent())->not->toContain('REQ-BODY-CANARY')->not->toContain('RESP-BODY-CANARY');
    }
})->with([
    ['owner', true],
    ['admin role', true],
    ['super admin, not a member', true],
    ['custom role with devtools.read and keys.manage', false],
    ['custom role with every permission', false],
    ['admin role without keys.manage', false],
    ['devtools.read only', false],
    ['devtools.read and records.read', false],
]);

test('replay withholds the stored body from a reader who cannot read all of the app data', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    $log = prsLoggedRequest($app);
    $replayer = prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::DevtoolsReplay]);

    $response = test()->actingAs($replayer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => $log->id]);

    $response->assertOk()
        ->assertJsonPath('data.method', 'POST')
        ->assertJsonPath('data.request_body', null)
        ->assertJsonPath('data.bodies_withheld', true);
    expect($response->getContent())->not->toContain('REQ-BODY-CANARY');

    // keys.manage in a custom role does not make a master-key holder (MZ-2026-009).
    $keyAdmin = prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::DevtoolsReplay, Permission::KeysManage]);
    $response = test()->actingAs($keyAdmin, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => $log->id]);

    $response->assertOk()
        ->assertJsonPath('data.request_body', null)
        ->assertJsonPath('data.bodies_withheld', true);
    expect($response->getContent())->not->toContain('REQ-BODY-CANARY');

    foreach ([User::query()->findOrFail($app->owner_id), prsSystemAdmin($app)] as $entitled) {
        test()->actingAs($entitled, 'sanctum')
            ->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => $log->id])
            ->assertOk()
            ->assertJsonPath('data.request_body.data.diary', 'REQ-BODY-CANARY')
            ->assertJsonPath('data.bodies_withheld', false);
    }
});

test('the API debugger page applies the same body rule', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    prsLoggedRequest($app);

    test()->actingAs(prsDevtoolsReader($app, [Permission::DevtoolsRead]))
        ->get("/apps/{$app->id}/devtools/api-debugger")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/devtools/api-debugger')
            ->where('logs.0.request_body', null)
            ->where('logs.0.response_body', null)
            ->where('logs.0.bodies_withheld', true));

    test()->actingAs(prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::KeysManage]))
        ->get("/apps/{$app->id}/devtools/api-debugger")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('logs.0.request_body', null)
            ->where('logs.0.response_body', null)
            ->where('logs.0.bodies_withheld', true));

    foreach ([User::query()->findOrFail($app->owner_id), prsSystemAdmin($app)] as $entitled) {
        test()->actingAs($entitled)
            ->get("/apps/{$app->id}/devtools/api-debugger")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('logs.0.request_body.data.diary', 'REQ-BODY-CANARY')
                ->where('logs.0.bodies_withheld', false));
    }
});

test('a custom role with only keys.manage reaches no DevTools log', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    $log = prsLoggedRequest($app);
    $keyAdmin = prsMember($app, 'key-admin', [Permission::KeysManage]);

    $responses = [
        test()->actingAs($keyAdmin, 'sanctum')->getJson("/api/apps/{$app->id}/devtools/api-logs"),
        test()->actingAs($keyAdmin, 'sanctum')->postJson("/api/apps/{$app->id}/devtools/replay", ['log_id' => $log->id]),
        test()->actingAs($keyAdmin)->get("/apps/{$app->id}/devtools/api-debugger"),
    ];

    foreach ($responses as $response) {
        $response->assertForbidden();
        expect($response->getContent())->not->toContain('REQ-BODY-CANARY')->not->toContain('RESP-BODY-CANARY');
    }
});

test('the request log list is clamped to 1..200', function (mixed $limit, int $returned): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    $now = now()->toDateTimeString();
    ApiRequestLog::query()->insert(array_map(fn (int $i): array => [
        'app_id' => $app->id,
        'method' => 'GET',
        'endpoint' => "api/clamp/{$i}",
        'status_code' => 200,
        'created_at' => $now,
    ], range(1, 205)));

    $query = $limit === null ? '' : "?limit={$limit}";

    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs{$query}")
        ->assertOk()
        ->assertJsonCount($returned, 'data');
})->with([
    'default' => [null, 100],
    'negative' => [-1, 1],
    'zero' => [0, 1],
    'small' => [3, 3],
    'huge' => [99999, 200],
]);

test('record diagnostics need records.read as well as devtools.read', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'DIAG-RECORD-CANARY'],
    ]);

    $calls = [
        fn () => test()->getJson("/api/apps/{$app->id}/devtools/record-versions?record_id={$record->id}"),
        fn () => test()->getJson("/api/apps/{$app->id}/devtools/records-by-collection?collection_id={$collection->id}"),
        fn () => test()->postJson("/api/apps/{$app->id}/devtools/query/explain", ['collection_id' => $collection->id]),
    ];

    test()->actingAs(prsDevtoolsReader($app, [Permission::DevtoolsRead]), 'sanctum');
    foreach ($calls as $call) {
        $response = $call();
        $response->assertForbidden();
        expect($response->getContent())->not->toContain('DIAG-RECORD-CANARY');
    }

    test()->actingAs(prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::RecordsRead]), 'sanctum');
    foreach ($calls as $call) {
        $call()->assertOk();
    }
});

test('the DevTools event log page needs analytics.read as well as devtools.read', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();

    test()->actingAs(prsDevtoolsReader($app, [Permission::DevtoolsRead]))
        ->get("/apps/{$app->id}/devtools/event-logs")
        ->assertForbidden();

    test()->actingAs(prsDevtoolsReader($app, [Permission::DevtoolsRead, Permission::AnalyticsRead]))
        ->get("/apps/{$app->id}/devtools/event-logs")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('apps/devtools/event-logs')->has('events'));
});

test('credentials sent by a client never come back through the request log', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $app = prsApp();
    $key = prsKey($app, AppKeyType::JavascriptKey);
    $session = prsSession($app);

    prsTrack($app, ['event' => 'ing_event', 'payload' => ['password' => 'PW-CANARY', 'api_key' => 'KEY-CANARY']], $key)
        ->assertCreated();
    prsTrack($app, ['event' => 'ing_event'], $session)->assertForbidden();

    $response = test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/api-logs");

    $response->assertOk();
    expect(ApiRequestLog::query()->where('app_id', $app->id)->count())->toBeGreaterThanOrEqual(2)
        ->and($response->getContent())
        ->not->toContain($key['X-Mozia-App-Key'])
        ->not->toContain($session['X-Mozia-Session-Token'])
        ->not->toContain('PW-CANARY')
        ->not->toContain('KEY-CANARY');
});

/*
|--------------------------------------------------------------------------
| RC2 refinement 5.7: payment amounts
|--------------------------------------------------------------------------
|
| The developer sets the price; Core refuses with 422, before the provider, what the
| provider could never accept. The provider here is always the fake.
*/

test('invalid amounts, currencies and metadata are refused before the provider', function (array $body, string $field): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();

    $response = prsIntent($app, prsKey($app, AppKeyType::JavascriptKey), $body);

    prsAssertNoCharge($response, $provider, 422);
    $response->assertJsonValidationErrors([$field]);
})->with([
    'no amount' => [['currency' => 'usd'], 'amount'],
    'zero' => [['amount' => 0], 'amount'],
    'negative' => [['amount' => -500], 'amount'],
    'below the floor' => [['amount' => PaymentIntentRules::MIN_AMOUNT - 1], 'amount'],
    'above eight digits' => [['amount' => PaymentIntentRules::MAX_AMOUNT + 1], 'amount'],
    'beyond PHP integers' => [['amount' => 1e20], 'amount'],
    'fraction' => [['amount' => 500.5], 'amount'],
    'integral float' => [['amount' => 500.0], 'amount'],
    'decimal string' => [['amount' => '5.00'], 'amount'],
    'signed string' => [['amount' => '-500'], 'amount'],
    'exponent string' => [['amount' => '5e2'], 'amount'],
    'text' => [['amount' => '500abc'], 'amount'],
    'boolean' => [['amount' => true], 'amount'],
    'array' => [['amount' => [500]], 'amount'],
    'three-decimal currency not ending in 0' => [['amount' => 1005, 'currency' => 'kwd'], 'amount'],
    'unknown currency' => [['amount' => 500, 'currency' => 'xyz'], 'currency'],
    'precious metal code' => [['amount' => 500, 'currency' => 'xau'], 'currency'],
    'two letters' => [['amount' => 500, 'currency' => 'us'], 'currency'],
    'four letters' => [['amount' => 500, 'currency' => 'usdd'], 'currency'],
    'currency not a string' => [['amount' => 500, 'currency' => 840], 'currency'],
    'metadata not an object' => [['amount' => 500, 'metadata' => 'order-1'], 'metadata'],
    'metadata with 50 keys besides app_id' => [['amount' => 500, 'metadata' => array_fill_keys(array_map(fn (int $i): string => "k{$i}", range(1, 50)), 'v')], 'metadata'],
    'metadata key over 40 characters' => [['amount' => 500, 'metadata' => [str_repeat('k', 41) => 'v']], 'metadata'],
    'metadata key with brackets' => [['amount' => 500, 'metadata' => ['a[b]' => 'v']], 'metadata'],
    'metadata nested value' => [['amount' => 500, 'metadata' => ['order' => ['id' => 1]]], 'metadata'],
    'metadata boolean value' => [['amount' => 500, 'metadata' => ['paid' => true]], 'metadata'],
    'metadata value over 500 characters' => [['amount' => 500, 'metadata' => ['note' => str_repeat('n', 501)]], 'metadata'],
]);

test('an amount that is not a JSON integer on the wire is refused before the provider', function (string $json): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();

    $response = prsRawIntent($app, prsKey($app, AppKeyType::JavascriptKey), $json);

    prsAssertNoCharge($response, $provider, 422);
    $response->assertJsonValidationErrors(['amount']);
})->with([
    'integral float' => ['{"amount":1000.0}'],
    'two zero decimals' => ['{"amount":500.00}'],
    'exponent' => ['{"amount":5e2}'],
    'uppercase exponent' => ['{"amount":1E3}'],
    'integer beyond PHP integers' => ['{"amount":99999999999999999999}'],
    'null' => ['{"amount":null}'],
    'object' => ['{"amount":{"value":1000}}'],
]);

test('a JSON integer amount on the wire reaches the provider as an integer', function (): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();

    prsRawIntent($app, prsKey($app, AppKeyType::JavascriptKey), '{"amount":1000}')->assertOk();

    expect($provider->calls)->toHaveCount(1)
        ->and($provider->calls[0]['params']['amount'])->toBe(1000);
});

test('valid amounts reach the provider normalized', function (array $body, int $amount, string $currency): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();

    prsIntent($app, prsKey($app, AppKeyType::JavascriptKey), $body)->assertOk();

    expect($provider->calls)->toHaveCount(1)
        ->and($provider->calls[0]['params']['amount'])->toBe($amount)
        ->and($provider->calls[0]['params']['currency'])->toBe($currency);
})->with([
    'the floor' => [['amount' => PaymentIntentRules::MIN_AMOUNT], PaymentIntentRules::MIN_AMOUNT, 'usd'],
    'eight digits' => [['amount' => PaymentIntentRules::MAX_AMOUNT], PaymentIntentRules::MAX_AMOUNT, 'usd'],
    'digit string' => [['amount' => '500'], 500, 'usd'],
    'zero-decimal currency, uppercase' => [['amount' => 500, 'currency' => 'JPY'], 500, 'jpy'],
    'three-decimal currency ending in 0' => [['amount' => 1000, 'currency' => 'kwd'], 1000, 'kwd'],
    'euro' => [['amount' => 1999, 'currency' => 'eur'], 1999, 'eur'],
]);

test('metadata at the provider limits is passed with app_id set by Core', function (): void {
    prsEnablePayments();
    $provider = prsFakeProvider();
    $app = prsPaymentsApp();
    $metadata = array_fill_keys(array_map(fn (int $i): string => "k{$i}", range(1, 49)), str_repeat('v', 500));
    $metadata[str_repeat('k', 40)] = 7;
    unset($metadata['k49']);

    prsIntent($app, prsKey($app, AppKeyType::JavascriptKey), ['amount' => 500, 'metadata' => $metadata])->assertOk();

    expect($provider->calls[0]['params']['metadata'])->toHaveCount(PaymentIntentRules::MAX_METADATA_KEYS)
        ->and($provider->calls[0]['params']['metadata']['app_id'])->toBe((string) $app->id);
});
