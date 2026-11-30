<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\ResolveAppContext;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use App\Models\User;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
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
| Differential: what the caller cannot see changes nothing
|--------------------------------------------------------------------------
|
| Each test captures every page and total the caller gets for several terms and
| windows, then adds (a) matching records the caller may not read, (b) readable
| records whose ONLY match is in a field hidden from the caller -- top level, the
| legacy space, and a dotted nested name -- and (c) more readable records carrying
| `hidden_fields` than the bound a6df136 applied, and requires the very same answers.
|
| a6df136 bounded the hidden-field re-check by `mozia.search.max_exact_total` and, above
| it, dropped every record carrying `hidden_fields` from the caller's search: (c) alone
| changed the answers, and whether a record carried a field map at all -- ACL metadata
| the caller may not see -- decided whether it was found. The setting is lowered here so
| that path would trip; it must have no effect.
*/

/** An ACL fragment hiding $fields from one subject of one `hidden_fields` space. */
function a1HiddenFrom(string $space, int|string $subject, array $fields): array
{
    return ['field_access' => ['hidden_fields' => [$space => [(string) $subject => $fields]]]];
}

function a1Public(array $acl = []): array
{
    return ['read' => ['public' => true]] + $acl;
}

/**
 * Every page and total the caller gets for each term, over several windows.
 *
 * @param  array<int, string>  $terms
 * @return array<string, array{ids: array<int, int>, meta: mixed}>
 */
function a1Snapshot(App $app, array $headers, array $terms): array
{
    $windows = ['limit=1&skip=0', 'limit=1&skip=1', 'limit=1&skip=3', 'limit=2&skip=0', 'limit=2&skip=2', 'limit=3&skip=1', 'limit=20&skip=0'];
    $snapshot = [];

    foreach ($terms as $term) {
        foreach ($windows as $window) {
            $response = a1Search($app, 'q='.urlencode($term).'&'.$window, $headers)->assertOk();

            $snapshot["{$term} {$window}"] = ['ids' => a1Ids($response), 'meta' => $response->json('meta')];
        }
    }

    return $snapshot;
}

/** @param  array<int, int>  $ids */
function a1Page(array $ids): array
{
    return ['ids' => $ids, 'meta' => ['limit' => 20, 'skip' => 0, 'total' => count($ids)]];
}

const A1_EVERY_TERM = 'DIFF-ALPHA DIFF-BETA DIFF-GAMMA DIFF-SECRET';

