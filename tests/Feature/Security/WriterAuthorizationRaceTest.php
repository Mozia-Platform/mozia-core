<?php

use App\Enums\Permission;
use App\Models\User;
use App\Services\CloudCode\HookExecutor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;

/*
|--------------------------------------------------------------------------
| 5.7 -- the writer's own authorization holds until the write commits (Core 1.1.2)
|--------------------------------------------------------------------------
|
| A record write is authorized before its transaction: for an app user, the collection's
| `create`/`update`/`delete` gate and, on update and delete, the record's `write` ACL; for a
| dashboard member, the record policy, which reads the same ACL. Those rows were read
| unlocked, and nothing looked at them again, so a revoke that committed between the check
| and the write -- the creator rewriting the ACL, the owner closing the gate -- still let
| the write commit.
|
| The write now locks the record FOR UPDATE and, for an app user, its collection FOR SHARE,
| and runs the same decision again on the locked rows. These tests play the revoke from
| HookExecutor's pre-flight, which RecordService runs after the controller's check and
| before (create, delete) or inside (update) the transaction, ahead of the locks, and show:
| - the raced write is refused with the very response the same request gets once the revoke
|   has committed, and nothing is written;
| - a change that leaves the caller authorized refuses nothing;
| - the locks come in the documented order (records, then collections), before the write,
|   and a collection permission change locks its row before it changes it.
| That the locks serialise two real connections is the engine's row locking; it needs two
| connections and is not observable here.
*/

/**
 * Alice created `shared` and lets Carol write it; Carol created `mine`. Both may do
 * everything in `notes`.
 *
 * @return array<string, mixed>
 */
function warFixture(): array
{
    $app = App::factory()->create();

    $notes = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);

    $shared = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $notes->id,
        'created_by' => $alice->id,
        'data' => ['title' => 'shared'],
        'acl' => [
            'read' => ['app_users' => [$alice->id, $carol->id]],
            'write' => ['app_users' => [$alice->id, $carol->id]],
        ],
    ]);
    $mine = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $notes->id,
        'created_by' => $carol->id,
        'data' => ['title' => 'mine'],
        'acl' => ['read' => ['app_users' => [$carol->id]], 'write' => ['app_users' => [$carol->id]]],
    ]);

    return [
        'app' => $app,
        'notes' => $notes,
        'alice' => $alice,
        'carol' => $carol,
        'shared' => $shared,
        'mine' => $mine,
        'headers' => warSession($app, $carol),
    ];
}

function warSession(App $app, AppUser $appUser): array
{
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $rawToken];
}

function warUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * Install one HookExecutor for the whole test whose pre-flight runs `race`, and return it.
 * Set `race` on it (or null) between requests: the route keeps the controller, and with
 * it the RecordService, that the first request resolved.
 */
function warHooks(): HookExecutor
{
    $executor = new class extends HookExecutor
    {
        public ?Closure $race = null;

        public function hasAnyHooks(int $appId, int $collectionId, array $eventTypes): bool
        {
            if ($this->race !== null) {
                ($this->race)();
            }

            return parent::hasAnyHooks($appId, $collectionId, $eventTypes);
        }
    };

    app()->instance(HookExecutor::class, $executor);
    app()->forgetInstance(RecordService::class);

    return $executor;
}

/** What Alice, rewriting the ACL of `shared`, commits: Carol keeps read, loses write. */
function warRevokeCarolWrite(array $f): Closure
{
    return fn () => DB::table('records')->where('id', $f['shared']->id)->update([
        'acl' => json_encode([
            'read' => ['app_users' => [$f['alice']->id, $f['carol']->id]],
            'write' => ['app_users' => [$f['alice']->id]],
        ]),
    ]);
}

/** What the owner, closing one app-user action on `notes`, commits. */
function warCloseGate(array $f, string $action): Closure
{
    $permissions = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];
    $permissions[$action] = false;

    return fn () => DB::table('collections')->where('id', $f['notes']->id)->update([
        'app_user_permissions' => json_encode($permissions),
    ]);
}

