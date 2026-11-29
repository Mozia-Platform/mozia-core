<?php

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordReadScope;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;

/**
 * REL-04 -- a revoked grant is ineffective on the very next request.
 *
 * Record::canUserRead / canUserWrite and App::getUserRoleSlug / getUserRole cached their
 * answers with Cache::memo()->remember(..., 60|300, ...). The comments called that a
 * per-request cache, but MemoizedStore writes through to the default store, so every
 * decision outlived its request by up to a minute (five for a role's permissions), and
 * nothing invalidated it: Record::flushAclCache() is empty, and role-membership writes
 * never call App::flushPermissionCache(). A revoked user kept reading -- and writing --
 * until the TTL ran out, and the decision key carried no application.
 *
 * The test cache store is `array`, which lives for the whole test exactly as a shared
 * store lives across production requests; only the scoped (per-request) instances are
 * reset between the requests below.
 *
 * One numeric id is shared by a dashboard user and an app user ($twin), as in REL-03.
 */
function rrv(): array
{
    $twin = 8_000_000 + random_int(0, 999_999);

    config(['mozia.rate_limit.sdk_requests_per_minute' => 100_000]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    $read = [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true];
    foreach (['member' => $read + [Permission::RecordsUpdate->value => true], 'viewer' => $read] as $slug => $permissions) {
        AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
            'name' => ucfirst($slug),
            'is_system' => false,
            'permissions' => $permissions,
        ]);
    }

    $dash = User::factory()->create(['id' => $twin]);
    $app->users()->attach($dash->id, ['role' => 'member']);
    $ann = AppUser::factory()->create(['id' => $twin, 'app_id' => $app->id, 'name' => 'Ann']);

    $layout = [
        'direct' => ['read' => ['dashboard_users' => [$twin]], 'write' => ['dashboard_users' => [$twin]]],
        'role' => ['read' => ['roles' => ['member']]],
        'public' => ['read' => ['public' => true]],
        'ann' => ['read' => ['app_users' => [$twin]]],
        'hidden' => ['read' => ['public' => false]],
    ];

    $records = [];
    $n = 0;
    foreach ($layout as $name => $acl) {
        $records[$name] = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['n' => ++$n, 'name' => $name],
            'acl' => $acl,
        ]);
    }

    return compact('app', 'collection', 'owner', 'dash', 'ann', 'records', 'twin');
}

function rrvUrl(array $f, ?string $record = null, string $query = ''): string
{
    $url = "/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records";
    $url .= $record === null ? '' : '/'.$f['records'][$record]->id;

    return $url.($query === '' ? '' : "?{$query}");
}

/**
 * One request as exactly one caller: a User (sanctum) or a header set. Per-request state --
 * guards, headers, scoped instances such as the memo store -- is reset; the cache store is
 * not, because in production it is shared between requests.
 */
function rrvCall($test, User|array $as, string $method, string $url, array $body = []): \Illuminate\Testing\TestResponse
{
    $test->flushHeaders();
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    $test = $as instanceof User ? $test->actingAs($as, 'sanctum') : $test->withHeaders($as);

    return $test->json($method, $url, $body);
}

/** @return array<int, string> */
function rrvNames($response): array
{
    return collect($response->assertOk()->json('data'))->pluck('data.name')->sort()->values()->all();
}

/**
 * A refused read: 404 where the route hides record ids (app users), 403 where the dashboard
 * policy answers. Either way no record data comes back.
 */
function rrvDenied($response): void
{
    expect($response->status())->toBeIn([403, 404])
        ->and($response->getContent())->not->toContain('"name"');
}

/** The owner rewrites one record's ACL through the API, as an administrator would. */
function rrvSetAcl($test, array $f, string $record, ?array $acl): void
{
    rrvCall($test, $f['owner'], 'PUT', rrvUrl($f, $record), ['acl' => $acl])->assertOk();
}

function rrvSession(array $f): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $f['app']->id,
        'app_user_id' => $f['ann']->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/** A scope whose SQL admits everything: forces the SQL/model disagreement path. */
class RrvAdmitAllScope extends RecordReadScope
{
    public function apply(\Illuminate\Database\Eloquent\Builder $builder): void {}
}

/** The listing through a forced scope class, then the model filter, as the controller runs it. */
function rrvServiceList(array $f, string $scopeClass, QueryDTO $dto): array
{
    app()->forgetScopedInstances();
    $service = app(RecordService::class);
    $app = App::query()->find($f['app']->id);
    $user = User::query()->find($f['dash']->id);

    $result = $service->query($f['collection'], $dto, $scopeClass::resolve($user, $app));

    return $service->filterByAcl($result, $user, $app);
}

/*
|--------------------------------------------------------------------------
| Direct grants
|--------------------------------------------------------------------------
*/