function a1AppUserDifferential(): void
{
    a1Limits(perPrincipal: 1000);
    config(['mozia.search.max_exact_total' => 2]);

    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);

    $own = a1Record($app, $collection, ['t' => 'DIFF-ALPHA DIFF-BETA own'], a1Private($ann), 50, $ann);
    $shared = a1Record($app, $collection, ['t' => 'DIFF-ALPHA shared'], a1Private($bob, $ann), 45, $bob);
    // Readable, carries hidden_fields, and matches in what Ann sees.
    $payslip = a1Record($app, $collection, ['t' => 'DIFF-ALPHA DIFF-BETA payslip', 'salary' => 'PAY-1'],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['salary'])), 40, $bob);
    $open = a1Record($app, $collection, ['t' => 'DIFF-BETA open'], null, 35);
    // A field hidden from Bob, not from Ann: she may search it.
    $bobs = a1Record($app, $collection, ['t' => 'DIFF-ALPHA bob', 'salary' => 'DIFF-GAMMA'],
        a1Public(a1HiddenFrom('app_users', $bob->id, ['salary'])), 30, $bob);
    $nested = a1Record($app, $collection, ['t' => 'nested', 'profile' => ['city' => 'DIFF-BETA']], a1Private($ann), 25, $ann);

    $terms = ['DIFF-ALPHA', 'DIFF-BETA', 'DIFF-GAMMA', 'DIFF-SECRET'];
    $before = a1Snapshot($app, $headers, $terms);

    expect($before['DIFF-ALPHA limit=20&skip=0'])->toBe(a1Page([$bobs->id, $payslip->id, $shared->id, $own->id]))
        ->and($before['DIFF-BETA limit=20&skip=0'])->toBe(a1Page([$nested->id, $open->id, $payslip->id, $own->id]))
        ->and($before['DIFF-GAMMA limit=20&skip=0'])->toBe(a1Page([$bobs->id]))
        ->and($before['DIFF-SECRET limit=20&skip=0'])->toBe(a1Page([]))
        ->and($before['DIFF-ALPHA limit=2&skip=2']['ids'])->toBe([$shared->id, $own->id]);

    // (a) Matches Ann may not read: Bob's own records around every position, a server-only
    // collection, another app.
    foreach ([1, 27, 42, 60] as $age) {
        a1Record($app, $collection, ['t' => A1_EVERY_TERM], a1Private($bob), $age, $bob);
    }
    $serverOnly = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'prices', 'schema' => null,
        'app_user_permissions' => null, 'public_key_permissions' => null,
    ]);
    a1Record($app, $serverOnly, ['t' => A1_EVERY_TERM], null, 2);
    [$otherApp, $otherCollection] = a1Fixture();
    a1Record($otherApp, $otherCollection, ['t' => A1_EVERY_TERM], null, 3);

    // (b) Readable by Ann, every term only in a field hidden from her.
    a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['salary'])), 4, $bob);
    a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM],
        a1Public(a1HiddenFrom('users', $ann->id, ['salary'])), 33, $bob);
    a1Record($app, $collection, ['t' => 'inject', 'profile' => ['ssn' => A1_EVERY_TERM, 'city' => 'Rome']],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['profile.ssn'])), 47, $bob);

    // (c) More readable records carrying hidden_fields than the old bound: her own.
    for ($i = 0; $i < 5; $i++) {
        a1Record($app, $collection, ['t' => "filler {$i}"], a1Private($ann) + a1HiddenFrom('app_users', $bob->id, ['t']), 5 + $i, $ann);
    }

    expect(a1Snapshot($app, $headers, $terms))->toBe($before);

    // Controls: the injected values are there to be found by those who may see them.
    expect(a1Search($app, 'q=DIFF-SECRET', a1Key($app, AppKeyType::MasterKey))->assertOk()->json('meta.total'))->toBe(8)
        ->and(a1Search($app, 'q=DIFF-SECRET', a1Session($app, $bob))->assertOk()->json('meta.total'))->toBe(7);
}

test('records an app user cannot read or cannot see into change none of their pages or totals', function (): void {
    a1AppUserDifferential();
});

/*
| F-3: this used to force a model-evaluated membership path on the same engine and compare.
| That path is gone (no engine decides membership in PHP), so the SQL answer is held to the
| D1 reference instead, on the records as this engine returns them.
*/
test('the SQL answer for an app user equals the D1 reference on every record', function (): void {
    a1Limits(perPrincipal: 1000);

    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);

    a1Record($app, $collection, ['t' => 'DIFF-ALPHA own'], a1Private($ann), 50, $ann);
    a1Record($app, $collection, ['t' => 'DIFF-ALPHA bobs'], a1Private($bob), 45, $bob);
    a1Record($app, $collection, ['t' => 'payslip', 'salary' => 'DIFF-ALPHA'], a1Public(a1HiddenFrom('app_users', $ann->id, ['salary'])), 40, $bob);
    a1Record($app, $collection, ['t' => 'legacy', 'salary' => 'DIFF-ALPHA'], a1Public(a1HiddenFrom('users', $ann->id, ['salary'])), 35, $bob);
    a1Record($app, $collection, ['t' => 'dotted', 'profile' => ['ssn' => 'x', 'city' => 'DIFF-ALPHA']], a1Public(a1HiddenFrom('app_users', $ann->id, ['profile.ssn'])), 30, $bob);
    a1Record($app, $collection, ['t' => 'nested', 'deep' => ['er' => ['DIFF-ALPHA']]], a1Public(), 25, $bob);
    a1Record($app, $collection, ['t' => 'numbers', 'n' => 7, 'b' => true], a1Public(), 20, $bob);
    a1Record($app, $collection, ['DIFF-ALPHA-KEY' => 'v'], a1Public(), 15, $bob);
    a1Record($app, $collection, ['t' => 'poisoned', 'x' => 'DIFF-ALPHA'], a1Public(a1HiddenFrom('app_users', $ann->id, [1.5])), 10, $bob);

    $subject = \App\Support\Database\Dialect\HiddenFieldSubject::appUser($ann->id);
    $scope = \App\Support\Query\RecordReadScope::resolve(null, $app,
        new \App\Support\PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $ann->id));

    foreach (['DIFF-ALPHA', 'diff-alpha', 'alpha-key', '7', 'true', 'er', 'city'] as $term) {
        $expected = Record::query()->where('app_id', $app->id)->latest()->orderByDesc('id')->get()
            ->filter(fn (Record $r): bool => $scope->allows($r) && \Tests\Support\Differential\SearchOracle::matches(
                $r->getRawOriginal('data'), $r->getRawOriginal('acl'), $subject, $term))
            ->pluck('id')->values()->all();

        $response = a1Search($app, 'q='.urlencode($term).'&limit=100', $headers)->assertOk();

        expect(a1Ids($response))->toBe($expected, "term [{$term}]")
            ->and($response->json('meta.total'))->toBe(count($expected), "term [{$term}]");
    }
});

