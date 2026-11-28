<?php

use App\Enums\AppKeyType;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\ResolveAppContext;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * A1 — search pages, counts and limits only what the caller may see.
 *
 * v1.1.1 cut the page from the raw match set (`latest()->skip()->take()`) and only then
 * dropped, in PHP, the rows the caller could not read and the rows whose only match was
 * in a field hidden from them. The page came back short by exactly those rows, so its
 * shape was an oracle: an app user owning one older matching record (an "anchor") could
 * ask `limit=1&skip=0` and read an empty page as "a newer record I cannot read contains
 * my guess" -- other users' data, and hidden field values, recoverable one guess at a
 * time. `%` and `_` in the term were LIKE wildcards, which made those guesses cheap, and
 * the route had no rate limit at all.
 */
dataset('a1 public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

/** An app with one collection open to app users and public keys. */
function a1Fixture(): array
{
    $app = App::factory()->create();

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    return [$app, $collection];
}

function a1Session(App $app, AppUser $appUser): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

function a1Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

/**
 * A record created $minutesAgo minutes ago. Search lists newest first, so the age is
 * what decides a record's position in the match sequence.
 */
function a1Record(App $app, Collection $collection, array $data, ?array $acl, int $minutesAgo, ?AppUser $creator = null): Record
{
    return Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => $data,
        'acl' => $acl,
        'created_by' => $creator?->id,
        'created_at' => now()->subMinutes($minutesAgo),
        'updated_at' => now()->subMinutes($minutesAgo),
    ]);
}

/** Readable by the named app users only. */
function a1Private(AppUser ...$readers): array
{
    $ids = array_map(fn (AppUser $user): int => $user->id, $readers);

    return ['read' => ['app_users' => $ids], 'write' => ['app_users' => $ids]];
}

function a1Search(App $app, string $query, array $headers): TestResponse
{
    return test()->getJson("/api/apps/{$app->id}/search?{$query}", $headers);
}

/** @return array<int, int> */
function a1Ids(TestResponse $response): array
{
    return array_map(fn (array $item): int => $item['id'], $response->json('data') ?? []);
}

/*
|--------------------------------------------------------------------------
| The page-gap oracle
|--------------------------------------------------------------------------
*/

test('a newer record the caller cannot read does not empty the page', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);

    // Ann's anchor: older, hers, and holding both guesses.
    $anchor = a1Record($app, $collection, ['note' => 'GUESS-7Q GUESS-8Z'], a1Private($ann), 10, $ann);
    // Bob's record: newer, unreadable to Ann, holding one of them.
    a1Record($app, $collection, ['pin' => 'GUESS-7Q'], a1Private($bob), 1, $bob);

    // v1.1.1 took the newest raw match for `limit=1` -- Bob's -- and dropped it after
    // paging: an empty first page with total 1, and the anchor on `skip=1`. Both pages
    // must now describe Ann's record only.
    $first = a1Search($app, 'q=GUESS-7Q&limit=1&skip=0', $headers)->assertOk();
    $second = a1Search($app, 'q=GUESS-7Q&limit=1&skip=1', $headers)->assertOk();

    expect(a1Ids($first))->toBe([$anchor->id])
        ->and($first->json('meta.total'))->toBe(1)
        ->and(a1Ids($second))->toBe([])
        ->and($second->json('meta.total'))->toBe(1);

    // The guess Bob's record holds and the one it does not are answered identically,
    // page for page: nothing in the response depends on Bob's data.
    foreach (['limit=1&skip=0', 'limit=1&skip=1', 'limit=20&skip=0'] as $window) {
        $hit = a1Search($app, "q=GUESS-7Q&{$window}", $headers)->assertOk();
        $miss = a1Search($app, "q=GUESS-8Z&{$window}", $headers)->assertOk();

        expect(a1Ids($hit))->toBe(a1Ids($miss), "window [{$window}]")
            ->and($hit->json('meta'))->toBe($miss->json('meta'), "window [{$window}]");
    }
});

