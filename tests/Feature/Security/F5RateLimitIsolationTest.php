<?php

use App\Enums\AppKeyType;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\AuthenticateWithMoziaKey;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use App\Support\PrincipalDTO;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

uses()->group('rate-limit');

/**
 * F5 -- SDK rate limits are isolated per verified principal.
 *
 * v1.1.0 kept ONE bucket per app (`mozia:rate:{app}`), and Laravel's middleware priority
 * hoisted `throttle:sdk` ahead of `mozia.app-auth`, so the bucket filled before anyone was
 * authenticated. Runtime evidence (examples-38d, SEC-RATE-01/02): one user spending the
 * budget got every other user of the app 429; 119 requests with no credentials at all
 * did the same. These tests pin the replacement policy:
 *
 *  - authenticated requests: per principal, plus an app-wide ceiling;
 *  - requests that fail authentication: per client address (IPv6 per /64), never the app's;
 *  - the 429 keeps its RATE_LIMIT body, Retry-After and X-RateLimit-* headers.
 */
function f5Fixture(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'pings',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    return [$app, $collection, "/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1"];
}

/** A signed-in app user of $app: the X-Mozia-Session-Token header the SDK sends. */
function f5Session(App $app, ?AppUser $user = null): array
{
    $user ??= AppUser::factory()->create(['app_id' => $app->id]);
    $raw = 'mz_session_'.bin2hex(random_bytes(16));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

function f5Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

/** One GET from a given client address. */
function f5Get(string $url, array $headers = [], string $address = '127.0.0.1'): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $address])->getJson($url, $headers);
}

function f5Limits(int $perPrincipal, int $app = 6000, int $unauthenticated = 60): void
{
    config([
        'mozia.rate_limit.sdk_requests_per_minute' => $perPrincipal,
        'mozia.rate_limit.app_requests_per_minute' => $app,
        'mozia.rate_limit.unauthenticated_requests_per_minute' => $unauthenticated,
    ]);
}

function f5AssertRateLimited(TestResponse $response, int $limit): void
{
    $response->assertStatus(429)
        ->assertJson(['success' => false, 'message' => 'Rate limit exceeded', 'code' => 'RATE_LIMIT'])
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', (string) $limit)
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-RateLimit-Reset');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
}

/*
|--------------------------------------------------------------------------
| Every SDK route: address budget -> auth -> principal budget -> bindings
|--------------------------------------------------------------------------
*/

test('every SDK route runs the unauthenticated budget, authentication and the principal budget before route-model binding', function (): void {
    $router = app('router');
    $covered = [];
    $misordered = [];

    foreach (Route::getRoutes() as $route) {
        $middleware = $router->gatherRouteMiddleware($route);

        foreach ($middleware as $entry) {
            // The pre-F5 limiter name must not survive anywhere: wherever it sits in a
            // route file, the priority list runs it before authentication.
            expect(is_string($entry) && str_starts_with($entry, ThrottleRequests::class.':sdk'))
                ->toBeFalse("{$route->uri()} still uses throttle:sdk");
        }

        $sdk = array_search(ThrottleSdkRequests::class, $middleware, true);
        $bindings = array_search(SubstituteBindings::class, $middleware, true);

        // The auth middleware are in the priority list for every route that uses them,
        // throttled or not: none of them may run after binding.
        foreach ([AuthenticateAppUser::class, AuthenticateWithMoziaKey::class] as $authMiddleware) {
            $position = array_search($authMiddleware, $middleware, true);

            if ($position !== false && $bindings !== false && $position > $bindings) {
                $misordered[] = implode('|', $route->methods())." {$route->uri()}: auth after bindings";
            }
        }

        if ($sdk === false) {
            continue;
        }

        $covered[] = $route->getName();
        $guest = array_search(ThrottleUnauthenticatedSdkRequests::class, $middleware, true);
        $auth = array_search(AuthenticateAppUser::class, $middleware, true);
        $auth = $auth === false ? array_search(AuthenticateWithMoziaKey::class, $middleware, true) : $auth;

        if ($guest === false || $auth === false || $bindings === false
            || ! ($guest < $auth && $auth < $sdk && $sdk < $bindings)) {
            $misordered[] = implode('|', $route->methods())." {$route->uri()}: ".implode(', ', $middleware);
        }
    }

    expect($misordered)->toBe([])
        ->and($covered)->toContain(
            'api.records.index', 'api.records.store', 'api.records.show', 'api.records.update', 'api.records.destroy',
            'api.collections.index', 'api.collections.store', 'api.collections.migrations.rollback',
            'api.files.index', 'api.files.store', 'api.files.show', 'api.files.destroy',
            'api.realtime.subscribe', 'api.realtime.unsubscribe', 'api.realtime.heartbeat', 'api.realtime.disconnect',
            'api.broadcasting.auth',
            // Functions MANAGEMENT routes (index/create/…) are server-key/dashboard (mozia.api-key),
            // not app-user SDK routes, so they carry their own auth, not the SDK throttle. Only the
            // app-user-facing invoke route is on the SDK stack (guest→auth→sdk→bindings).
            'api.push.send', 'api.functions.invoke', 'api.hooks.index', 'api.hooks.store',
            // POST /analytics accepts public keys; it had no limit at all before F5.
            'api.analytics.index', 'api.analytics.store', 'api.analytics.summary',
        );
});