test('records a public key cannot read or cannot see into change none of its pages or totals', function (AppKeyType $type): void {
    a1Limits(perPrincipal: 1000);
    config(['mozia.search.max_exact_total' => 1]);

    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Key($app, $type);

    // A public key reads records with no `read` grant at all.
    $one = a1Record($app, $collection, ['t' => 'DIFF-ALPHA one'], null, 50);
    $two = a1Record($app, $collection, ['t' => 'DIFF-ALPHA DIFF-BETA two', 'salary' => 'PAY-2'],
        ['write' => ['app_users' => [$ann->id]]] + a1HiddenFrom('app_users', $ann->id, ['salary']), 40, $ann);
    $three = a1Record($app, $collection, ['t' => 'DIFF-BETA three'], null, 30);

    $terms = ['DIFF-ALPHA', 'DIFF-BETA', 'DIFF-SECRET'];
    $before = a1Snapshot($app, $headers, $terms);

    expect($before['DIFF-ALPHA limit=20&skip=0'])->toBe(a1Page([$two->id, $one->id]))
        ->and($before['DIFF-BETA limit=20&skip=0'])->toBe(a1Page([$three->id, $two->id]))
        ->and($before['DIFF-SECRET limit=20&skip=0'])->toBe(a1Page([]));

    // (a) Unreadable to a public key: a read grant, a server-only collection, another app.
    foreach ([1, 35, 60] as $age) {
        a1Record($app, $collection, ['t' => A1_EVERY_TERM], a1Private($ann), $age, $ann);
    }
    $serverOnly = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'prices', 'schema' => null,
        'app_user_permissions' => null, 'public_key_permissions' => null,
    ]);
    $serverOnlyMatch = a1Record($app, $serverOnly, ['t' => A1_EVERY_TERM], null, 2);
    [$otherApp, $otherCollection] = a1Fixture();
    a1Record($otherApp, $otherCollection, ['t' => A1_EVERY_TERM], null, 3);

    // (b) Readable, every term only in a field some entry hides -- so hidden from a public
    // key whoever the entry names (N4).
    $roles = a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM], a1HiddenFrom('roles', 'viewer', ['salary']), 4);
    $dashboard = a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM], a1HiddenFrom('dashboard_users', 1, ['salary']), 37);
    $appUsers = a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM], a1HiddenFrom('app_users', $ann->id, ['salary']), 45);
    $dotted = a1Record($app, $collection, ['t' => 'inject', 'profile' => ['ssn' => A1_EVERY_TERM]], a1HiddenFrom('app_users', $ann->id, ['profile.ssn']), 55);

    // (c) More readable records carrying hidden_fields than the old bound.
    for ($i = 0; $i < 5; $i++) {
        a1Record($app, $collection, ['t' => "filler {$i}"], a1HiddenFrom('roles', 'viewer', ['t']), 5 + $i);
    }

    expect(a1Snapshot($app, $headers, $terms))->toBe($before);

    // Control: a secret key sees every field of the records with no read grant, in every
    // collection.
    $secret = a1Search($app, 'q=DIFF-SECRET', a1Key($app, AppKeyType::RestApiKey))->assertOk();
    expect(a1Ids($secret))->toBe([$serverOnlyMatch->id, $roles->id, $dashboard->id, $appUsers->id, $dotted->id])
        ->and($secret->json('meta.total'))->toBe(5);
})->with('a1 public key types');

