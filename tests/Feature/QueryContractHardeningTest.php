<?php

use App\Enums\Permission;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Query\QueryDTO;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * REL-04C -- the query API's input contract, and authorization that does not outlive a job.
 *
 *   Cursors   A token that cannot name a position in THIS query used to be ignored, and
 *             the request quietly answered page one (REL-04B made the malformed shapes
 *             that answered 500 do the same). A client that changed `order` mid-walk and
 *             kept its token looped on page one with no error. Now: 422, VALIDATION_ERROR,
 *             under `errors.cursor`, with one of two fixed messages.
 *   $regex    Against id / created_at / updated_at the builder emitted `col REGEXP ?`,
 *             which is not PostgreSQL syntax (42601) and answered 500. The contract
 *             (C7.2) says a regex on a non-text column is rejected by validation.
 *   Fields    The field gate refused a hidden field and anything beneath it, but not a
 *             PARENT of a hidden field: ordering by `profile` while `profile.ssn` is hidden
 *             sorted by the whole object and put that object -- ssn included -- into the
 *             base64 next_cursor, although the body redacted it.
 *   Jobs      Role and permission lookups are memoized on the App instance since REL-04;
 *             a queue worker runs many jobs in one process, so the memo must not carry a
 *             revoked grant from one job into the next.
 */
function qch(): array
{
    config(['mozia.rate_limit.sdk_requests_per_minute' => 100_000]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['read' => true],
    ]);

    $ann = AppUser::factory()->create(['app_id' => $app->id]);

    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $ann->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    $records = [];
    foreach ([3, 1, 4, 1, 5] as $i => $n) {
        $records[] = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['n' => $n, 'title' => "t{$i}"],
            'acl' => ['read' => ['public' => true]],
        ]);
    }

    return [
        'app' => $app,
        'collection' => $collection,
        'owner' => $owner,
        'ann' => $ann,
        'session' => ['X-Mozia-Session-Token' => $raw],
        'records' => $records,
    ];
}

function qchGet($test, array $f, string $query)
{
    $test->flushHeaders();
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return $test->withHeaders($f['session'])
        ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?{$query}");
}

function qchToken(array $payload): string
{
    return base64_encode(json_encode($payload));
}

/** The stable validation shape, with no record data and no SQL in the body. */
function qchRejected($response, string $key, ?string $message = null): void
{
    $response->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect($response->json("errors.{$key}"))->toBeArray()->not->toBeEmpty()
        ->and($response->json())->not->toHaveKey('data')
        ->and($response->getContent())->not->toContain('SQLSTATE')
        ->and($response->getContent())->not->toContain('select ');

    if ($message !== null) {
        expect($response->json("errors.{$key}.0"))->toBe($message);
    }
}

/*
|--------------------------------------------------------------------------
| Cursors
|--------------------------------------------------------------------------
*/

it('rejects a cursor that is not a cursor token with a stable 422', function (): void {
    $f = qch();

    $cases = [
        'not base64' => '%%%not-base64',
        'not json' => base64_encode('not json'),
        'json scalar' => base64_encode('42'),
        'no id' => qchToken(['field' => 'n', 'value' => 1]),
        'no value' => qchToken(['id' => 1, 'field' => 'n']),
        'array id' => qchToken(['id' => [1], 'field' => 'n', 'value' => 1]),
        'string id' => qchToken(['id' => 'abc', 'field' => 'n', 'value' => 1]),
        'float id' => qchToken(['id' => 1.5, 'field' => 'n', 'value' => 1]),
        'array value' => qchToken(['id' => 1, 'field' => 'n', 'value' => [1, 2]]),
        'object value' => qchToken(['id' => 1, 'field' => 'n', 'value' => ['a' => 1]]),
        'array field' => qchToken(['id' => 1, 'field' => ['n'], 'value' => 1]),
    ];

    foreach ($cases as $label => $cursor) {
        qchRejected(qchGet($this, $f, 'order=n&limit=2&cursor='.urlencode($cursor)), 'cursor', 'The cursor is not a valid cursor token.');
    }
})->group('query-contract');