/*
|--------------------------------------------------------------------------
| SEC-RATE-02: unauthenticated traffic never spends an app's budget
|--------------------------------------------------------------------------
*/

test('an unauthenticated flood does not 429 a signed-in user, even from the same address', function (): void {
    f5Limits(perPrincipal: 5, app: 5, unauthenticated: 3);
    [$app, , $url] = f5Fixture();
    $user = f5Session($app);

    $statuses = [];
    foreach (range(1, 20) as $ignored) {
        $statuses[] = f5Get($url)->getStatusCode();
    }

    // Still limited by address: three 401s, then 429.
    expect(array_slice($statuses, 0, 3))->toBe([401, 401, 401])
        ->and(array_unique(array_slice($statuses, 3)))->toBe([429]);

    // The flood came from 127.0.0.1 too, and neither the user's budget nor the app
    // ceiling (both 5) was touched.
    foreach (range(1, 5) as $ignored) {
        f5Get($url, $user)->assertOk();
    }
});

test('invalid credentials are counted by address, not against the app', function (string $credential): void {
    f5Limits(perPrincipal: 3, app: 3, unauthenticated: 100);
    [$app, , $url] = f5Fixture();
    $headers = match ($credential) {
        'unknown session token' => ['X-Mozia-Session-Token' => 'mz_session_'.str_repeat('0', 32)],
        'unknown app key' => ['X-Mozia-App-Key' => 'mz_unknown_'.str_repeat('0', 40)],
        'key of another app' => f5Key(App::factory()->create(), AppKeyType::RestApiKey),
    };

    foreach (range(1, 10) as $ignored) {
        expect(f5Get($url, $headers)->getStatusCode())->toBeIn([401, 403]);
    }

    $user = f5Session($app);
    foreach (range(1, 3) as $ignored) {
        f5Get($url, $user)->assertOk();
    }
})->with(['unknown session token', 'unknown app key', 'key of another app']);

test('an address over the unauthenticated budget gets 429 RATE_LIMIT with retry headers', function (): void {
    f5Limits(perPrincipal: 100, unauthenticated: 2);
    [, , $url] = f5Fixture();

    f5Get($url)->assertUnauthorized()
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1');
    f5Get($url)->assertUnauthorized();

    f5AssertRateLimited(f5Get($url), 2);

    // A client that does not ask for JSON is refused the same way on the API.
    $plain = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get($url);
    $plain->assertStatus(429)->assertJsonPath('code', 'RATE_LIMIT')->assertHeader('Retry-After');
});

/**
 * Count the queries that read the apps table from now on. Route-model binding of {app}
 * and both SDK auth middleware read it, so zero means neither ran.
 */
function f5WatchAppLookups(int &$lookups): void
{
    DB::listen(function (QueryExecuted $query) use (&$lookups): void {
        if (preg_match('/\\bfrom\\s+["`]?apps["`]?/i', $query->sql) === 1) {
            $lookups++;
        }
    });
}

test('an over-budget address with no credential is refused before binding or authentication run', function (): void {
    f5Limits(perPrincipal: 100, unauthenticated: 2);
    [$app, $collection, $url] = f5Fixture();
    $lookups = 0;
    f5WatchAppLookups($lookups);

    f5Get($url)->assertUnauthorized();
    f5Get($url)->assertUnauthorized();

    // Control: while under budget the downstream does run and reads the app.
    expect($lookups)->toBeGreaterThan(0);

    $lookups = 0;
    f5AssertRateLimited(f5Get($url), 2);
    expect($lookups)->toBe(0);

    // Nor for a record id that does not exist: still 429, still no lookup.
    $lookups = 0;
    f5AssertRateLimited(f5Get("/api/apps/{$app->id}/collections/{$collection->id}/records/999999999"), 2);
    expect($lookups)->toBe(0);
});