test('a record matching only in a field hidden from an app user does not empty the page or count', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);

    $anchor = a1Record($app, $collection, ['note' => 'SALARY-9137 SALARY-0000'], a1Private($ann), 10, $ann);

    // Newer, readable by everyone, its salary hidden from Ann.
    $payslip = a1Record($app, $collection, ['title' => 'payslip', 'salary' => 'SALARY-9137'], [
        'read' => ['public' => true],
        'write' => ['app_users' => [$bob->id]],
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['salary']]]],
    ], 1, $bob);

    $first = a1Search($app, 'q=SALARY-9137&limit=1&skip=0', $headers)->assertOk();
    $second = a1Search($app, 'q=SALARY-9137&limit=1&skip=1', $headers)->assertOk();

    // v1.1.1: the payslip filled the raw window, failed the hidden-field re-check, and the
    // first page came back empty -- confirming the hidden salary.
    expect(a1Ids($first))->toBe([$anchor->id])
        ->and($first->json('meta.total'))->toBe(1)
        ->and(a1Ids($second))->toBe([])
        ->and($second->json('meta.total'))->toBe(1)
        ->and($first->getContent().$second->getContent())->not->toContain('payslip');

    foreach (['limit=1&skip=0', 'limit=1&skip=1'] as $window) {
        $hit = a1Search($app, "q=SALARY-9137&{$window}", $headers)->assertOk();
        $miss = a1Search($app, "q=SALARY-0000&{$window}", $headers)->assertOk();

        expect(a1Ids($hit))->toBe(a1Ids($miss))
            ->and($hit->json('meta'))->toBe($miss->json('meta'));
    }

    // Control: Bob, from whom nothing is hidden, finds his payslip by the salary.
    $bobs = a1Search($app, 'q=SALARY-9137', a1Session($app, $bob))->assertOk();
    expect(a1Ids($bobs))->toBe([$payslip->id])
        ->and($bobs->json('meta.total'))->toBe(1);

    // And Ann still finds the payslip by what she can see of it.
    expect(a1Ids(a1Search($app, 'q=payslip', $headers)->assertOk()))->toBe([$payslip->id]);
});

test('a record matching only in a hidden field does not empty a public key page or count', function (AppKeyType $type): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Key($app, $type);

    // Records a public key may read: no `read` grant at all.
    $anchor = a1Record($app, $collection, ['title' => 'N4-ANCHOR SALARY-4242'], null, 10);
    a1Record($app, $collection, ['title' => 'payslip', 'salary' => 'SALARY-4242'], [
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['salary']]]],
    ], 1);

    // N4: a public key is redacted of every field any entry hides, so the payslip's only
    // match is invisible to it and must neither take the first slot nor be counted.
    $first = a1Search($app, 'q=SALARY-4242&limit=1&skip=0', $headers)->assertOk();
    $second = a1Search($app, 'q=SALARY-4242&limit=1&skip=1', $headers)->assertOk();

    expect(a1Ids($first))->toBe([$anchor->id])
        ->and($first->json('meta.total'))->toBe(1)
        ->and(a1Ids($second))->toBe([])
        ->and($second->json('meta.total'))->toBe(1);
})->with('a1 public key types');

/*
|--------------------------------------------------------------------------
| The term is a literal substring
|--------------------------------------------------------------------------
*/