it('rejects a cursor that cannot be a position in this query', function (): void {
    $f = qch();
    $mismatch = 'The cursor does not match the order of this query.';

    $cases = [
        'order field changed' => ['order=title', qchToken(['id' => 1, 'field' => 'n', 'value' => 1]), $mismatch],
        'default order, data field token' => ['', qchToken(['id' => 1, 'field' => 'n', 'value' => 1]), $mismatch],
        'legacy created_at token on a data order' => ['order=n', qchToken(['id' => 1, 'created_at' => '2026-01-01T00:00:00Z']), $mismatch],
        'unparseable time' => ['', qchToken(['id' => 1, 'field' => 'created_at', 'value' => 'not a time']), 'The cursor is not a valid cursor token.'],
        'non-string time' => ['', qchToken(['id' => 1, 'field' => 'created_at', 'value' => true]), 'The cursor is not a valid cursor token.'],
        'legacy unparseable time' => ['', qchToken(['id' => 1, 'created_at' => 'not a time']), 'The cursor is not a valid cursor token.'],
        'non-integer id order value' => ['order=id', qchToken(['id' => 1, 'field' => 'id', 'value' => 'x']), 'The cursor is not a valid cursor token.'],
    ];

    foreach ($cases as $label => [$order, $cursor, $message]) {
        $query = ($order === '' ? '' : "{$order}&").'limit=2&cursor='.urlencode($cursor);
        qchRejected(qchGet($this, $f, $query), 'cursor', $message);
    }
})->group('query-contract');

it('rejects a real cursor reused after the order changed, instead of restarting at page one', function (): void {
    $f = qch();

    $page1 = qchGet($this, $f, 'order=n&limit=2')->assertOk()->json();
    $token = $page1['meta']['next_cursor'];

    qchGet($this, $f, 'order=n&limit=2&cursor='.urlencode($token))->assertOk();
    qchRejected(qchGet($this, $f, 'order=title&limit=2&cursor='.urlencode($token)), 'cursor', 'The cursor does not match the order of this query.');
    qchRejected(qchGet($this, $f, 'limit=2&cursor='.urlencode($token)), 'cursor', 'The cursor does not match the order of this query.');
})->group('query-contract');

it('rejects an unknown cursorDirection', function (): void {
    $f = qch();
    $token = qchGet($this, $f, 'order=n&limit=2')->assertOk()->json('meta.next_cursor');

    foreach (['cursorDirection=sideways', 'cursor_direction=next', 'cursorDirection=BEFORE'] as $direction) {
        qchRejected(qchGet($this, $f, "order=n&limit=2&{$direction}&cursor=".urlencode($token)), 'cursorDirection');
    }

    // An empty parameter is an absent one -- the default, `after` -- exactly as `cursor=`
    // is no cursor: the framework turns empty query strings into null.
    qchGet($this, $f, 'order=n&limit=2&cursorDirection=&cursor='.urlencode($token))->assertOk();
})->group('query-contract');