test('an over-budget address still authenticates a request that carries a credential', function (): void {
    f5Limits(perPrincipal: 100, unauthenticated: 2);
    [$app, , $url] = f5Fixture();

    f5Get($url)->assertUnauthorized();
    f5Get($url)->assertUnauthorized();
    f5AssertRateLimited(f5Get($url), 2);

    // Valid credentials from the same address pass.
    f5Get($url, f5Session($app))->assertOk();
    f5Get($url, f5Key($app, AppKeyType::Read))->assertOk();

    // An invalid one is checked (the app is read) and then refused for the address.
    $lookups = 0;
    f5WatchAppLookups($lookups);
    f5AssertRateLimited(f5Get($url, ['X-Mozia-Session-Token' => 'mz_session_'.str_repeat('0', 32)]), 2);
    expect($lookups)->toBeGreaterThan(0);

    $lookups = 0;
    f5AssertRateLimited(f5Get($url, ['Authorization' => 'Bearer 1|not-a-real-token']), 2);
    expect($lookups)->toBeGreaterThan(0);
});

/*
|--------------------------------------------------------------------------
| A missing id is not an existence oracle (review M1)
|--------------------------------------------------------------------------
*/

test('a signed-in user gets the same 404 and the same budget headers for a missing and an unreadable record', function (): void {
    f5Limits(perPrincipal: 5);
    [$app, $collection] = f5Fixture();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $hidden = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['n' => 1],
        'acl' => ['read' => ['app_users' => [$owner->id]], 'write' => ['app_users' => [$owner->id]]],
    ]);
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";
    $reader = f5Session($app);

    $missing = f5Get("{$base}/999999999", $reader);
    $unreadable = f5Get("{$base}/{$hidden->id}", $reader);

    // Before M1 the missing id was answered by route-model binding before authentication:
    // counted against the address (limit 60) instead of the principal (limit 5).
    expect($missing->status())->toBe(404)
        ->and($unreadable->status())->toBe(404)
        ->and($missing->json())->toBe($unreadable->json());
    $missing->assertHeader('X-RateLimit-Limit', '5')->assertHeader('X-RateLimit-Remaining', '4');
    $unreadable->assertHeader('X-RateLimit-Limit', '5')->assertHeader('X-RateLimit-Remaining', '3');
});

test('an unauthenticated caller gets the same 401 for an existing and a missing record', function (): void {
    [$app, $collection] = f5Fixture();
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['n' => 1]]);
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    foreach ([[], ['X-Mozia-Session-Token' => 'mz_session_'.str_repeat('0', 32)]] as $headers) {
        $existing = f5Get("{$base}/{$record->id}", $headers);
        $missing = f5Get("{$base}/999999999", $headers);

        expect($existing->status())->toBe(401)
            ->and($missing->status())->toBe(401)
            ->and($existing->json())->toBe($missing->json());
    }

    // Nor does another app's collection id tell an unauthenticated caller anything.
    [, $otherCollection] = f5Fixture();
    expect(f5Get("/api/apps/{$app->id}/collections/{$otherCollection->id}/records")->status())->toBe(401);
});

/*
|--------------------------------------------------------------------------
| SEC-RATE-01: one principal cannot starve another
|--------------------------------------------------------------------------
*/

test('one user exhausting their budget does not 429 another user, and still gets 429 themselves', function (): void {
    f5Limits(perPrincipal: 3);
    [$app, , $url] = f5Fixture();
    $alice = f5Session($app);
    $bob = f5Session($app);

    foreach (range(1, 3) as $ignored) {
        f5Get($url, $alice)->assertOk();
    }
    f5AssertRateLimited(f5Get($url, $alice), 3);

    foreach (range(1, 3) as $ignored) {
        f5Get($url, $bob)->assertOk();
    }
    f5AssertRateLimited(f5Get($url, $bob), 3);
    f5AssertRateLimited(f5Get($url, $alice), 3);
});

test('two sessions of the same app user share one budget', function (): void {
    f5Limits(perPrincipal: 2);
    [$app, , $url] = f5Fixture();
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $phone = f5Session($app, $user);
    $laptop = f5Session($app, $user);

    f5Get($url, $phone)->assertOk();
    f5Get($url, $laptop)->assertOk();
    f5AssertRateLimited(f5Get($url, $phone), 2);
});