/** A dashboard member holding `records.read` through the role `member`. */
function a1Member(App $app): User
{
    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'member'], [
        'name' => 'Member',
        'is_system' => false,
        'permissions' => [Permission::RecordsRead->value => true],
    ]);

    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'member']);

    return $member;
}

test('records a dashboard member cannot read or cannot see into change none of their pages or totals', function (): void {
    a1Limits(perPrincipal: 1000);
    config(['mozia.search.max_exact_total' => 2]);

    [$app, $collection] = a1Fixture();
    $member = a1Member($app);
    $outsider = User::factory()->create();
    test()->actingAs($member, 'sanctum');

    $one = a1Record($app, $collection, ['t' => 'DIFF-ALPHA one'], null, 50);
    $two = a1Record($app, $collection, ['t' => 'DIFF-ALPHA DIFF-BETA two', 'salary' => 'PAY-2'],
        a1Public(a1HiddenFrom('roles', 'member', ['salary'])), 40);
    $three = a1Record($app, $collection, ['t' => 'DIFF-BETA three'], ['read' => ['roles' => ['member']]], 30);
    // Hidden from another role only: the member may search it.
    $four = a1Record($app, $collection, ['t' => 'four', 'salary' => 'DIFF-GAMMA'],
        a1Public(a1HiddenFrom('roles', 'viewer', ['salary'])), 20);

    $terms = ['DIFF-ALPHA', 'DIFF-BETA', 'DIFF-GAMMA', 'DIFF-SECRET'];
    $before = a1Snapshot($app, [], $terms);

    expect($before['DIFF-ALPHA limit=20&skip=0'])->toBe(a1Page([$two->id, $one->id]))
        ->and($before['DIFF-BETA limit=20&skip=0'])->toBe(a1Page([$three->id, $two->id]))
        ->and($before['DIFF-GAMMA limit=20&skip=0'])->toBe(a1Page([$four->id]))
        ->and($before['DIFF-SECRET limit=20&skip=0'])->toBe(a1Page([]));

    // (a) Unreadable to the member: granted to another user, or to another role.
    foreach ([1, 35, 60] as $age) {
        a1Record($app, $collection, ['t' => A1_EVERY_TERM], ['read' => ['dashboard_users' => [$outsider->id]]], $age);
    }
    a1Record($app, $collection, ['t' => A1_EVERY_TERM], ['read' => ['roles' => ['admin']]], 45);

    // (b) Readable, every term only in a field hidden from the member: by role, by user id,
    // by the legacy space, and a dotted nested name.
    a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM], a1Public(a1HiddenFrom('roles', 'member', ['salary'])), 2);
    a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM], a1Public(a1HiddenFrom('dashboard_users', $member->id, ['salary'])), 37);
    a1Record($app, $collection, ['t' => 'inject', 'salary' => A1_EVERY_TERM], a1Public(a1HiddenFrom('users', $member->id, ['salary'])), 47);
    a1Record($app, $collection, ['t' => 'inject', 'profile' => ['ssn' => A1_EVERY_TERM]], a1Public(a1HiddenFrom('roles', 'member', ['profile.ssn'])), 55);

    // (c) More readable records carrying hidden_fields than the old bound.
    for ($i = 0; $i < 5; $i++) {
        a1Record($app, $collection, ['t' => "filler {$i}"], a1HiddenFrom('roles', 'viewer', ['t']), 5 + $i);
    }

    expect(a1Snapshot($app, [], $terms))->toBe($before);

    expect(a1Search($app, 'q=DIFF-SECRET', a1Key($app, AppKeyType::MasterKey))->assertOk()->json('meta.total'))->toBe(8);
});

