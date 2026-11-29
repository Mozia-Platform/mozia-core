<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\ResolveAppContext;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use App\Models\AppPlugin;
use App\Models\User;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

uses()->group('rate-limit');

/**
 * MZ-2026-008 — the analytics export plugin authorizes the caller.
 *
 * Up to 1.1.1, GET /api/apps/{app}/analytics/export ran `mozia.context` alone and its
 * controller checked only that the plugin was enabled for the app. Any principal the
 * context admitted -- an app user's session token, i.e. any signed-up end user of the
 * app, or any member of the dashboard whatever their role -- received up to 5000 of the
 * app's analytics events, with no rate limit. Enabling the plugin now makes the route
 * exist and nothing more: keys need `analytics.read`, dashboard members need the
 * `analytics.read` role permission, app users are refused, and the route runs the SDK
 * rate limits of the module analytics routes.
 */
dataset('axa public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

/** An app with three analytics events and, unless told otherwise, the plugin enabled. */
function axaFixture(bool $pluginEnabled = true): App
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    Analytic::factory()->count(3)->create([
        'app_id' => $app->id,
        'event' => 'axa_event',
        'payload' => ['marker' => 'AXA-PAYLOAD'],
    ]);

    if ($pluginEnabled) {
        AppPlugin::query()->create(['app_id' => $app->id, 'plugin_id' => 'analytics', 'enabled' => true, 'config' => []]);
    }

    return $app;
}

function axaKey(App $app, AppKeyType $type, ?array $scopes = null): array
{
    $factory = AppKey::factory()->ofType($type);

    if ($scopes !== null) {
        $factory = $factory->withScopes($scopes);
    }

    return ['X-Mozia-App-Key' => $factory->create(['app_id' => $app->id])->rawKey];
}

function axaSession(App $app): array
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
function axaMember(App $app, string $slug, array $permissions): User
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

function axaExport(App $app, array $headers = [], string $query = ''): TestResponse
{
    return test()->getJson("/api/apps/{$app->id}/analytics/export".($query !== '' ? "?{$query}" : ''), $headers);
}

/** The export succeeded and returned this app's events, and only them. */
function axaAssertExported(TestResponse $response, App $app, int $count = 3): void
{
    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount($count, 'data');

    foreach ($response->json('data') as $event) {
        expect((int) $event['app_id'])->toBe($app->id)
            ->and($event['event'])->toBe('axa_event');
    }
}

/** Refused, with nothing of the app's events in the body. */
function axaAssertDenied(TestResponse $response, int $status = 403): void
{
    $response->assertStatus($status)->assertJsonPath('success', false);

    expect($response->getContent())->not->toContain('AXA-PAYLOAD')
        ->and($response->getContent())->not->toContain('axa_event');
}

function axaLimits(int $perPrincipal, int $app = 6000, int $unauthenticated = 60): void
{
    config([
        'mozia.rate_limit.sdk_requests_per_minute' => $perPrincipal,
        'mozia.rate_limit.app_requests_per_minute' => $app,
        'mozia.rate_limit.unauthenticated_requests_per_minute' => $unauthenticated,
    ]);
}

function axaAssertRateLimited(TestResponse $response, int $limit): void
{
    $response->assertStatus(429)
        ->assertJson(['success' => false, 'message' => 'Rate limit exceeded', 'code' => 'RATE_LIMIT'])
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', (string) $limit)
        ->assertHeader('X-RateLimit-Remaining', '0');
}

/*
|--------------------------------------------------------------------------
| Authorized callers keep the export contract
|--------------------------------------------------------------------------
*/

test('keys holding analytics.read export the app analytics', function (AppKeyType $type, ?array $scopes): void {
    $app = axaFixture();
    Analytic::factory()->create(['app_id' => axaFixture()->id, 'event' => 'axa_event']);

    axaAssertExported(axaExport($app, axaKey($app, $type, $scopes)), $app);
})->with([
    'master key' => [AppKeyType::MasterKey, null],
    'rest api key' => [AppKeyType::RestApiKey, null],
    'rest api key scoped to analytics.read' => [AppKeyType::RestApiKey, ['analytics.read']],
]);

