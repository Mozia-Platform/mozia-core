<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\Query\RecordQueryParser;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * DB-COMPAT-SECURITY-01 -- the query-path security invariants, on every supported engine.
 *
 * These invariants are already covered, in far more breadth, by the Phase 0 suites:
 * Data01FieldConfidentialityTest alone holds 31 cases. What those suites do NOT do is run
 * on more than one engine -- the four-engine workflow executes FreshInstall, AppParity and
 * QueryRegression, and the Phase 0 security files are in none of them.
 *
 * That matters because every invariant here is enforced by SQL this workstream has been
 * rewriting. FIX-QUERY-OPERATORS-01 replaced the predicate behind $eq/$ne/$in/$nin,
 * FIX-QUERY-C1 replaced the one behind $exists, C5 changed string comparison on the MySQL
 * family only, and 01b rewrote ordering and the cursor comparator. A scope clause or an
 * ACL filter that survives on PostgreSQL and not on MariaDB would pass every existing
 * security test and still be a cross-tenant leak.
 *
 * So this file deliberately does NOT restate DATA-01's breadth. It takes the smallest set
 * of invariants whose enforcement is database-dependent and runs them on all four engines:
 *
 *   1. collection and app isolation, including the COMPLEMENT operators $ne and $nin
 *   2. record-level ACL filtering, across operators rather than through the model alone
 *   3. hidden-field rejection for where and order, including nested and dotted paths
 *   4. meta.total counting only authorized matches          (C8 covers the base case)
 *   5. ordering and pagination preserving authorized membership
 *   6. no hidden value reaching the caller through cursor data
 *
 * $ne and $nin get particular attention. They return the COMPLEMENT of a match, so a lost
 * scope or ACL clause does not hide the caller's own rows -- it returns everyone else's.
 * That is the failure mode least likely to look like a bug in a passing test.
 */
function qsp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    $member = User::factory()->create();
    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'member'], [
        'name' => 'Member',
        'is_system' => false,
        'permissions' => [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true],
    ]);
    $app->users()->attach($member->id, ['role' => 'member']);

    $appUser = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Ann']);

    return [$app, $collection, $appUser, $member];
}

function qspSession(App $app, AppUser $appUser): array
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

function qspUrl(App $app, Collection $collection): string
{
    return "/api/apps/{$app->id}/collections/{$collection->id}/records";
}

function qspRecord(App $app, Collection $collection, array $data, ?array $acl = null): Record
{
    return Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => $data,
        'acl' => $acl ?? ['read' => ['public' => true]],
    ]);
}