test('a readable record carrying hidden fields that visibly matches is found however many such records exist', function (): void {
    a1Limits(perPrincipal: 1000);
    config(['mozia.search.max_exact_total' => 1]);

    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);

    $payslip = a1Record($app, $collection, ['t' => 'VISIBLE-HIT payslip', 'salary' => 'PAY-3'],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['salary'])), 30, $bob);

    $carriers = 1;
    foreach ([0, 2, 5] as $more) {
        for ($i = 0; $i < $more; $i++) {
            a1Record($app, $collection, ['t' => 'filler'], a1Private($ann) + a1HiddenFrom('app_users', $bob->id, ['t']), 1, $ann);
            $carriers++;
        }

        $response = a1Search($app, 'q=VISIBLE-HIT', $headers)->assertOk();

        expect(a1Ids($response))->toBe([$payslip->id], "{$carriers} records carrying hidden_fields")
            ->and($response->json('meta.total'))->toBe(1, "{$carriers} records carrying hidden_fields");
    }
});

/*
|--------------------------------------------------------------------------
| The term meets the redacted document only
|--------------------------------------------------------------------------
*/

test('a visible value is never matched through text only a hidden field holds', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = a1Session($app, $ann);
    $acl = a1Public(a1HiddenFrom('app_users', $ann->id, ['salary']));

    // Identical in everything Ann may see; only the hidden salary holds a "1" in one.
    // The salaries are strings: since 1.2 numbers never match a term (D1, PGC-1).
    $hundred = a1Record($app, $collection, ['t' => 'flag', 'active' => true, 'salary' => '100'], $acl, 2, $bob);
    $twoHundred = a1Record($app, $collection, ['t' => 'flag', 'active' => true, 'salary' => '200'], $acl, 1, $bob);

    // a6df136 prefiltered on the raw text, which reached $hundred only through its hidden
    // salary, then let the PHP re-check accept it because the visible `true` reads as "1".
    $response = a1Search($app, 'q=1', $headers)->assertOk();
    $ids = a1Ids($response);

    expect(in_array($hundred->id, $ids, true))->toBe(in_array($twoHundred->id, $ids, true))
        ->and($response->json('meta.total'))->toBe(count($ids));

    // Bob sees the salaries, and they do tell the two apart for him.
    expect(a1Ids(a1Search($app, 'q=1', a1Session($app, $bob))->assertOk()))->toBe([$hundred->id]);
});

test('a hidden field and an absent field read the same to the term', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    $hidden = a1Record($app, $collection, ['a' => 'JX1', 'b' => 'JUNK', 'c' => 'JX2'],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['b'])), 2, $bob);
    $absent = a1Record($app, $collection, ['a' => 'JX1', 'c' => 'JX2'], a1Public(), 1, $bob);

    // Up to 1.1 a term could span the junction left where `b` was removed from the jsonb
    // text. Since 1.2 (D1, PGC-1) JSON punctuation matches nothing for anyone, so the
    // junction cannot tell the two records apart -- nor can the hidden key or its value.
    foreach (['JX1", "c": "JX2', 'JUNK', '"b"'] as $term) {
        $forAnn = a1Search($app, 'q='.urlencode($term), a1Session($app, $ann))->assertOk();

        expect(a1Ids($forAnn))->toBe([], "term [{$term}]")
            ->and($forAnn->json('meta.total'))->toBe(0, "term [{$term}]");
    }

    expect(a1Ids(a1Search($app, 'q=JX', a1Session($app, $ann))->assertOk()))->toBe([$absent->id, $hidden->id]);

    // Bob sees `b`: its value and its name are his to find.
    expect(a1Ids(a1Search($app, 'q=JUNK', a1Session($app, $bob))->assertOk()))->toBe([$hidden->id]);
});