test('percent, underscore and the escape character in the term are literal', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);

    $percent = a1Record($app, $collection, ['title' => 'A1 50% off'], null, 5);
    a1Record($app, $collection, ['title' => 'A1 50 percent'], null, 4);
    $underscore = a1Record($app, $collection, ['title' => 'A1 snake_case'], null, 3);
    a1Record($app, $collection, ['title' => 'A1 snakeXcase'], null, 2);
    $bang = a1Record($app, $collection, ['title' => 'A1 bang!'], null, 1);

    $callers = [
        'master key' => a1Key($app, AppKeyType::MasterKey),
        'app user' => a1Session($app, $ann),
    ];

    // On v1.1.1 `50%` also matched "50 percent", `snake_case` also matched "snakeXcase",
    // and a lone `%` or `_` matched every record.
    $expected = [
        '50%' => [$percent->id],
        '%' => [$percent->id],
        'snake_case' => [$underscore->id],
        '_' => [$underscore->id],
        '!' => [$bang->id],
        'g!' => [$bang->id],
        '!%' => [],
        '!!' => [],
    ];

    foreach ($callers as $caller => $headers) {
        foreach ($expected as $term => $ids) {
            $response = a1Search($app, 'q='.urlencode($term), $headers)->assertOk();

            expect(a1Ids($response))->toBe($ids, "{$caller}: term [{$term}]")
                ->and($response->json('meta.total'))->toBe(count($ids), "{$caller}: term [{$term}]");
        }
    }
});

/*
|--------------------------------------------------------------------------
| Rate limits: the F5 limiters of the records routes
|--------------------------------------------------------------------------
*/

function a1Limits(int $perPrincipal, int $app = 6000, int $unauthenticated = 60): void
{
    config([
        'mozia.rate_limit.sdk_requests_per_minute' => $perPrincipal,
        'mozia.rate_limit.app_requests_per_minute' => $app,
        'mozia.rate_limit.unauthenticated_requests_per_minute' => $unauthenticated,
    ]);
}

function a1AssertRateLimited(TestResponse $response, int $limit): void
{
    $response->assertStatus(429)
        ->assertJson(['success' => false, 'message' => 'Rate limit exceeded', 'code' => 'RATE_LIMIT'])
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', (string) $limit)
        ->assertHeader('X-RateLimit-Remaining', '0');
}

test('the search route runs the address budget, authentication and the principal budget before binding', function (): void {
    $route = Route::getRoutes()->getByName('api.search');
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

test('search is limited per app user, and one user does not throttle another', function (): void {
    a1Limits(perPrincipal: 2);
    [$app] = a1Fixture();
    $alice = a1Session($app, AppUser::factory()->create(['app_id' => $app->id]));
    $bob = a1Session($app, AppUser::factory()->create(['app_id' => $app->id]));

    a1Search($app, 'q=x', $alice)->assertOk();
    a1Search($app, 'q=x', $alice)->assertOk();
    a1AssertRateLimited(a1Search($app, 'q=x', $alice), 2);

    a1Search($app, 'q=x', $bob)->assertOk();
});

test('search shares one principal budget with the records routes', function (): void {
    a1Limits(perPrincipal: 2);
    [$app, $collection] = a1Fixture();
    $alice = a1Session($app, AppUser::factory()->create(['app_id' => $app->id]));

    test()->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1", $alice)->assertOk();
    a1Search($app, 'q=x', $alice)->assertOk();

    a1AssertRateLimited(a1Search($app, 'q=x', $alice), 2);
    a1AssertRateLimited(
        test()->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1", $alice),
        2,
    );
});

test('a public key is limited per client address on search', function (AppKeyType $type): void {
    a1Limits(perPrincipal: 1);
    [$app] = a1Fixture();
    $key = a1Key($app, $type);

    test()->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
        ->getJson("/api/apps/{$app->id}/search?q=x", $key)->assertOk();
    a1AssertRateLimited(
        test()->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])->getJson("/api/apps/{$app->id}/search?q=x", $key),
        1,
    );

    test()->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])
        ->getJson("/api/apps/{$app->id}/search?q=x", $key)->assertOk();
})->with('a1 public key types');