test('the owner and members whose role holds analytics.read export the app analytics', function (string $who): void {
    $app = axaFixture();

    $user = match ($who) {
        'owner' => User::query()->findOrFail($app->owner_id),
        'system viewer role' => tap(User::factory()->create(), fn (User $u) => $app->users()->attach($u->id, ['role' => 'viewer'])),
        'custom role with analytics.read only' => axaMember($app, 'analyst', [Permission::AnalyticsRead]),
    };

    test()->actingAs($user, 'sanctum');

    axaAssertExported(axaExport($app), $app);
})->with(['owner', 'system viewer role', 'custom role with analytics.read only']);

test('the limit parameter and its 5000 cap are unchanged', function (): void {
    $app = axaFixture();
    $headers = axaKey($app, AppKeyType::MasterKey);

    axaAssertExported(axaExport($app, $headers, 'limit=2'), $app, 2);
    axaAssertExported(axaExport($app, $headers, 'limit=99999'), $app, 3);
});

/*
|--------------------------------------------------------------------------
| Everyone else is refused
|--------------------------------------------------------------------------
*/

test('an app user session cannot export analytics, though the plugin is enabled', function (): void {
    $app = axaFixture();

    axaAssertDenied(axaExport($app, axaSession($app)));
});

test('a dashboard member whose role lacks analytics.read cannot export', function (array $permissions): void {
    $app = axaFixture();
    test()->actingAs(axaMember($app, 'limited', $permissions), 'sanctum');

    axaAssertDenied(axaExport($app));
})->with([
    'no permissions' => [[]],
    'records.read only' => [[Permission::RecordsRead]],
    'analytics.write only' => [[Permission::AnalyticsWrite]],
]);

test('public key types cannot export, even with analytics.read in their scopes', function (AppKeyType $type): void {
    $app = axaFixture();

    axaAssertDenied(axaExport($app, axaKey($app, $type)));
    axaAssertDenied(axaExport($app, axaKey($app, $type, ['analytics.read'])));
})->with('axa public key types');

test('a rest api key scoped without analytics.read cannot export', function (): void {
    $app = axaFixture();

    axaAssertDenied(axaExport($app, axaKey($app, AppKeyType::RestApiKey, ['records.read', 'analytics.write'])));
});

test('a key of another app is refused with the status the records routes use', function (): void {
    $app = axaFixture();
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'axa_notes']);
    $foreign = axaKey(axaFixture(), AppKeyType::MasterKey);

    $records = test()->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1", $foreign);
    $export = axaExport($app, $foreign);

    axaAssertDenied($export, 403);
    expect($export->getStatusCode())->toBe($records->getStatusCode());
});

test('a session of another app is refused', function (): void {
    $app = axaFixture();

    axaAssertDenied(axaExport($app, axaSession(axaFixture())), 401);
});

test('a dashboard member of another app is refused with the status the records routes use', function (): void {
    $app = axaFixture();
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'axa_notes']);
    $other = axaFixture();
    test()->actingAs(User::query()->findOrFail($other->owner_id), 'sanctum');

    $records = test()->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1");
    $export = axaExport($app);

    axaAssertDenied($export, 403);
    expect($export->getStatusCode())->toBe($records->getStatusCode());

    // Control: the same user exports their own app.
    axaAssertExported(axaExport($other), $other);
});

test('an unauthenticated request is refused', function (): void {
    axaAssertDenied(axaExport(axaFixture()), 401);
});

/*
|--------------------------------------------------------------------------
| Authorization before plugin state
|--------------------------------------------------------------------------
*/

test('an authorized caller still gets the plugin-disabled response', function (bool $rowExists): void {
    $app = axaFixture(pluginEnabled: false);

    if ($rowExists) {
        AppPlugin::query()->create(['app_id' => $app->id, 'plugin_id' => 'analytics', 'enabled' => false, 'config' => []]);
    }

    axaExport($app, axaKey($app, AppKeyType::MasterKey))
        ->assertForbidden()
        ->assertExactJson([
            'success' => false,
            'message' => 'Analytics plugin not enabled.',
            'code' => 'FORBIDDEN',
        ]);
})->with(['never installed' => false, 'installed but disabled' => true]);