it('denies a single-record read on the next request after a direct read grant is revoked', function (): void {
    $f = rrv();

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'direct'))->assertOk();

    rrvSetAcl($this, $f, 'direct', ['read' => ['dashboard_users' => []], 'write' => ['dashboard_users' => [$f['twin']]]]);

    rrvDenied(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'direct')));
})->group('security');

it('denies a write on the next request after a direct write grant is revoked', function (): void {
    $f = rrv();

    rrvCall($this, $f['dash'], 'PUT', rrvUrl($f, 'direct'), ['data' => ['n' => 1, 'name' => 'direct', 'v' => 1]])->assertOk();

    rrvSetAcl($this, $f, 'direct', ['read' => ['dashboard_users' => [$f['twin']]], 'write' => ['dashboard_users' => []]]);

    $denied = rrvCall($this, $f['dash'], 'PUT', rrvUrl($f, 'direct'), ['data' => ['n' => 1, 'name' => 'direct', 'v' => 2]]);
    expect($denied->status())->toBeIn([403, 404]);
    expect(Record::query()->find($f['records']['direct']->id)->data['v'])->toBe(1);
})->group('security');

/**
 * The names the model rule admits for the dashboard user, judged on each record as read
 * back from the engine: the reference the SQL scope is held to (F-3; there is no longer a
 * model-evaluated listing path to compare with).
 *
 * @return array<int, string>
 */
function rrvOracleNames(array $f): array
{
    $app = App::query()->find($f['app']->id);
    $scope = RecordReadScope::resolve(User::query()->find($f['dash']->id), $app);

    return Record::query()->where('collection_id', $f['collection']->id)->get()
        ->filter(fn (Record $r): bool => $scope->allows($r))
        ->map(fn (Record $r): string => $r->data['name'])->sort()->values()->all();
}

it('drops a revoked record from the SQL-scoped listing on the next request, as the model rule does', function (): void {
    $f = rrv();
    $dto = new QueryDTO(orders: [['field' => 'n', 'direction' => 'asc']], limit: 50);
    $names = fn (array $r) => $r['items']->map(fn (Record $r) => $r->data['name'])->sort()->values()->all();

    $before = rrvServiceList($f, RecordReadScope::class, $dto);
    expect($names($before))->toBe(['direct', 'public', 'role'])
        ->and($names($before))->toBe(rrvOracleNames($f))
        ->and($before['total'])->toBe(3);

    rrvSetAcl($this, $f, 'direct', ['read' => ['dashboard_users' => []]]);

    $after = rrvServiceList($f, RecordReadScope::class, $dto);
    expect($names($after))->toBe(['public', 'role'])
        ->and($names($after))->toBe(rrvOracleNames($f))
        ->and($after['total'])->toBe(2);
})->group('security');

it('admits a newly granted record on the next request, with intact metadata', function (): void {
    $f = rrv();
    $url = rrvUrl($f, null, 'order=n&limit=2&cursor='.urlencode(base64_encode(json_encode(['id' => 0, 'field' => 'n', 'value' => 0]))));

    // A denied read first, so a denial is what any decision cache would now hold.
    rrvDenied(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'hidden')));

    rrvSetAcl($this, $f, 'hidden', ['read' => ['dashboard_users' => [$f['twin']]]]);

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'hidden'))->assertOk();

    // n: direct 1, role 2, public 3, hidden 5. The SQL scope admits `hidden`; a stale
    // model decision would drop it, short the page and withhold both cursors.
    $page = rrvCall($this, $f['dash'], 'GET', $url)->assertOk()->json();
    expect(collect($page['data'])->pluck('data.name')->all())->toBe(['direct', 'role'])
        ->and($page['meta']['total'])->toBe(4)
        ->and($page['meta']['next_cursor'])->not->toBeNull();
})->group('security');

/*
|--------------------------------------------------------------------------
| Roles: membership, the role's own permissions, and role grants in a record ACL
|--------------------------------------------------------------------------
*/

it('stops a role grant on the next request after the user changes role', function (): void {
    $f = rrv();

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'role'))->assertOk();
    expect(rrvNames(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))))->toBe(['direct', 'public', 'role']);

    // No flushPermissionCache(): nothing on this write path calls it.
    $f['app']->users()->updateExistingPivot($f['dash']->id, ['role' => 'viewer']);

    rrvDenied(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'role')));
    expect(rrvNames(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))))->toBe(['direct', 'public']);
})->group('security');

it('stops every record read on the next request after the user leaves the app', function (): void {
    $f = rrv();

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))->assertOk();
    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'public'))->assertOk();

    $f['app']->users()->detach($f['dash']->id);

    expect(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))->status())->toBeIn([403, 404]);
    expect(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'public'))->status())->toBeIn([403, 404]);
})->group('security');

