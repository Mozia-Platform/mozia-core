<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use App\Support\PrincipalDTO;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * REL-03 -- the record ACL is applied BEFORE count, offset, limit and cursor selection.
 *
 * Until REL-03 the listing ran its count, its window and its cursor on the unfiltered match
 * set and dropped unreadable rows from the one page afterwards, in PHP. Four defects
 * followed from that one ordering:
 *
 *   A. next_cursor / prev_cursor were built from the first and last rows of the RAW page,
 *      so a token could carry the id and sort value of a record the caller cannot read.
 *      base64 is an encoding, not a protection.
 *   B. meta.total was overwritten with the size of the filtered page.
 *   C. A page came back short whenever its window held an unreadable row, and `skip`
 *      counted rows the caller never saw.
 *   D. The query cache stored the raw page under a key with no principal in it, and the
 *      ACL filter then judged the CACHED models -- so an ACL revoked without a
 *      RecordUpdated event kept being honoured from the cache.
 *
 * The fixture places unreadable records before, between and after the readable ones in
 * sort order, because a fixture whose hidden rows all sort last cannot see any of the
 * four: the window never contains one.
 *
 * One numeric id is deliberately shared by a dashboard user and an app user ($twin), so a
 * grant in one id space can be checked not to leak into the other.
 */
function racl(): array
{
    $twin = 7_000_000 + random_int(0, 999_999);

    // The walks below issue several hundred listing requests against one app; the per-app
    // SDK limit (120/min) is not what these tests are about.
    config(['mozia.rate_limit.sdk_requests_per_minute' => 100_000]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    foreach (['member', 'viewer'] as $slug) {
        AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
            'name' => ucfirst($slug),
            'is_system' => false,
            'permissions' => [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true],
        ]);
    }

    $member = User::factory()->create(['id' => $twin]);
    $app->users()->attach($member->id, ['role' => 'member']);

    $ann = AppUser::factory()->create(['id' => $twin, 'app_id' => $app->id, 'name' => 'Ann']);
    $bob = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Bob']);

    // n => [acl, created_by]. Readable by:  ann {2,3,6,7,8}  bob {1,2,7,8}
    // member (role "member", users.id = twin) {2,5,7,9}   keys {7}   owner/master/super: all
    $layout = [
        1 => [['read' => ['app_users' => [$bob->id]]], null],
        2 => [['read' => ['public' => true]], null],
        3 => [['read' => ['app_users' => [$twin]]], null],                // ann, never the member
        4 => [['read' => ['public' => false]], null],
        5 => [['read' => ['roles' => ['member']]], null],
        6 => [['read' => ['public' => false]], $ann->id],                 // ann is the creator
        7 => [null, null],
        8 => [['read' => ['app_users' => [$ann->id, $bob->id]]], null],
        9 => [['read' => ['dashboard_users' => [$twin]]], null],          // the member, never ann
    ];

    $ids = [];
    foreach ($layout as $n => [$acl, $createdBy]) {
        $ids[$n] = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['n' => $n, 'title' => "t{$n}"],
            'acl' => $acl,
            'created_by' => $createdBy,
        ])->id;
    }

    return compact('app', 'collection', 'owner', 'member', 'ann', 'bob', 'ids', 'twin');
}

function raclSession(App $app, AppUser $user): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