test('a non-ASCII term matching only a hidden field never leaks, on every engine', function (string $hiddenValue, string $term): void {
    // DB-7 x A1: the Unicode match path -- engine-specific case folding, where F1 landed on
    // the MySQL/MariaDB family -- must still obey the hidden-field re-check. A term that
    // reaches a record only through a field hidden from the caller matches nothing for them;
    // a caller who may see the field still finds it by the same case-folded term. Runs in the
    // db-differential matrix, so it is asserted on PostgreSQL, MySQL and MariaDB alike.
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    // Readable by both; `secret` holds a non-ASCII value hidden from Ann only. Nothing Ann
    // may see carries the term.
    $record = a1Record($app, $collection, ['label' => 'plain', 'secret' => $hiddenValue],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['secret'])), 1, $bob);

    // Ann: the term lives only in her hidden field, so she finds nothing and counts nothing.
    $forAnn = a1Search($app, 'q='.urlencode($term), a1Session($app, $ann))->assertOk();
    expect(a1Ids($forAnn))->toBe([], "hidden [{$term}]")
        ->and($forAnn->json('meta.total'))->toBe(0, "hidden [{$term}]");

    // Bob sees `secret`; the same non-ASCII term, case-folded, finds the record for him.
    expect(a1Ids(a1Search($app, 'q='.urlencode($term), a1Session($app, $bob))->assertOk()))
        ->toBe([$record->id], "visible [{$term}]");
})->with([
    'Cyrillic case pair' => ['МОСКВА ЁЖ', 'москва'],
    'accented Latin' => ['ÉCOLE ÀÇÑ', 'école'],
    'CJK literal' => ['東京タワー', '京タ'],
])->group('db-differential');

test('a dotted hidden name keeps its whole top-level key out of that caller\'s search', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $forAnn = a1Session($app, $ann);
    $forBob = a1Session($app, $bob);

    $record = a1Record($app, $collection, ['t' => 'DOT-TITLE', 'profile' => ['ssn' => 'DOT-SSN', 'city' => 'DOT-CITY']],
        a1Public(a1HiddenFrom('app_users', $ann->id, ['profile.ssn'])), 1, $bob);

    a1Search($app, 'q=DOT-TITLE', $forAnn)->assertOk()
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.data.profile.city', 'DOT-CITY')
        ->assertJsonMissingPath('data.0.data.profile.ssn')
        ->assertJsonPath('meta.total', 1);

    // Documented over-hiding: the body keeps profile.city, the search does not reach it --
    // on every engine since 1.2.
    foreach (['DOT-SSN', 'DOT-CITY'] as $term) {
        $response = a1Search($app, "q={$term}", $forAnn)->assertOk();

        expect(a1Ids($response))->toBe([], $term)
            ->and($response->json('meta.total'))->toBe(0, $term);
        expect(a1Ids(a1Search($app, "q={$term}", $forBob)->assertOk()))->toBe([$record->id], $term);
    }
});

/*
|--------------------------------------------------------------------------
| Malformed field maps answer, and hide more rather than less
|--------------------------------------------------------------------------
*/

/**
 * One record per shape, its `salary` (or the named key) holding a term of its own; then
 * the caller searches each term. $found says whether the record must be a hit.
 *
 * @param  array<int, array{0: array, 1: array, 2: bool}>  $shapes  [acl, data, found]
 */
function a1AssertShapes(App $app, Collection $collection, array $headers, array $shapes): void
{
    a1Limits(perPrincipal: 1000);
    $records = [];

    foreach ($shapes as $i => [$acl, $data]) {
        $records[$i] = a1Record($app, $collection, $data, $acl, 1);
    }

    foreach ($shapes as $i => [, , $found]) {
        $response = a1Search($app, 'q='.sprintf('MAL%02dSECRET', $i), $headers)->assertOk();

        expect(a1Ids($response))->toBe($found ? [$records[$i]->id] : [], "shape {$i}")
            ->and($response->json('meta.total'))->toBe($found ? 1 : 0, "shape {$i}");
    }
}

function a1Salary(int $i): array
{
    return ['t' => "malformed {$i}", 'salary' => sprintf('MAL%02dSECRET', $i)];
}