/** @return array<int, int> ids returned by the query layer for this collection */
function qspMatch(Collection $collection, array $where): array
{
    $dto = app(RecordQueryParser::class)->parseFromArray($where);
    $result = app(RecordRepository::class)->query($collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

/*
|--------------------------------------------------------------------------
| 1. Collection and app isolation, including the complement operators
|--------------------------------------------------------------------------
*/

it('keeps every operator inside the calling collection and app', function (): void {
    [$app, $collection] = qsp();

    $otherCollection = Collection::factory()->create(['app_id' => $app->id]);
    qspRecord($app, $otherCollection, ['v' => true]);
    qspRecord($app, $otherCollection, ['v' => 'other']);

    $otherOwner = User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherAppCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    qspRecord($otherApp, $otherAppCollection, ['v' => true]);
    qspRecord($otherApp, $otherAppCollection, ['v' => 'other']);

    $mineTrue = qspRecord($app, $collection, ['v' => true]);
    $mineString = qspRecord($app, $collection, ['v' => 'other']);
    $mine = collect([$mineTrue->id, $mineString->id])->sort()->values()->all();

    // $eq and $in return a match; $ne and $nin return the complement. The complement is
    // the dangerous one: a dropped scope clause there yields the other tenant's rows.
    expect(qspMatch($collection, ['v' => true]))->toBe([$mineTrue->id])
        ->and(qspMatch($collection, ['v' => ['$in' => [true]]]))->toBe([$mineTrue->id])
        ->and(qspMatch($collection, ['v' => ['$ne' => true]]))->toBe([$mineString->id])
        ->and(qspMatch($collection, ['v' => ['$nin' => [true]]]))->toBe([$mineString->id])
        ->and(qspMatch($collection, ['v' => ['$exists' => true]]))->toBe($mine);
});

/*
|--------------------------------------------------------------------------
| 2. Record-level ACL, across operators
|--------------------------------------------------------------------------
*/

it('applies the record ACL to matches and to complements alike', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    $readable = qspRecord($app, $collection, ['v' => 'readable']);
    $hidden = qspRecord($app, $collection, ['v' => 'secret'], ['read' => ['public' => false]]);
    // A third, readable record that the complement MUST return. Without it the two
    // not-toContain assertions below would both pass on an empty result set, and a query
    // that returned nothing at all would look like correct ACL enforcement.
    $otherReadable = qspRecord($app, $collection, ['v' => 'another']);

    // $ne excludes the one match and returns everything else. "Everything else" must not
    // grow to include a record the caller may not read -- C9 proves the ACL through the
    // model, this proves it survives the operator rewrite on each engine.
    $body = $this->withHeaders($headers)
        ->getJson(qspUrl($app, $collection).'?where='.urlencode(json_encode(['v' => ['$ne' => 'readable']])))
        ->assertOk()
        ->json();

    $ids = collect($body['data'] ?? [])->pluck('id')->all();

    expect($ids)->toBe([$otherReadable->id])
        ->and($ids)->not->toContain($hidden->id)
        ->and($ids)->not->toContain($readable->id);

    // And the positive direction still returns what it should.
    $okIds = collect($this->withHeaders($headers)
        ->getJson(qspUrl($app, $collection).'?where='.urlencode(json_encode(['v' => 'readable'])))
        ->assertOk()->json('data') ?? [])->pluck('id')->all();

    expect($okIds)->toBe([$readable->id]);
})->group('security');

/*
|--------------------------------------------------------------------------
| 3. Hidden-field rejection for where and order, including nested paths
|--------------------------------------------------------------------------
*/

it('refuses to filter or order on a hidden field, on every engine', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    qspRecord($app, $collection, ['title' => 'note', 'salary' => 90000], [
        'read' => ['public' => true],
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $appUser->id => ['salary']]]],
    ]);

    $url = qspUrl($app, $collection);

    // DATA-01's gate, re-run per engine: the refusal must be a 422 BEFORE any SQL, not a
    // redaction afterwards, or the row count itself becomes the oracle.
    $this->withHeaders($headers)
        ->getJson($url.'?where='.urlencode(json_encode(['salary' => ['$gt' => 1]])))
        ->assertStatus(422);
    $this->withHeaders($headers)->getJson($url.'?order=-salary')->assertStatus(422);
    $this->withHeaders($headers)->getJson($url.'?order=salary')->assertStatus(422);

    // A visible field in the same collection is unaffected.
    $this->withHeaders($headers)
        ->getJson($url.'?where='.urlencode(json_encode(['title' => 'note'])))
        ->assertOk();
})->group('security');

it('refuses a dotted path into a hidden field', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    qspRecord($app, $collection, ['title' => 'note', 'private' => ['ssn' => '123']], [
        'read' => ['public' => true],
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $appUser->id => ['private']]]],
    ]);

    $url = qspUrl($app, $collection);

    // The nested path is the interesting case for this workstream: C1 and the operator
    // rewrite both build chained JSON paths, so a check applied to the top-level name only
    // would let `private.ssn` through while `private` is refused.
    $this->withHeaders($headers)
        ->getJson($url.'?where='.urlencode(json_encode(['private.ssn' => '123'])))
        ->assertStatus(422);
    $this->withHeaders($headers)->getJson($url.'?order=private.ssn')->assertStatus(422);
})->group('security');

/*
|--------------------------------------------------------------------------
| 4. meta.total counts only authorized matches
|--------------------------------------------------------------------------
*/