function raclKey(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

function raclUrl(App $app, Collection $collection, string $query = ''): string
{
    return "/api/apps/{$app->id}/collections/{$collection->id}/records".($query === '' ? '' : "?{$query}");
}

/** @param array<int, int> $ns */
function raclIds(array $f, array $ns): array
{
    return array_map(fn (int $n) => $f['ids'][$n], $ns);
}

/**
 * Every principal the listing distinguishes, with the n values it may read.
 *
 * @return array<string, array{0: callable(array, \Illuminate\Foundation\Testing\TestCase): \Illuminate\Foundation\Testing\TestCase, 1: array<string, string>, 2: array<int, int>}>
 */
function raclPrincipals(array $f): array
{
    $all = range(1, 9);

    return [
        'app user ann' => [fn ($t) => $t, raclSession($f['app'], $f['ann']), [2, 3, 6, 7, 8]],
        'app user bob' => [fn ($t) => $t, raclSession($f['app'], $f['bob']), [1, 2, 7, 8]],
        'dashboard member role' => [fn ($t) => $t->actingAs($f['member'], 'sanctum'), [], [2, 5, 7, 9]],
        'secret rest key' => [fn ($t) => $t, raclKey($f['app'], AppKeyType::RestApiKey), [7]],
        'master key' => [fn ($t) => $t, raclKey($f['app'], AppKeyType::MasterKey), $all],
        'app owner' => [fn ($t) => $t->actingAs($f['owner'], 'sanctum'), [], $all],
        'super admin' => [fn ($t) => $t->actingAs(User::factory()->create(['is_super_admin' => true]), 'sanctum'), [], $all],
    ];
}

/**
 * One request as exactly one principal. actingAs() and withHeaders() both persist for the
 * rest of a test, so without the reset a session token or a dashboard login from an
 * earlier request would ride along and the response would describe the wrong caller.
 * Scoped instances -- Cache::memo() among them -- are per request in production and are
 * reset here for the same reason.
 */
function raclGet($test, array $principal, string $url): array
{
    [$as, $headers] = $principal;

    $test->flushHeaders();
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return $as($test)->withHeaders($headers)->getJson($url)->assertOk()->json();
}

/** @return array{id: int, field: string, value: mixed}|null */
function raclDecodeCursor(?string $cursor): ?array
{
    if ($cursor === null) {
        return null;
    }

    return json_decode(base64_decode($cursor, true) ?: 'null', true);
}

function raclSeedCursor(int|float $value): string
{
    return base64_encode(json_encode(['id' => 0, 'field' => 'n', 'value' => $value]));
}

/*
|--------------------------------------------------------------------------
| B and C. meta.total and full pages, every principal, both directions
|--------------------------------------------------------------------------
*/

it('counts and pages only authorized records for every principal', function (): void {
    $f = racl();

    foreach (raclPrincipals($f) as $label => $principal) {
        $readable = $principal[2];

        foreach (['n' => $readable, '-n' => array_reverse($readable)] as $order => $expected) {
            foreach ([1, 2, 3, 50] as $limit) {
                $seen = [];

                for ($skip = 0; $skip < 12; $skip += $limit) {
                    $body = raclGet($this, $principal, raclUrl($f['app'], $f['collection'], "order={$order}&limit={$limit}&skip={$skip}"));
                    $page = collect($body['data'])->pluck('data.n')->all();

                    expect($body['meta']['total'] ?? null)->toBe(count($readable), "{$label} total, order {$order}, limit {$limit}, skip {$skip}")
                        ->and($page)->toBe(array_slice($expected, $skip, $limit), "{$label} page, order {$order}, limit {$limit}, skip {$skip}");

                    $seen = array_merge($seen, $page);
                }

                expect($seen)->toBe($expected, "{$label} walk, order {$order}, limit {$limit}");
            }
        }
    }
})->group('security');

it('reports zero and an empty page when nothing authorized matches', function (): void {
    $f = racl();
    $ann = raclPrincipals($f)['app user ann'];

    $empty = raclGet($this, $ann, raclUrl($f['app'], $f['collection'], 'where='.urlencode('{"n":{"$gt":100}}').'&limit=2'));
    expect($empty['data'])->toBe([])->and($empty['meta']['total'])->toBe(0);

    // Matches exist -- four of them -- but every one is unreadable for ann.
    $hidden = raclGet($this, $ann, raclUrl($f['app'], $f['collection'], 'where='.urlencode('{"n":{"$in":[1,4,5,9]}}').'&limit=2'));
    expect($hidden['data'])->toBe([])->and($hidden['meta']['total'])->toBe(0);

    $hiddenCursor = raclGet($this, $ann, raclUrl($f['app'], $f['collection'],
        'where='.urlencode('{"n":{"$in":[1,4,5,9]}}').'&order=n&limit=1&cursor='.urlencode(raclSeedCursor(0))));
    expect($hiddenCursor['data'])->toBe([])
        ->and($hiddenCursor['meta']['next_cursor'] ?? null)->toBeNull()
        ->and($hiddenCursor['meta']['prev_cursor'] ?? null)->toBeNull();
})->group('security');

/*
|--------------------------------------------------------------------------
| A. No cursor ever names an unauthorized record
|--------------------------------------------------------------------------
*/

it('builds next and prev cursors from authorized records only', function (): void {
    $f = racl();

    foreach (raclPrincipals($f) as $label => $principal) {
        $readable = $principal[2];
        $readableIds = raclIds($f, $readable);

        foreach (['n' => [0, $readable], '-n' => [100, array_reverse($readable)]] as $order => [$seed, $expected]) {
            foreach ([1, 2, 3] as $limit) {
                $cursor = raclSeedCursor($seed);
                $seen = [];

                for ($guard = 0; $cursor !== null && $guard < 12; $guard++) {
                    $body = raclGet($this, $principal, raclUrl($f['app'], $f['collection'],
                        "order={$order}&limit={$limit}&cursor=".urlencode($cursor)));

                    foreach (['next_cursor', 'prev_cursor'] as $key) {
                        $token = raclDecodeCursor($body['meta'][$key] ?? null);
                        if ($token !== null) {
                            expect(in_array($token['id'], $readableIds, true))->toBeTrue("{$label} {$key} id, order {$order}, limit {$limit}")
                                ->and(in_array($token['value'], $readable, true))->toBeTrue("{$label} {$key} value, order {$order}, limit {$limit}");
                        }
                    }

                    $page = collect($body['data'])->pluck('data.n')->all();
                    expect(count($page))->toBe(min($limit, count($expected) - count($seen)), "{$label} page size, order {$order}, limit {$limit}");
                    $seen = array_merge($seen, $page);
                    $cursor = $body['meta']['next_cursor'] ?? null;
                }

                expect($seen)->toBe($expected, "{$label} cursor walk, order {$order}, limit {$limit}");
            }
        }
    }
})->group('security');

it('treats a forged cursor naming a hidden record as a boundary, never as a grant', function (): void {
    $f = racl();
    $ann = raclPrincipals($f)['app user ann'];

    // A client-supplied token pointing straight at unreadable record 4.
    $forged = base64_encode(json_encode(['id' => $f['ids'][4], 'field' => 'n', 'value' => 4]));
    $body = raclGet($this, $ann, raclUrl($f['app'], $f['collection'], 'order=n&limit=2&cursor='.urlencode($forged)));

    expect(collect($body['data'])->pluck('data.n')->all())->toBe([6, 7]);

    foreach (['next_cursor', 'prev_cursor'] as $key) {
        $token = raclDecodeCursor($body['meta'][$key] ?? null);
        expect($token === null || in_array($token['id'], raclIds($f, [2, 3, 6, 7, 8]), true))->toBeTrue($key);
    }
})->group('security');

it('never confuses a dashboard user id with the same app user id', function (): void {
    $f = racl();

    $member = raclGet($this, raclPrincipals($f)['dashboard member role'], raclUrl($f['app'], $f['collection'], 'order=n&limit=50'));
    $ann = raclGet($this, raclPrincipals($f)['app user ann'], raclUrl($f['app'], $f['collection'], 'order=n&limit=50'));

    expect($f['member']->id)->toBe($f['ann']->id)
        ->and(collect($member['data'])->pluck('data.n')->all())->toBe([2, 5, 7, 9])
        ->and(collect($ann['data'])->pluck('data.n')->all())->toBe([2, 3, 6, 7, 8]);
})->group('security');

it('keeps every listing inside the requested application', function (): void {
    $a = racl();
    $b = racl();

    // An app B session cannot list app A, and app B's listing holds only app B's rows.
    $crossApp = $this->withHeaders(raclSession($b['app'], $b['bob']))->getJson(raclUrl($a['app'], $a['collection']));
    expect($crossApp->status())->toBeIn([401, 403, 404])
        ->and($crossApp->getContent())->not->toContain('"title"');

    $body = raclGet($this, raclPrincipals($b)['master key'], raclUrl($b['app'], $b['collection'], 'limit=50'));
    expect(collect($body['data'])->pluck('id')->sort()->values()->all())->toBe(collect($b['ids'])->sort()->values()->all())
        ->and($body['meta']['total'])->toBe(9);
})->group('security');

it('refuses an unauthenticated listing', function (): void {
    $f = racl();

    $response = $this->getJson(raclUrl($f['app'], $f['collection']));

    expect($response->status())->toBeIn([401, 403, 404])
        ->and($response->getContent())->not->toContain('"title"');
})->group('security');

/*
|--------------------------------------------------------------------------
| D. The query cache cannot carry one principal's result, or a revoked grant
|--------------------------------------------------------------------------
*/

it('isolates cached listings between principals and honours revocation', function (): void {
    $f = racl();
    $ann = raclPrincipals($f)['app user ann'];
    $bob = raclPrincipals($f)['app user bob'];
    $member = raclPrincipals($f)['dashboard member role'];
    $owner = raclPrincipals($f)['app owner'];
    $url = raclUrl($f['app'], $f['collection'], 'order=n&limit=50');
    $ns = fn (array $body) => collect($body['data'])->pluck('data.n')->all();

    // 1-2. ann warms the cache; bob runs the identical query and gets bob's answer.
    expect($ns(raclGet($this, $ann, $url)))->toBe([2, 3, 6, 7, 8])
        ->and($ns(raclGet($this, $bob, $url)))->toBe([1, 2, 7, 8]);

    // 7. an admin and an ordinary user, identical query, in both orders.
    expect($ns(raclGet($this, $owner, $url)))->toBe(range(1, 9))
        ->and($ns(raclGet($this, $ann, $url)))->toBe([2, 3, 6, 7, 8]);

    // 3-4 and 6. ann loses record 3 by an ACL change that fires no RecordUpdated event,
    // which is the write the tag flush never hears about.
    Record::query()->whereKey($f['ids'][3])->first()->update(['acl' => ['read' => ['app_users' => [$f['bob']->id]]]]);

    $after = raclGet($this, $ann, $url);
    expect($ns($after))->toBe([2, 6, 7, 8])->and($after['meta']['total'])->toBe(4)
        ->and($ns(raclGet($this, $bob, $url)))->toBe([1, 2, 3, 7, 8]);

    // 5. the member's role changes from "member" to "viewer": record 5 is no longer theirs.
    expect($ns(raclGet($this, $member, $url)))->toBe([2, 5, 7, 9]);
    $f['app']->users()->updateExistingPivot($f['member']->id, ['role' => 'viewer']);
    $f['app']->flushPermissionCache();

    expect($ns(raclGet($this, $member, $url)))->toBe([2, 7, 9]);
})->group('security');

/*
|--------------------------------------------------------------------------
| Parity: the database answer equals the model's own answer, record by record
|--------------------------------------------------------------------------
*/

it('agrees with the model ACL on malformed and edge-case ACL shapes', function (): void {
    $f = racl();
    $twin = $f['twin'];

    // Shapes the ACL validator (`nullable|array`) accepts and that each read rule must treat
    // exactly as Record::canPrincipalRead / canUserRead do. Shapes on which those methods
    // throw are covered separately below.
    $shapes = [
        'acl empty list' => [],
        'acl list' => [1, 2],
        'read null' => ['read' => null],
        'read empty' => ['read' => []],
        'read list' => ['read' => [$twin]],
        'public string true' => ['read' => ['public' => 'true']],
        'public one' => ['read' => ['public' => 1]],
        'app_users object' => ['read' => ['app_users' => ['a' => $twin]]],
        'app_users string id' => ['read' => ['app_users' => [(string) $twin]]],
        'app_users float id' => ['read' => ['app_users' => [$twin + 0.5]]],
        'app_users scalar' => ['read' => ['app_users' => $twin]],
        'dashboard_users string id' => ['read' => ['dashboard_users' => [(string) $twin]]],
        'dashboard_users object' => ['read' => ['dashboard_users' => ['x' => $twin]]],
        'legacy users key' => ['read' => ['users' => [$twin]]],
        'roles true' => ['read' => ['roles' => [true]]],
        'roles false' => ['read' => ['roles' => [false]]],
        'roles object' => ['read' => ['roles' => ['x' => 'member']]],
        'roles case' => ['read' => ['roles' => ['Member']]],
        'roles number' => ['read' => ['roles' => [0, 1]]],
        'roles null' => ['read' => ['roles' => null]],
        'roles nested' => ['read' => ['roles' => [['member']]]],
    ];

    $shapeIds = [];
    foreach ($shapes as $label => $acl) {
        $shapeIds[$label] = Record::factory()->create([
            'app_id' => $f['app']->id,
            'collection_id' => $f['collection']->id,
            'data' => ['n' => 1000, 'shape' => $label],
            'acl' => $acl,
        ])->id;
    }

    $annPrincipal = new PrincipalDTO(type: 'app_user', appId: $f['app']->id, appUserId: $f['ann']->id);
    $oracles = [
        'app user ann' => fn (Record $r) => $r->canPrincipalRead($annPrincipal, $f['app']),
        'dashboard member role' => fn (Record $r) => $r->canUserRead($f['member'], $f['app']),
        'secret rest key' => fn (Record $r) => empty($r->acl) || ! isset($r->acl['read']),
    ];

    foreach ($oracles as $label => $oracle) {
        $expected = Record::query()->whereIn('id', $shapeIds)->get()
            ->filter($oracle)->map(fn (Record $r) => $r->data['shape'])->sort()->values()->all();

        $body = raclGet($this, raclPrincipals($f)[$label], raclUrl($f['app'], $f['collection'],
            'where='.urlencode('{"n":1000}').'&limit=100'));

        expect(collect($body['data'])->pluck('data.shape')->sort()->values()->all())->toBe($expected, $label)
            ->and($body['meta']['total'])->toBe(count($expected), "{$label} total");
    }
})->group('security');

it('grants a numeric role slug only through the same JSON string (D2)', function (): void {
    $f = racl();

    AppRole::query()->updateOrCreate(['app_id' => $f['app']->id, 'slug' => '7'], [
        'name' => 'Seven',
        'is_system' => false,
        'permissions' => [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true],
    ]);
    $seven = User::factory()->create();
    $f['app']->users()->attach($seven->id, ['role' => '7']);

    $shapes = [
        'int' => [7], 'string' => ['7'], 'padded' => ['07'], 'float' => [7.0], 'float string' => ['7.0'],
        'exponent string' => ['0.7e1'], 'true' => [true], 'other' => ['x'], 'eight' => [8], 'eight string' => ['8'],
    ];

    $ids = [];
    foreach ($shapes as $label => $roles) {
        $ids[] = Record::factory()->create([
            'app_id' => $f['app']->id,
            'collection_id' => $f['collection']->id,
            'data' => ['n' => 2000, 'shape' => $label],
            'acl' => ['read' => ['roles' => $roles]],
        ])->id;
    }

    $expected = Record::query()->whereIn('id', $ids)->get()
        ->filter(fn (Record $r) => $r->canUserRead($seven, $f['app']))
        ->map(fn (Record $r) => $r->data['shape'])->sort()->values()->all();

    $body = raclGet($this, [fn ($t) => $t->actingAs($seven, 'sanctum'), []],
        raclUrl($f['app'], $f['collection'], 'where='.urlencode('{"n":2000}').'&limit=100'));

    // PGC-2: up to 1.1 the comparison was loose, so 7, 7.0, "07", "7.0", "0.7e1" and true
    // all granted the slug "7". Now only the string "7" does, in SQL and in the model.
    expect($expected)->toBe(['string'])
        ->and(collect($body['data'])->pluck('data.shape')->sort()->values()->all())->toBe($expected)
        ->and($body['meta']['total'])->toBe(count($expected));
})->group('security');

/*
|--------------------------------------------------------------------------
| The SQL scope against the model rule (F-3)
|--------------------------------------------------------------------------
|
| Until 1.2 this compared the SQL translation with a model-evaluated path forced on the
| same engine. That path is gone: no engine may decide membership by filtering the match
| set in PHP. The SQL answer is held to the model rule itself instead -- the scope's
| allows() on every record as read back from the engine under test -- for rows, totals
| and a whole cursor walk, on every engine the suite runs on.
*/

it('returns exactly the rows the model rule admits, with totals and cursors to match', function (): void {
    $f = racl();
    $twin = $f['twin'];

    // Malformed shapes too, including the ones on which the PHP rules used to throw: the
    // SQL and the model must both exclude them unless another clause grants.
    $shapes = [
        [], [1, 2], ['read' => null], ['read' => []], ['read' => 'x'], ['read' => [$twin]],
        ['read' => ['public' => 'true']], ['read' => ['app_users' => ['a' => $twin]]],
        ['read' => ['app_users' => [(string) $twin]]], ['read' => ['app_users' => $twin]],
        ['read' => ['dashboard_users' => ['x' => $twin]]], ['read' => ['roles' => 'member']],
        ['read' => ['roles' => [true]]], ['read' => ['roles' => ['x' => 'member']]], ['read' => ['roles' => [7, '7']]],
        ['read' => ['roles' => 'member', 'public' => true]],
    ];
    foreach ($shapes as $i => $acl) {
        Record::factory()->create([
            'app_id' => $f['app']->id,
            'collection_id' => $f['collection']->id,
            'data' => ['n' => 100 + $i],
            'acl' => $acl,
        ]);
    }

    AppRole::query()->updateOrCreate(['app_id' => $f['app']->id, 'slug' => '7'], [
        'name' => 'Seven', 'is_system' => false,
        'permissions' => [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true],
    ]);
    $seven = User::factory()->create();
    $f['app']->users()->attach($seven->id, ['role' => '7']);

    $callers = [
        'app user ann' => [null, new PrincipalDTO(type: 'app_user', appId: $f['app']->id, appUserId: $f['ann']->id)],
        'app user without id' => [null, new PrincipalDTO(type: 'app_user', appId: $f['app']->id)],
        'key' => [null, new PrincipalDTO(type: 'key', appId: $f['app']->id)],
        'no principal' => [null, null],
        'dashboard member' => [$f['member'], null],
        'dashboard numeric role' => [$seven, null],
        'owner' => [$f['owner'], null],
    ];

    $builder = app(\App\Support\Query\RecordQueryBuilder::class);
    $stored = Record::query()->where('collection_id', $f['collection']->id)->get();

    foreach ($callers as $label => [$user, $principal]) {
        $scope = \App\Support\Query\RecordReadScope::resolve($user, $f['app'], $principal);
        $readable = $stored->filter(fn (Record $r): bool => $scope->allows($r))->sortBy('id');

        foreach (['asc' => $readable, 'desc' => $readable->reverse()] as $direction => $ordered) {
            $expected = $ordered->pluck('id')->values()->all();

            foreach ([[2, 0], [2, 2], [100, 0]] as [$limit, $skip]) {
                $dto = new \App\Support\Query\QueryDTO(orders: [['field' => 'id', 'direction' => $direction]], limit: $limit, skip: $skip);
                $result = $builder->execute($f['collection'], $dto, $scope);

                expect($result['items']->pluck('id')->all())->toBe(array_slice($expected, $skip, $limit), "{$label} {$direction} limit {$limit} skip {$skip}")
                    ->and($result['total'])->toBe(count($expected), "{$label} {$direction} total");
            }

            // Ordered by id, which every engine sorts the same way; the walk starts at the
            // first page and follows next_cursor to the end.
            $cursor = null;
            $walked = [];

            for ($guard = 0; ($guard === 0 || $cursor !== null) && $guard < 20; $guard++) {
                $dto = new \App\Support\Query\QueryDTO(orders: [['field' => 'id', 'direction' => $direction]], limit: 3, cursor: $cursor);
                $result = $builder->execute($f['collection'], $dto, $scope);

                foreach (['next_cursor', 'prev_cursor'] as $key) {
                    $token = raclDecodeCursor($result[$key] ?? null);
                    expect($token === null || in_array($token['id'], $expected, true))->toBeTrue("{$label} {$direction} {$key}");
                }

                $walked = array_merge($walked, $result['items']->pluck('id')->all());
                $cursor = $result['next_cursor'] ?? null;
            }

            expect($walked)->toBe($expected, "{$label} {$direction} cursor walk");
        }
    }
})->group('security');