test('unauthenticated search is limited by address and never spends the app budget', function (): void {
    a1Limits(perPrincipal: 5, app: 5, unauthenticated: 2);
    [$app] = a1Fixture();

    a1Search($app, 'q=x', [])->assertUnauthorized();
    a1Search($app, 'q=x', [])->assertUnauthorized();
    a1AssertRateLimited(a1Search($app, 'q=x', []), 2);

    // Invalid credentials from the same address: checked, then refused for the address.
    a1AssertRateLimited(a1Search($app, 'q=x', ['X-Mozia-Session-Token' => 'mz_session_'.str_repeat('0', 32)]), 2);

    // A signed-in user at the same address keeps the whole budget of 5.
    $user = a1Session($app, AppUser::factory()->create(['app_id' => $app->id]));
    foreach (range(1, 5) as $ignored) {
        a1Search($app, 'q=x', $user)->assertOk();
    }
});

/*
|--------------------------------------------------------------------------
| Positive controls: what the caller may read is still found, in order
|--------------------------------------------------------------------------
*/

/**
 * Ann's view of one app: her own record, one shared with her, one public, one with no
 * ACL, two of Bob's she may not read, one in a server-only collection and one in another
 * app -- all matching TERM-A1.
 */
function a1ControlFixture(): array
{
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    $serverOnly = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'prices',
        'schema' => null,
        'app_user_permissions' => null,
        'public_key_permissions' => null,
    ]);

    $records = [
        'bob newest' => a1Record($app, $collection, ['t' => 'TERM-A1 bob newest'], a1Private($bob), 5, $bob),
        'no acl' => a1Record($app, $collection, ['t' => 'TERM-A1 no acl'], null, 10),
        'public' => a1Record($app, $collection, ['t' => 'TERM-A1 public'], ['read' => ['public' => true]], 20, $bob),
        'bob middle' => a1Record($app, $collection, ['t' => 'TERM-A1 bob middle'], a1Private($bob), 25, $bob),
        'shared' => a1Record($app, $collection, ['t' => 'TERM-A1 shared'], a1Private($bob, $ann), 30, $bob),
        'own' => a1Record($app, $collection, ['t' => 'TERM-A1 own'], a1Private($ann), 40, $ann),
        'server only' => a1Record($app, $serverOnly, ['t' => 'TERM-A1 server only'], null, 15),
    ];

    [$otherApp, $otherCollection] = a1Fixture();
    $records['other app'] = a1Record($otherApp, $otherCollection, ['t' => 'TERM-A1 other app'], null, 1);

    return [$app, $ann, $records];
}

test('an app user finds own, shared and public records, paged over what they may read', function (): void {
    [$app, $ann, $records] = a1ControlFixture();
    $headers = a1Session($app, $ann);
    $expected = [$records['no acl']->id, $records['public']->id, $records['shared']->id, $records['own']->id];

    $all = a1Search($app, 'q=TERM-A1', $headers)->assertOk();
    expect(a1Ids($all))->toBe($expected)
        ->and($all->json('meta.total'))->toBe(4);

    $pages = [];
    foreach ([0, 2, 4] as $skip) {
        $page = a1Search($app, "q=TERM-A1&limit=2&skip={$skip}", $headers)->assertOk();

        expect($page->json('meta.total'))->toBe(4);
        $pages[$skip] = a1Ids($page);
    }

    expect($pages[0])->toBe(array_slice($expected, 0, 2))
        ->and($pages[2])->toBe(array_slice($expected, 2, 2))
        ->and($pages[4])->toBe([]);
});

test('a master key finds every record of its app and nothing of another app', function (): void {
    [$app, , $records] = a1ControlFixture();

    $response = a1Search($app, 'q=TERM-A1', a1Key($app, AppKeyType::MasterKey))->assertOk();

    $mine = array_values(array_filter($records, fn (Record $record): bool => $record->app_id === $app->id));
    usort($mine, fn (Record $a, Record $b): int => $b->created_at <=> $a->created_at);

    expect(a1Ids($response))->toBe(array_map(fn (Record $record): int => $record->id, $mine))
        ->and($response->json('meta.total'))->toBe(7)
        ->and(a1Ids($response))->not->toContain($records['other app']->id);
});