test('a server key is one principal wherever it calls from', function (): void {
    f5Limits(perPrincipal: 2);
    [$app, , $url] = f5Fixture();
    $key = f5Key($app, AppKeyType::Read);

    f5Get($url, $key, '198.51.100.1')->assertOk();
    f5Get($url, $key, '198.51.100.1')->assertOk();
    f5AssertRateLimited(f5Get($url, $key, '198.51.100.2'), 2);
});

test('a public client key is split by client address', function (): void {
    f5Limits(perPrincipal: 2);
    [$app, , $url] = f5Fixture();
    $key = f5Key($app, AppKeyType::JavascriptKey);

    f5Get($url, $key, '198.51.100.1')->assertOk();
    f5Get($url, $key, '198.51.100.1')->assertOk();
    f5AssertRateLimited(f5Get($url, $key, '198.51.100.1'), 2);

    // Another installation of the same app, with the same embedded key.
    f5Get($url, $key, '198.51.100.2')->assertOk();
});

/*
|--------------------------------------------------------------------------
| The app-wide ceiling
|--------------------------------------------------------------------------
*/

test('the app-wide ceiling caps all principals of an app together', function (): void {
    f5Limits(perPrincipal: 100, app: 3);
    [$app, , $url] = f5Fixture();

    foreach (range(1, 3) as $ignored) {
        f5Get($url, f5Session($app))->assertOk();
    }

    f5AssertRateLimited(f5Get($url, f5Session($app)), 3);

    // Another app is not affected.
    [$otherApp, , $otherUrl] = f5Fixture();
    f5Get($otherUrl, f5Session($otherApp))->assertOk();
});

test('requests refused for a principal over its own budget do not drain the app ceiling', function (): void {
    f5Limits(perPrincipal: 2, app: 4);
    [$app, , $url] = f5Fixture();
    $alice = f5Session($app);
    $bob = f5Session($app);

    f5Get($url, $alice)->assertOk();
    f5Get($url, $alice)->assertOk();
    foreach (range(1, 10) as $ignored) {
        f5Get($url, $alice)->assertStatus(429);
    }

    // Two of the four ceiling slots are left for Bob.
    f5Get($url, $bob)->assertOk();
    f5Get($url, $bob)->assertOk();

    f5AssertRateLimited(f5Get($url, f5Session($app)), 4);
});

test('an app ceiling of 0 registers no ceiling', function (): void {
    f5Limits(perPrincipal: 10, app: 0);

    $request = Request::create('http://localhost/api/apps/1/collections', 'GET');
    $request->attributes->set('principal', new PrincipalDTO(type: 'app_user', appId: 1, appUserId: 7));

    $limits = RateLimiter::limiter('sdk')($request);

    expect($limits)->toHaveCount(1)
        ->and($limits[0]->maxAttempts)->toBe(10);
});

/*
|--------------------------------------------------------------------------
| Bucket keys: verified identity and client address only
|--------------------------------------------------------------------------
*/

function f5SdkKeys(PrincipalDTO $principal, array $headers = [], string $address = '127.0.0.1'): array
{
    $request = Request::create('http://localhost/api/apps/1/collections', 'GET', server: ['REMOTE_ADDR' => $address]);
    $request->headers->add($headers);
    $request->attributes->set('principal', $principal);

    return array_map(fn ($limit) => $limit->key, RateLimiter::limiter('sdk')($request));
}

function f5ClientKey(string $address): string
{
    $request = Request::create('http://localhost/api/apps/1/collections', 'GET', server: ['REMOTE_ADDR' => $address]);

    return RateLimiter::limiter(ThrottleUnauthenticatedSdkRequests::LIMITER)($request)->key;
}