test('a refused caller gets the same answer whether or not the plugin is enabled', function (string $who): void {
    $enabled = axaFixture();
    $disabled = axaFixture(pluginEnabled: false);

    $call = function (App $app) use ($who): TestResponse {
        return match ($who) {
            'app user' => axaExport($app, axaSession($app)),
            'public key' => axaExport($app, axaKey($app, AppKeyType::JavascriptKey)),
            'scoped rest key' => axaExport($app, axaKey($app, AppKeyType::RestApiKey, ['records.read'])),
        };
    };

    $onEnabled = $call($enabled);
    $onDisabled = $call($disabled);

    axaAssertDenied($onEnabled);
    axaAssertDenied($onDisabled);
    expect($onDisabled->json())->toBe($onEnabled->json())
        ->and($onDisabled->json('message'))->not->toBe('Analytics plugin not enabled.');
})->with(['app user', 'public key', 'scoped rest key']);

test('a member without analytics.read gets the same answer whether or not the plugin is enabled', function (): void {
    $enabled = axaFixture();
    $disabled = axaFixture(pluginEnabled: false);
    $member = axaMember($enabled, 'limited', [Permission::RecordsRead]);
    AppRole::query()->create([
        'app_id' => $disabled->id, 'name' => 'Limited', 'slug' => 'limited', 'is_system' => false,
        'permissions' => [Permission::RecordsRead->value => true],
    ]);
    $disabled->users()->attach($member->id, ['role' => 'limited']);
    test()->actingAs($member, 'sanctum');

    $onEnabled = axaExport($enabled);
    $onDisabled = axaExport($disabled);

    axaAssertDenied($onEnabled);
    axaAssertDenied($onDisabled);
    expect($onDisabled->json())->toBe($onEnabled->json());
});

/*
|--------------------------------------------------------------------------
| Rate limits
|--------------------------------------------------------------------------
*/

test('the export route runs the address budget, authentication and the principal budget before binding', function (): void {
    $route = Route::getRoutes()->getByName('api.analytics.export');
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
        // ResolveAppContext would authenticate a second time, after binding.
        ->and($middleware)->not->toContain(ResolveAppContext::class);
});

test('the export is limited per key, and one key does not throttle another', function (): void {
    axaLimits(perPrincipal: 2);
    $app = axaFixture();
    $first = axaKey($app, AppKeyType::MasterKey);
    $second = axaKey($app, AppKeyType::RestApiKey);

    axaExport($app, $first)->assertOk()->assertHeader('X-RateLimit-Limit', '2');
    axaExport($app, $first)->assertOk();
    axaAssertRateLimited(axaExport($app, $first), 2);

    axaAssertExported(axaExport($app, $second), $app);
});

test('the export shares one principal budget with the module analytics routes', function (): void {
    axaLimits(perPrincipal: 2);
    $app = axaFixture();
    $headers = axaKey($app, AppKeyType::MasterKey);

    test()->getJson("/api/apps/{$app->id}/analytics/summary", $headers)->assertOk();
    axaExport($app, $headers)->assertOk();

    axaAssertRateLimited(axaExport($app, $headers), 2);
    axaAssertRateLimited(test()->getJson("/api/apps/{$app->id}/analytics/summary", $headers), 2);
});

test('a dashboard member is limited on the export', function (): void {
    axaLimits(perPrincipal: 1);
    $app = axaFixture();
    test()->actingAs(User::query()->findOrFail($app->owner_id), 'sanctum');

    axaExport($app)->assertOk();
    axaAssertRateLimited(axaExport($app), 1);
});

test('unauthenticated export requests are limited by address and never spend the app budget', function (): void {
    axaLimits(perPrincipal: 5, app: 5, unauthenticated: 2);
    $app = axaFixture();

    axaExport($app)->assertUnauthorized();
    axaExport($app)->assertUnauthorized();
    axaAssertRateLimited(axaExport($app), 2);

    // Invalid credentials from the same address: checked, then refused for the address.
    axaAssertRateLimited(axaExport($app, ['X-Mozia-Session-Token' => 'mz_session_'.str_repeat('0', 32)]), 2);

    // A key of the app at the same address keeps the whole budget of 5.
    $headers = axaKey($app, AppKeyType::MasterKey);
    foreach (range(1, 5) as $ignored) {
        axaExport($app, $headers)->assertOk();
    }
});