test('a secret key keeps reading only records with no read ACL, in every collection', function (): void {
    [$app, , $records] = a1ControlFixture();

    $response = a1Search($app, 'q=TERM-A1', a1Key($app, AppKeyType::RestApiKey))->assertOk();

    // Unchanged rule (RecordService::filterByAcl): a non-master key reads records whose
    // ACL carries no `read` entry, and is not held to the app-user collection gate.
    expect(a1Ids($response))->toBe([$records['no acl']->id, $records['server only']->id])
        ->and($response->json('meta.total'))->toBe(2);
});

/*
|--------------------------------------------------------------------------
| The bound on the hidden-field re-check
|--------------------------------------------------------------------------
*/

test('above the bound, records carrying hidden fields are left out and the total is unknown, whatever the term', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);
    $hiddenFromBob = ['read' => ['public' => true], 'field_access' => ['hidden_fields' => ['app_users' => [(string) $bob->id => ['salary']]]]];

    $plain = a1Record($app, $collection, ['t' => 'BOUND-A1 plain'], null, 1);
    $redactedOne = a1Record($app, $collection, ['t' => 'BOUND-A1 one', 'salary' => 1], $hiddenFromBob, 2);
    $redactedTwo = a1Record($app, $collection, ['t' => 'BOUND-A1 two', 'salary' => 2], $hiddenFromBob, 3);

    // Two readable records carry `hidden_fields`: within a bound of 2 they are re-checked
    // and, matching in a field Ann sees, found and counted.
    config(['mozia.search.max_exact_total' => 2]);
    $exact = a1Search($app, 'q=BOUND-A1', $headers)->assertOk();
    expect(a1Ids($exact))->toBe([$plain->id, $redactedOne->id, $redactedTwo->id])
        ->and($exact->json('meta.total'))->toBe(3);

    // Over a bound of 1 they are left out for this caller and the total is withheld.
    config(['mozia.search.max_exact_total' => 1]);
    $bounded = a1Search($app, 'q=BOUND-A1', $headers)->assertOk();
    expect(a1Ids($bounded))->toBe([$plain->id])
        ->and($bounded->json('meta'))->not->toHaveKey('total');

    // The bound is decided without the term: a term matching nothing is withheld too.
    $nothing = a1Search($app, 'q=NO-SUCH-TERM', $headers)->assertOk();
    expect(a1Ids($nothing))->toBe([])
        ->and($nothing->json('meta'))->not->toHaveKey('total');

    // Master and secret keys never redact and are not bounded.
    $master = a1Search($app, 'q=BOUND-A1', a1Key($app, AppKeyType::MasterKey))->assertOk();
    expect($master->json('meta.total'))->toBe(3);
});

test('whether a hidden field holds the term never changes the answer, at any bound', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);

    // Ann's own matches for both guesses, one of them carrying a field map of its own.
    a1Record($app, $collection, ['t' => 'GUESS-A GUESS-B 1'], a1Private($ann), 30, $ann);
    a1Record($app, $collection, ['t' => 'GUESS-A GUESS-B 2'], a1Private($ann) + [
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $bob->id => ['t']]]],
    ], 20, $ann);

    // Newest: readable by Ann, GUESS-A only in a field hidden from her.
    a1Record($app, $collection, ['title' => 'payslip', 'salary' => 'GUESS-A'], [
        'read' => ['public' => true],
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['salary']]]],
    ], 1, $bob);

    foreach ([0, 1, 2, 3, 1000] as $bound) {
        config(['mozia.search.max_exact_total' => $bound]);

        foreach (['limit=1&skip=0', 'limit=1&skip=1', 'limit=1&skip=2', 'limit=20&skip=0'] as $window) {
            $hit = a1Search($app, "q=GUESS-A&{$window}", $headers)->assertOk();
            $miss = a1Search($app, "q=GUESS-B&{$window}", $headers)->assertOk();

            expect(a1Ids($hit))->toBe(a1Ids($miss), "bound {$bound}, window [{$window}]")
                ->and($hit->json('meta'))->toBe($miss->json('meta'), "bound {$bound}, window [{$window}]");
        }
    }
});