/** Carol's write: POST to `notes`, PUT/PATCH/DELETE on $record. */
function warWrite(array $f, string $method, ?Record $record = null): \Illuminate\Testing\TestResponse
{
    $url = $method === 'POST' ? warUrl($f['app'], $f['notes']) : warUrl($f['app'], $f['notes'], $record ?? $f['shared']);
    $body = $method === 'DELETE' ? [] : ['data' => ['title' => 'carol was here']];

    return test()->json($method, $url, $body, $f['headers']);
}

/**
 * Every SQL statement run while $run runs, lowercased, MySQL backticks read as quotes.
 *
 * @return array<int, string>
 */
function warCapture(callable $run): array
{
    $statements = [];
    $listening = true;

    DB::listen(function (QueryExecuted $query) use (&$statements, &$listening): void {
        if ($listening) {
            $statements[] = str_replace('`', '"', strtolower($query->sql));
        }
    });

    $run();
    $listening = false;

    return $statements;
}

/**
 * The row locks taken, in order, as "table:share" or "table:update".
 *
 * @return array<int, string>
 */
function warLocks(array $statements): array
{
    $locks = [];

    foreach ($statements as $sql) {
        $kind = match (true) {
            str_contains($sql, ' for update') => 'update',
            str_contains($sql, ' for share'), str_contains($sql, ' lock in share mode') => 'share',
            default => null,
        };

        if ($kind !== null && preg_match('/ from "?(\w+)"?/', $sql, $table) === 1) {
            $locks[] = "{$table[1]}:{$kind}";
        }
    }

    return $locks;
}

/**
 * $name (a table or column) as this connection's grammar quotes it, lowercased and with
 * backticks as double quotes, exactly as warCapture() normalises the statements.
 */
function warQ(string $name): string
{
    return str_replace('`', '"', strtolower(DB::connection()->getQueryGrammar()->wrap($name)));
}

/** Index of the first statement containing every needle, or null. */
function warFirst(array $statements, string ...$needles): ?int
{
    foreach ($statements as $index => $sql) {
        if (array_filter($needles, fn (string $needle): bool => ! str_contains($sql, $needle)) === []) {
            return $index;
        }
    }

    return null;
}

/** Index of the last row-lock statement, or null. */
function warLastLock(array $statements): ?int
{
    $found = null;

    foreach ($statements as $index => $sql) {
        if (str_contains($sql, ' for update') || str_contains($sql, ' for share') || str_contains($sql, ' lock in share mode')) {
            $found = $index;
        }
    }

    return $found;
}

/*
|--------------------------------------------------------------------------
| App users: a revoke between the check and the write refuses the write
|--------------------------------------------------------------------------
*/

test('an update after the creator took away the write grant is refused as the check refuses it', function (string $method): void {
    $f = warFixture();
    $hooks = warHooks();

    $hooks->race = warRevokeCarolWrite($f);
    $raced = warWrite($f, $method);

    // The same request once the revoke has committed: the controller's own refusal.
    $hooks->race = null;
    $serial = warWrite($f, $method);

    $serial->assertNotFound();
    $raced->assertNotFound();

    expect($raced->getContent())->toBe($serial->getContent())
        ->and($f['shared']->fresh()->data)->toBe(['title' => 'shared']);
})->with(['PUT', 'PATCH']);

test('an update after the collection closed to app-user updates is refused as the check refuses it', function (string $method): void {
    $f = warFixture();
    $hooks = warHooks();

    $hooks->race = warCloseGate($f, 'update');
    $raced = warWrite($f, $method, $f['mine']);

    $hooks->race = null;
    $serial = warWrite($f, $method, $f['mine']);

    $serial->assertNotFound();
    $raced->assertNotFound();

    expect($raced->getContent())->toBe($serial->getContent())
        ->and($f['mine']->fresh()->data)->toBe(['title' => 'mine']);
})->with(['PUT', 'PATCH']);