test('malformed field maps never fail an app user search and never expose a hidden value', function (): void {
    [$app, $collection] = a1Fixture();
    // A small id: $indexed is a list as long as it (Tests\Support\SmallAppUserId).
    $ann = \Tests\Support\SmallAppUserId::create($app);
    $id = (string) $ann->id;

    $indexed = array_fill(0, $ann->id + 1, null);
    $indexed[$ann->id] = ['salary'];

    $map = fn (mixed $hidden): array => a1Public(['field_access' => ['hidden_fields' => $hidden]]);

    a1AssertShapes($app, $collection, a1Session($app, $ann), [
        // Shapes the model ignores: nothing is hidden, the value is Ann's to find.
        0 => [$map('x'), a1Salary(0), true],
        1 => [$map([1, 2]), a1Salary(1), true],
        2 => [$map(['app_users' => 'salary']), a1Salary(2), true],
        3 => [$map(['app_users' => [$id => 'salary']]), a1Salary(3), true],
        4 => [$map(['app_users' => [$id => [['salary']]]]), a1Salary(4), true],
        5 => [$map(['app_users' => [$id => [true, null]]]), a1Salary(5), true],
        // A number the model would render as "1.5": hidden more, not less.
        6 => [$map(['app_users' => [$id => [1.5]]]), a1Salary(6), false],
        // Shapes the model reads as hiding `salary`.
        7 => [$map(['app_users' => [$id => ['k' => 'salary']]]), a1Salary(7), false],
        8 => [$map(['app_users' => $indexed]), a1Salary(8), false],
        9 => [$map(['users' => [$id => ['salary']]]), a1Salary(9), false],
        10 => [$map(['app_users' => null]), a1Salary(10), true],
        11 => [a1Public(['field_access' => 'x']), a1Salary(11), true],
        // An integer name hides the key of that name.
        12 => [$map(['app_users' => [$id => [7]]]), ['t' => 'malformed 12', '7' => 'MAL12SECRET'], false],
        // Data that is not an object, with something hidden from Ann on it.
        13 => [$map(['app_users' => [$id => ['0']]]), ['MAL13SECRET', 'other'], false],
        14 => [$map(['app_users' => [$id => ['salary']], 'roles' => 'junk']), a1Salary(14), false],
    ]);
});

test('malformed field maps never fail a public key search and never expose a hidden value', function (): void {
    [$app, $collection] = a1Fixture();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $id = (string) $ann->id;

    // No `read` grant: a public key reads them all.
    $map = fn (mixed $hidden): array => ['field_access' => ['hidden_fields' => $hidden]];

    a1AssertShapes($app, $collection, a1Key($app, AppKeyType::JavascriptKey), [
        0 => [$map('x'), a1Salary(0), true],
        1 => [$map(['app_users' => ['salary']]), a1Salary(1), true],
        2 => [$map([[['salary']]]), a1Salary(2), false],
        3 => [$map(['app_users' => [$id => [1.5]]]), a1Salary(3), false],
        4 => [$map(['app_users' => [$id => [true]]]), a1Salary(4), true],
        5 => [$map(['roles' => ['viewer' => ['k' => 'salary']]]), a1Salary(5), false],
        6 => [$map(['roles' => ['viewer' => 'salary']]), a1Salary(6), true],
    ]);
});

test('malformed field maps never fail a dashboard member search and never expose a hidden value', function (): void {
    [$app, $collection] = a1Fixture();
    $member = a1Member($app);
    $id = (string) $member->id;
    test()->actingAs($member, 'sanctum');

    $map = fn (mixed $hidden): array => a1Public(['field_access' => ['hidden_fields' => $hidden]]);

    a1AssertShapes($app, $collection, [], [
        0 => [$map(['roles' => ['member' => 'salary']]), a1Salary(0), true],
        // A role entry is merged raw by the model, which cannot apply these: the record
        // matches nothing rather than failing or exposing.
        1 => [$map(['roles' => ['member' => [['salary']]]]), a1Salary(1), false],
        2 => [$map(['roles' => ['member' => [true]]]), a1Salary(2), false],
        3 => [$map(['roles' => ['member' => ['k' => 'salary']]]), a1Salary(3), false],
        4 => [$map(['roles' => ['member' => [7]]]), ['t' => 'malformed 4', '7' => 'MAL04SECRET'], false],
        5 => [$map(['roles' => ['member' => [1.5]]]), a1Salary(5), false],
        6 => [$map(['dashboard_users' => [$id => [['salary']]]]), a1Salary(6), true],
    ]);
});