it('stops record reads on the next request after the role loses records.read', function (): void {
    $f = rrv();

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))->assertOk();
    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'public'))->assertOk();

    AppRole::query()->where('app_id', $f['app']->id)->where('slug', 'member')->first()
        ->update(['permissions' => [Permission::CollectionsRead->value => true]]);

    expect(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))->status())->toBeIn([403, 404]);
    expect(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'public'))->status())->toBeIn([403, 404]);
})->group('security');

it('stops a role grant on the next request after the record ACL drops the role', function (): void {
    $f = rrv();

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'role'))->assertOk();

    rrvSetAcl($this, $f, 'role', ['read' => ['roles' => ['viewer']]]);

    rrvDenied(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'role')));
    expect(rrvNames(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))))->toBe(['direct', 'public']);
})->group('security');

/*
|--------------------------------------------------------------------------
| Public to restricted, for every principal kind
|--------------------------------------------------------------------------
*/

it('hides a record that turns from public to restricted from every principal on the next request', function (): void {
    $f = rrv();
    $session = rrvSession($f);
    $key = ['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $f['app']->id])->rawKey];

    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'public'))->assertOk();
    rrvCall($this, $session, 'GET', rrvUrl($f, 'public'))->assertOk();

    rrvSetAcl($this, $f, 'public', ['read' => ['public' => false]]);

    rrvDenied(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'public')));
    rrvDenied(rrvCall($this, $session, 'GET', rrvUrl($f, 'public')));
    expect(rrvNames(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, null, 'limit=50'))))->toBe(['direct', 'role'])
        ->and(rrvNames(rrvCall($this, $session, 'GET', rrvUrl($f, null, 'limit=50'))))->toBe(['ann'])
        ->and(rrvNames(rrvCall($this, $key, 'GET', rrvUrl($f, null, 'limit=50'))))->toBe([]);
})->group('security');

/*
|--------------------------------------------------------------------------
| Isolation of a decision between applications and id spaces
|--------------------------------------------------------------------------
*/

it('never answers one application\'s read decision from another\'s', function (): void {
    $f = rrv();
    $record = Record::query()->find($f['records']['hidden']->id);

    // The same user owns a second app. resolveReadAccess() admits an app's owner, so the
    // decision under that app is "yes" -- and must not be reused under the record's own app.
    $other = App::factory()->create(['owner_id' => $f['dash']->id]);

    expect($record->canUserRead($f['dash'], $other))->toBeTrue()
        ->and($record->canUserRead($f['dash'], $f['app']))->toBeFalse()
        ->and($record->canUserRead($f['dash']))->toBeFalse();
})->group('security');

it('keeps the dashboard and app-user id spaces apart across a revocation', function (): void {
    $f = rrv();
    $session = rrvSession($f);

    rrvCall($this, $session, 'GET', rrvUrl($f, 'ann'))->assertOk();
    rrvDenied(rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'ann')));
    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'direct'))->assertOk();
    rrvDenied(rrvCall($this, $session, 'GET', rrvUrl($f, 'direct')));

    rrvSetAcl($this, $f, 'ann', ['read' => ['dashboard_users' => [$f['twin']]]]);

    rrvDenied(rrvCall($this, $session, 'GET', rrvUrl($f, 'ann')));
    rrvCall($this, $f['dash'], 'GET', rrvUrl($f, 'ann'))->assertOk();
})->group('security');

/*
|--------------------------------------------------------------------------
| The SQL scope and the model filter disagree: fail closed, metadata included
|--------------------------------------------------------------------------
*/

it('withholds total and both cursors when the model refuses a row the query admitted', function (): void {
    $f = rrv();

    // A scope that admits every row. Sorted by n descending, the one-row window holds
    // `hidden` (5), which the model refuses. The query counted 5 rows; the dashboard user
    // may read 3. "The query's count minus what this page dropped" answers 4 -- one more
    // than the caller may read, and a count of a record they cannot see.
    $dto = new QueryDTO(orders: [['field' => 'n', 'direction' => 'desc']], limit: 1,
        cursor: base64_encode(json_encode(['id' => 0, 'field' => 'n', 'value' => 100])));

    $result = rrvServiceList($f, RrvAdmitAllScope::class, $dto);

    expect($result['items']->all())->toBe([])
        ->and($result['total'] ?? null)->toBeNull()
        ->and($result['next_cursor'] ?? null)->toBeNull()
        ->and($result['prev_cursor'] ?? null)->toBeNull();

    // Only rows inside the window can expose a disagreement. Rows outside it are counted on
    // the SQL scope's word alone, which is why that scope is held to the model by the
    // REL-03 parity and mutation tests rather than by this filter.
})->group('security');