test('a delete after the creator took away the write grant is refused and the record stays', function (): void {
    $f = warFixture();
    $hooks = warHooks();

    $hooks->race = warRevokeCarolWrite($f);
    $raced = warWrite($f, 'DELETE');

    $hooks->race = null;
    $serial = warWrite($f, 'DELETE');

    $serial->assertNotFound();
    $raced->assertNotFound();

    expect($raced->getContent())->toBe($serial->getContent())
        ->and(Record::query()->find($f['shared']->id))->not->toBeNull();
});

test('a delete after the collection closed to app-user deletes is refused and the record stays', function (): void {
    $f = warFixture();
    $hooks = warHooks();

    $hooks->race = warCloseGate($f, 'delete');
    $raced = warWrite($f, 'DELETE', $f['mine']);

    $hooks->race = null;
    $serial = warWrite($f, 'DELETE', $f['mine']);

    $serial->assertNotFound();
    $raced->assertNotFound();

    expect($raced->getContent())->toBe($serial->getContent())
        ->and(Record::query()->find($f['mine']->id))->not->toBeNull();
});

test('a create after the collection closed to app-user creates is refused and nothing is inserted', function (): void {
    $f = warFixture();
    $hooks = warHooks();

    $hooks->race = warCloseGate($f, 'create');
    $raced = warWrite($f, 'POST');

    $hooks->race = null;
    $serial = warWrite($f, 'POST');

    $serial->assertNotFound();
    $raced->assertNotFound();

    expect($raced->getContent())->toBe($serial->getContent())
        ->and(Record::query()->where('collection_id', $f['notes']->id)->count())->toBe(2);
});

/*
|--------------------------------------------------------------------------
| Positive controls: a change that leaves the caller authorized refuses nothing
|--------------------------------------------------------------------------
*/

test('an ACL rewrite that keeps the caller a writer does not refuse the update', function (string $method): void {
    $f = warFixture();
    $hooks = warHooks();

    // Alice rewrites the ACL and keeps Carol a writer (and drops her as a reader).
    $hooks->race = fn () => DB::table('records')->where('id', $f['shared']->id)->update([
        'acl' => json_encode([
            'read' => ['app_users' => [$f['alice']->id]],
            'write' => ['app_users' => [$f['carol']->id, $f['alice']->id]],
        ]),
    ]);

    warWrite($f, $method)->assertOk();

    expect($f['shared']->fresh()->data)->toBe(['title' => 'carol was here']);
})->with(['PUT', 'PATCH']);

test('closing another action of the collection refuses nothing', function (string $method, string $closed): void {
    $f = warFixture();
    $hooks = warHooks();

    $hooks->race = warCloseGate($f, $closed);
    $response = warWrite($f, $method, $f['mine']);

    $method === 'POST' ? $response->assertCreated() : $response->assertOk();

    match ($method) {
        'POST' => expect(Record::query()->where('collection_id', $f['notes']->id)->count())->toBe(3),
        'DELETE' => expect(Record::query()->find($f['mine']->id))->toBeNull(),
        default => expect($f['mine']->fresh()->data)->toBe(['title' => 'carol was here']),
    };
})->with([
    'create, with read closed' => ['POST', 'read'],
    'update, with delete closed' => ['PUT', 'delete'],
    'delete, with update closed' => ['DELETE', 'update'],
]);

/*
|--------------------------------------------------------------------------
| Dashboard members: the record policy reads the same ACL
|--------------------------------------------------------------------------
*/

/**
 * A dashboard member whose role may read, update and delete records, and a record whose
 * ACL names them as a writer.
 *
 * @return array{0: App, 1: Collection, 2: User, 3: Record}
 */
function warDashboard(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'member'], [
        'name' => 'Member',
        'is_system' => false,
        'permissions' => [
            Permission::CollectionsRead->value => true,
            Permission::RecordsRead->value => true,
            Permission::RecordsUpdate->value => true,
            Permission::RecordsDelete->value => true,
        ],
    ]);

    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'member']);

    $notes = Collection::factory()->create(['app_id' => $app->id, 'name' => 'notes', 'schema' => null]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $notes->id,
        'data' => ['title' => 'shared'],
        'acl' => ['read' => ['dashboard_users' => [$member->id]], 'write' => ['dashboard_users' => [$member->id]]],
    ]);

    return [$app, $notes, $member, $record];
}