it('counts only authorized matching records in meta.total', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    $visible = qspRecord($app, $collection, ['v' => 'keep']);
    qspRecord($app, $collection, ['v' => 'keep'], ['read' => ['public' => false]]);
    qspRecord($app, $collection, ['v' => 'other']);

    // C8 proves meta.total respects the ACL for an unfiltered listing. This adds the
    // filtered case, where the count is computed by a separate aggregate query -- a second
    // place the scope and ACL have to be applied, and a second chance to differ per engine.
    $body = $this->withHeaders($headers)
        ->getJson(qspUrl($app, $collection).'?where='.urlencode(json_encode(['v' => 'keep'])))
        ->assertOk()->json();

    $ids = collect($body['data'] ?? [])->pluck('id')->all();

    expect($ids)->toBe([$visible->id])
        ->and($body['meta']['total'] ?? null)->toBe(1);
})->group('security');

it('excludes unauthorized records from meta.total on an unfiltered listing', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    for ($i = 1; $i <= 5; $i++) {
        qspRecord($app, $collection, ['n' => $i]);
    }
    qspRecord($app, $collection, ['n' => 99], ['read' => ['public' => false]]);

    $body = $this->withHeaders($headers)->getJson(qspUrl($app, $collection))->assertOk()->json();

    // Six records exist, five are readable. DATA-01 names meta.total an inference channel,
    // so a total of 6 would disclose the existence of a record the caller cannot read.
    expect($body['meta']['total'] ?? null)->toBe(5)
        ->and(collect($body['data'] ?? [])->pluck('data.n')->all())->not->toContain(99);

    // meta.total is the number of matching records the caller may read (C8.1), whatever
    // the page size. Until REL-03 it reported the size of the returned page, so this could
    // only be observed without a limit; the record ACL is now applied before the count,
    // so it holds on every page of a limited listing too.
    foreach ([0, 2, 4] as $skip) {
        $page = $this->withHeaders($headers)->getJson(qspUrl($app, $collection)."?limit=2&skip={$skip}")->assertOk()->json();

        expect($page['meta']['total'] ?? null)->toBe(5, "skip {$skip}")
            ->and(collect($page['data'] ?? [])->pluck('data.n')->all())->not->toContain(99);
    }
})->group('security');

/*
|--------------------------------------------------------------------------
| 5 and 6. Ordering, pagination and cursor data
|--------------------------------------------------------------------------
*/

it('preserves authorized membership across an ordered, paginated walk', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    $visible = [];
    foreach ([3, 1, 2] as $n) {
        $visible[] = qspRecord($app, $collection, ['n' => $n, 'title' => "v{$n}"])->id;
    }
    foreach ([4, 5] as $n) {
        qspRecord($app, $collection, ['n' => $n, 'title' => "h{$n}"], ['read' => ['public' => false]]);
    }
    sort($visible);

    // Ordering and pagination were rewritten by FIX-NUMERIC-01b. The membership of an
    // ordered page must still be exactly the authorized set -- asserted as the union over
    // pages against the authorized ids, which is the only check that sees a leak OR a skip.
    $seen = [];
    foreach ([0, 1, 2] as $skip) {
        $ids = collect($this->withHeaders($headers)
            ->getJson(qspUrl($app, $collection)."?order=n&limit=1&skip={$skip}")
            ->assertOk()->json('data') ?? [])->pluck('id')->all();
        $seen = array_merge($seen, $ids);
    }
    sort($seen);

    expect(array_values(array_unique($seen)))->toBe($visible);
})->group('security');

it('never puts a hidden field value into cursor data', function (): void {
    [$app, $collection, $appUser] = qsp();
    $headers = qspSession($app, $appUser);

    foreach (['AAA-SECRET', 'ZZZ-SECRET'] as $secret) {
        qspRecord($app, $collection, ['title' => 'note', 'salary' => $secret], [
            'read' => ['public' => true],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $appUser->id => ['salary']]]],
        ]);
    }

    $seed = base64_encode(json_encode(['id' => 0, 'field' => 'salary', 'value' => '']));

    // base64 is encoding, not protection. The refusal has to come from the field gate, and
    // no part of the response may carry the value -- including an error body.
    $res = $this->withHeaders($headers)
        ->getJson(qspUrl($app, $collection)."?order=salary&limit=1&cursor={$seed}")
        ->assertStatus(422);

    expect($res->getContent())->not->toContain('AAA-SECRET')
        ->and($res->getContent())->not->toContain('ZZZ-SECRET');
})->group('security');