it('keeps accepting every cursor shape the API has issued', function (): void {
    $f = qch();
    $first = $f['records'][0];

    // Current tokens, every order field kind, both directions.
    foreach (['', 'n', '-n', 'createdAt', '-updatedAt', 'id', '-id'] as $order) {
        $base = ($order === '' ? '' : "order={$order}&").'limit=2';
        $page1 = qchGet($this, $f, $base)->assertOk()->json();

        $page2 = qchGet($this, $f, "{$base}&cursor=".urlencode($page1['meta']['next_cursor']))->assertOk()->json();
        qchGet($this, $f, "{$base}&cursorDirection=before&cursor=".urlencode($page2['meta']['prev_cursor']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $page1['data'][0]['id']);
    }

    // The legacy {id, created_at} shape on the default order.
    qchGet($this, $f, 'limit=2&cursor='.urlencode(qchToken(['id' => $first->id, 'created_at' => $first->created_at->toISOString()])))->assertOk();

    // A position token with a null value (the missing group) and a numeric-string id.
    qchGet($this, $f, 'order=n&limit=2&cursor='.urlencode(qchToken(['id' => 0, 'field' => 'n', 'value' => null])))->assertOk();
    qchGet($this, $f, 'order=n&limit=2&cursor='.urlencode(qchToken(['id' => '7', 'field' => 'n', 'value' => 1])))->assertOk();

    // An empty cursor parameter is no cursor at all: the first page.
    qchGet($this, $f, 'order=n&limit=2&cursor=')->assertOk()->assertJsonPath('meta.prev_cursor', null);
})->group('query-contract');

/*
|--------------------------------------------------------------------------
| $regex
|--------------------------------------------------------------------------
*/

it('rejects $regex on a table column before the query runs', function (): void {
    $f = qch();

    foreach (['id', 'created_at', 'createdAt', 'updated_at', 'updatedAt'] as $column) {
        foreach ([
            [$column => ['$regex' => '^1']],
            ['$or' => [['title' => 't1'], [$column => ['$regex' => '1']]]],
            ['$and' => [['title' => 't1'], [$column => ['$regex' => '1']]]],
        ] as $where) {
            qchRejected(qchGet($this, $f, 'where='.urlencode(json_encode($where))), 'where');
        }
    }
})->group('query-contract');

it('still answers $regex on record data fields', function (): void {
    $f = qch();

    $body = qchGet($this, $f, 'where='.urlencode(json_encode(['title' => ['$regex' => '^t[12]$']])).'&order=title')->assertOk()->json();

    expect(collect($body['data'])->pluck('data.title')->all())->toBe(['t1', 't2'])
        ->and($body['meta']['total'])->toBe(2);
})->group('query-contract');

/*
|--------------------------------------------------------------------------
| Field-level ACL and cursors
|--------------------------------------------------------------------------
*/

it('never orders by, filters by or encodes into a cursor the parent of a hidden field', function (): void {
    $f = qch();

    foreach (['AAA-111-SECRET', 'ZZZ-999-SECRET'] as $i => $ssn) {
        Record::factory()->create([
            'app_id' => $f['app']->id,
            'collection_id' => $f['collection']->id,
            'data' => ['n' => 10 + $i, 'profile' => ['name' => "p{$i}", 'ssn' => $ssn]],
            'acl' => [
                'read' => ['public' => true],
                'field_access' => ['hidden_fields' => ['app_users' => [(string) $f['ann']->id => ['profile.ssn']]]],
            ],
        ]);
    }

    $seed = qchToken(['id' => 0, 'field' => 'profile', 'value' => '']);

    foreach ([
        'order=profile&limit=1',
        'order=-profile&limit=1',
        'order=profile&limit=1&cursor='.urlencode($seed),
        'where='.urlencode(json_encode(['profile' => ['$exists' => true]])),
        'where='.urlencode(json_encode(['profile' => ['$regex' => 'SECRET']])),
    ] as $query) {
        $response = qchGet($this, $f, $query);

        // No part of the response may carry the value -- the body, and the base64 tokens.
        $tokens = array_map(
            fn ($c) => is_string($c) ? (string) base64_decode($c, true) : '',
            [$response->json('meta.next_cursor'), $response->json('meta.prev_cursor')],
        );
        expect(str_contains($response->getContent().implode('', $tokens), 'SECRET'))->toBeFalse("{$query}: a hidden value reached the response or a cursor");

        $response->assertStatus(422);
    }

    // The field itself, and fields beside the hidden one, are unaffected.
    qchGet($this, $f, 'order=n&limit=2')->assertOk();
    qchGet($this, $f, 'order=profile.ssn&limit=1')->assertStatus(422);
    qchGet($this, $f, 'order=profile.name&limit=2')->assertOk();
})->group('query-contract', 'security');

it('does not let a realtime filter on the parent of a hidden field act as an oracle', function (): void {
    enableRealtimeTransport();
    Event::fake([RealtimeRecordEvent::class]);

    $f = qch();
    $profile = ['name' => 'p0', 'ssn' => 'AAA-111-SECRET'];
    $record = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'data' => ['n' => 10, 'profile' => $profile],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => ['hidden_fields' => ['app_users' => [(string) $f['ann']->id => ['profile.ssn']]]],
        ],
    ]);

    // A subscriber guessing the hidden value through the parent object: an event arriving
    // would confirm the guess.
    $session = AppSession::query()->where('app_user_id', $f['ann']->id)->firstOrFail();
    app(RealtimeSubscriptionManager::class)->subscribe(new RealtimeSubscription(
        id: 'sub-guess',
        appId: $f['app']->id,
        collectionId: $f['collection']->id,
        connectionId: 'conn-guess',
        channelToken: str_repeat('b', 40),
        queryDto: new QueryDTO(conditions: [['field' => 'profile', 'operator' => \App\Support\Query\Operators::Eq, 'value' => $profile]]),
        credential: new RealtimeCredentialReference(RealtimeCredentialReference::APP_SESSION, $session->id),
        createdAt: now()->toISOString(),
    ));

    qchRunJob($f, $record, 1);

    expect(qchDeliveries())->toBe(0);
})->group('query-contract', 'security');