test('a dashboard member whose write grant is revoked mid-request is refused as the policy refuses them', function (string $method): void {
    [$app, $notes, $member, $record] = warDashboard();
    $hooks = warHooks();
    $body = $method === 'DELETE' ? [] : ['data' => ['title' => 'member was here']];
    $write = fn () => $this->actingAs($member, 'sanctum')->json($method, warUrl($app, $notes, $record), $body);

    $hooks->race = fn () => DB::table('records')->where('id', $record->id)->update([
        'acl' => json_encode(['read' => ['dashboard_users' => [$member->id]], 'write' => ['dashboard_users' => []]]),
    ]);
    $raced = $write();

    $hooks->race = null;
    $serial = $write();

    $serial->assertForbidden();
    $raced->assertForbidden();

    expect($raced->getContent())->toBe($serial->getContent())
        ->and(Record::query()->find($record->id)?->data)->toBe(['title' => 'shared']);
})->with(['PUT', 'DELETE']);

/*
|--------------------------------------------------------------------------
| Lock order: records ascending, then collections, before the write
|--------------------------------------------------------------------------
*/

test('an app-user update locks its record, then its collection, before it writes', function (string $method): void {
    $f = warFixture();

    $statements = warCapture(fn () => warWrite($f, $method)->assertOk());
    $updatedAt = warFirst($statements, 'update '.warQ('records'));

    expect(warLocks($statements))->toBe(['records:update', 'collections:share'])
        ->and($updatedAt)->not->toBeNull()
        ->and(warLastLock($statements))->toBeLessThan($updatedAt);
})->with(['PUT', 'PATCH']);

test('an app-user delete locks its record, then its collection, before it deletes', function (): void {
    $f = warFixture();

    $statements = warCapture(fn () => warWrite($f, 'DELETE', $f['mine'])->assertOk());
    $deletedAt = warFirst($statements, 'update '.warQ('records'), warQ('deleted_at'));

    expect(warLocks($statements))->toBe(['records:update', 'collections:share'])
        ->and($deletedAt)->not->toBeNull()
        ->and(warLastLock($statements))->toBeLessThan($deletedAt);
});

test('an app-user create locks its collection before the insert', function (): void {
    $f = warFixture();

    $statements = warCapture(fn () => warWrite($f, 'POST')->assertCreated());
    $insertedAt = warFirst($statements, 'insert into '.warQ('records'));

    expect(warLocks($statements))->toBe(['collections:share'])
        ->and($insertedAt)->not->toBeNull()
        ->and(warLastLock($statements))->toBeLessThan($insertedAt);
});

test('a dashboard member locks the record only: their decision does not read the collection row', function (): void {
    [$app, $notes, $member, $record] = warDashboard();

    $statements = warCapture(fn () => $this->actingAs($member, 'sanctum')
        ->putJson(warUrl($app, $notes, $record), ['data' => ['title' => 'member was here']])
        ->assertOk());

    expect(warLocks($statements))->toBe(['records:update']);
});

test('a collection permission change locks the collection row before it changes it', function (): void {
    $f = warFixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);

    $statements = warCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$f['app']->id}/collections/{$f['notes']->id}", [
            'app_user_permissions' => ['create' => true, 'read' => true, 'update' => false, 'delete' => true],
        ])
        ->assertOk());

    $lockedAt = warFirst($statements, 'from '.warQ('collections'), ' for update');
    $updatedAt = warFirst($statements, 'update '.warQ('collections'));

    expect(warLocks($statements))->toContain('collections:update')
        ->and($lockedAt)->not->toBeNull()
        ->and($updatedAt)->not->toBeNull()
        ->and($lockedAt)->toBeLessThan($updatedAt)
        ->and($f['notes']->fresh()->appUserCan('update'))->toBeFalse();
});