test('authenticated keys come from the verified principal, not from request headers', function (): void {
    $user = new PrincipalDTO(type: 'app_user', appId: 1, appUserId: 7);

    expect(f5SdkKeys($user, ['X-Mozia-Session-Token' => 'one']))
        ->toBe(f5SdkKeys($user, ['X-Mozia-Session-Token' => 'two', 'X-Mozia-App-Key' => 'three']))
        ->and(f5SdkKeys($user)[0])->not->toBe(f5SdkKeys(new PrincipalDTO(type: 'app_user', appId: 1, appUserId: 8))[0])
        // Same id, different principal type: different buckets.
        ->and(f5SdkKeys($user)[0])->not->toBe(f5SdkKeys(new PrincipalDTO(type: 'dashboard_user', appId: 1, dashboardUserId: 7))[0])
        // The ceiling is per app.
        ->and(f5SdkKeys($user)[1])->toBe(f5SdkKeys(new PrincipalDTO(type: 'app_user', appId: 1, appUserId: 8))[1])
        ->and(f5SdkKeys($user)[1])->not->toBe(f5SdkKeys(new PrincipalDTO(type: 'app_user', appId: 2, appUserId: 7))[1]);
});

test('IPv6 clients share a bucket per /64 and IPv4 clients per address', function (): void {
    expect(f5ClientKey('2001:db8:abcd:12::1'))->toBe(f5ClientKey('2001:db8:abcd:12:ffff:ffff:ffff:fffe'))
        ->and(f5ClientKey('2001:db8:abcd:12::1'))->not->toBe(f5ClientKey('2001:db8:abcd:13::1'))
        ->and(f5ClientKey('203.0.113.1'))->not->toBe(f5ClientKey('203.0.113.2'))
        // An IPv4-mapped IPv6 address is the IPv4 client it carries.
        ->and(f5ClientKey('::ffff:203.0.113.1'))->toBe(f5ClientKey('203.0.113.1'));
});

test('the IPv6 prefix length is configurable and an invalid one falls back to /64', function (): void {
    config(['mozia.rate_limit.ipv6_prefix_length' => 48]);
    expect(f5ClientKey('2001:db8:abcd:12::1'))->toBe(f5ClientKey('2001:db8:abcd:99::1'))
        ->and(f5ClientKey('2001:db8:abcd:12::1'))->not->toBe(f5ClientKey('2001:db8:abce:12::1'));

    config(['mozia.rate_limit.ipv6_prefix_length' => 0]);
    expect(f5ClientKey('2001:db8:abcd:12::1'))->toBe(f5ClientKey('2001:db8:abcd:12::2'))
        ->and(f5ClientKey('2001:db8:abcd:12::1'))->not->toBe(f5ClientKey('2001:db8:abcd:13::1'));
});

test('IPv6 addresses in one /64 share the unauthenticated budget over HTTP; another /64 does not', function (): void {
    f5Limits(perPrincipal: 100, unauthenticated: 2);
    [, , $url] = f5Fixture();

    f5Get($url, [], '2001:db8:abcd:12::1')->assertUnauthorized();
    f5Get($url, [], '2001:db8:abcd:12::2')->assertUnauthorized();
    f5AssertRateLimited(f5Get($url, [], '2001:db8:abcd:12:aaaa:bbbb:cccc:dddd'), 2);

    f5Get($url, [], '2001:db8:abcd:13::1')->assertUnauthorized();
    f5Get($url, [], '203.0.113.9')->assertUnauthorized();
});

test('a spoofed X-Forwarded-For from an untrusted peer does not change the bucket', function (): void {
    config(['trustedproxy.proxies' => null]);
    f5Limits(perPrincipal: 100, unauthenticated: 2);
    [, , $url] = f5Fixture();

    f5Get($url, ['X-Forwarded-For' => '192.0.2.1'], '203.0.113.7')->assertUnauthorized();
    f5Get($url, ['X-Forwarded-For' => '192.0.2.2'], '203.0.113.7')->assertUnauthorized();
    f5AssertRateLimited(f5Get($url, ['X-Forwarded-For' => '192.0.2.3'], '203.0.113.7'), 2);
});

test('X-Forwarded-For is honoured only from a configured trusted proxy', function (): void {
    config(['trustedproxy.proxies' => '203.0.113.7']);
    f5Limits(perPrincipal: 100, unauthenticated: 2);
    [, , $url] = f5Fixture();

    f5Get($url, ['X-Forwarded-For' => '192.0.2.1'], '203.0.113.7')->assertUnauthorized();
    f5Get($url, ['X-Forwarded-For' => '192.0.2.1'], '203.0.113.7')->assertUnauthorized();
    f5AssertRateLimited(f5Get($url, ['X-Forwarded-For' => '192.0.2.1'], '203.0.113.7'), 2);

    // A different client behind the same proxy has its own bucket.
    f5Get($url, ['X-Forwarded-For' => '192.0.2.2'], '203.0.113.7')->assertUnauthorized();
});