/*
|--------------------------------------------------------------------------
| Authorization does not outlive a job
|--------------------------------------------------------------------------
*/

function qchDeliveries(): int
{
    return count(Event::dispatched(RealtimeRecordEvent::class));
}

function qchRunJob(array $f, Record $record, int $tick): void
{
    app()->forgetScopedInstances();

    app()->call([
        new BroadcastRealtimeEventJob($f['app']->id, $f['collection']->id, 'record.created', [
            'id' => $record->id,
            'collection_id' => $f['collection']->id,
            'data' => $record->data ?? [],
            'acl' => $record->acl,
            'created_at' => $record->created_at?->toISOString(),
            // A distinct timestamp per run, so the job's de-duplication does not swallow it.
            'updated_at' => now()->addSeconds($tick)->toISOString(),
        ]),
        'handle',
    ]);
}

it('re-reads role membership and permissions for every realtime job in one worker process', function (): void {
    enableRealtimeTransport();
    Event::fake([RealtimeRecordEvent::class]);

    $f = qch();
    AppRole::query()->updateOrCreate(['app_id' => $f['app']->id, 'slug' => 'member'], [
        'name' => 'Member',
        'is_system' => false,
        'permissions' => [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true],
    ]);
    $member = User::factory()->create();
    $f['app']->users()->attach($member->id, ['role' => 'member']);

    $roleRecord = Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'data' => ['n' => 100],
        'acl' => ['read' => ['roles' => ['member']]],
    ]);
    $publicRecord = $f['records'][0];

    app(RealtimeSubscriptionManager::class)->subscribe(new RealtimeSubscription(
        id: 'sub-member',
        appId: $f['app']->id,
        collectionId: $f['collection']->id,
        connectionId: 'conn-member',
        channelToken: str_repeat('a', 40),
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference(RealtimeCredentialReference::DASHBOARD_USER, $member->id),
        createdAt: now()->toISOString(),
    ));

    // Job 1: the role grant delivers.
    qchRunJob($f, $roleRecord, 1);
    expect(qchDeliveries())->toBe(1);

    // Between jobs: the role changes. Job 2 must not deliver the role-granted record.
    $f['app']->users()->updateExistingPivot($member->id, ['role' => 'viewer']);
    qchRunJob($f, $roleRecord, 2);
    expect(qchDeliveries())->toBe(1);

    // Back to member, then the role loses records.read: nothing at all is delivered.
    $f['app']->users()->updateExistingPivot($member->id, ['role' => 'member']);
    qchRunJob($f, $publicRecord, 3);
    expect(qchDeliveries())->toBe(2);

    AppRole::query()->where('app_id', $f['app']->id)->where('slug', 'member')->first()
        ->update(['permissions' => [Permission::CollectionsRead->value => true]]);
    qchRunJob($f, $publicRecord, 4);
    expect(qchDeliveries())->toBe(2);

    // Removed from the app: still nothing.
    $f['app']->users()->detach($member->id);
    qchRunJob($f, $publicRecord, 5);
    expect(qchDeliveries())->toBe(2);
})->group('query-contract', 'security');

it('re-reads role membership on every request that reuses one App model', function (): void {
    $f = qch();
    AppRole::query()->updateOrCreate(['app_id' => $f['app']->id, 'slug' => 'member'], [
        'name' => 'Member',
        'is_system' => false,
        'permissions' => [Permission::CollectionsRead->value => true, Permission::RecordsRead->value => true],
    ]);
    $member = User::factory()->create();
    $f['app']->users()->attach($member->id, ['role' => 'member']);

    // One App instance, as a long-lived caller would hold it: its memo is per instance.
    $app = App::query()->find($f['app']->id);
    expect($app->getUserRoleSlug($member))->toBe('member');

    // Another instance (another request) changes the role. A fresh instance sees it.
    App::query()->find($f['app']->id)->users()->updateExistingPivot($member->id, ['role' => 'viewer']);
    expect(App::query()->find($f['app']->id)->getUserRoleSlug($member))->toBe('viewer');

    // And the HTTP path, which binds a fresh App per request, denies on the next request.
    $url = "/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records";
    app('auth')->forgetGuards();
    $this->actingAs($member, 'sanctum')->getJson($url)->assertOk();

    App::query()->find($f['app']->id)->users()->detach($member->id);
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    expect($this->actingAs($member, 'sanctum')->getJson($url)->status())->toBeIn([403, 404]);
})->group('query-contract', 'security');
