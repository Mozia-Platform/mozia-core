<?php

use App\Models\User;
use App\Services\CloudCode\HookExecutor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;

/*
|--------------------------------------------------------------------------
| A.6 -- relation checks hold until the write commits (Core 1.1.2)
|--------------------------------------------------------------------------
|
| F6 refuses, for an app user, a relation to a target they cannot read, exactly as a
| missing one. The check ran before the write's transaction, unlocked: a revoke of the
| caller's read access (the target's ACL, or its collection's app-user `read` gate) that
| committed between the check and the write still let the write attach the target.
|
| The write now locks its targets FOR SHARE (records first, ascending id, the written
| record FOR UPDATE in its place) and then their collections FOR SHARE, and re-runs the
| check on the locked rows. These tests show, in one process:
| - the revoke, played between the first check and the write (from HookExecutor's
|   pre-flight, which RecordService runs after the controller's check), is now refused
|   with the very response a missing target gets;
| - the locks are requested, in the documented order, before the insert or update;
| - an update merges onto its row as locked, not onto the copy loaded before;
| - a collection delete locks its records before the collection row.
| That the locks serialise a real concurrent revoke is the engine's row locking; it needs
| two connections and is not observable here.
*/

function a6Session(App $app, AppUser $appUser): array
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

function a6Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * Alice owns `shared`, which Carol may read, and `hidden`, which she may not. Carol owns
 * `mine` and the probe she writes. Ids come from one sequence, in creation order.
 *
 * @return array<string, mixed>
 */
function a6Fixture(): array
{
    $app = App::factory()->create();
    $all = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];

    $conversations = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'conversations',
        'app_user_permissions' => $all,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
    $probes = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'probes',
        'app_user_permissions' => $all,
        'schema' => ['fields' => [
            ['name' => 'label', 'type' => 'string'],
            ['name' => 'conv_ref', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one'],
            ['name' => 'conv_refs', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'many'],
            ['name' => 'count', 'type' => 'integer'],
        ]],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);

    $owned = fn (Collection $collection, AppUser $owner, array $data, array $readers): Record => Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $owner->id,
        'data' => $data,
        'acl' => ['read' => ['app_users' => $readers], 'write' => ['app_users' => [$owner->id]]],
    ]);

    $shared = $owned($conversations, $alice, ['title' => 'shared with carol'], [$alice->id, $carol->id]);
    $mine = $owned($conversations, $carol, ['title' => 'carol'], [$carol->id]);
    $probe = $owned($probes, $carol, ['label' => 'mine'], [$carol->id]);
    $later = $owned($conversations, $alice, ['title' => 'also shared'], [$alice->id, $carol->id]);

    return [
        'app' => $app,
        'conversations' => $conversations,
        'probes' => $probes,
        'alice' => $alice,
        'carol' => $carol,
        'shared' => $shared,
        'mine' => $mine,
        'probe' => $probe,
        'later' => $later,
        'missing' => (int) Record::query()->withTrashed()->max('id') + 1000,
        'headers' => a6Session($app, $carol),
        'aliceHeaders' => a6Session($app, $alice),
    ];
}

/**
 * Run $race from RecordService's hook pre-flight -- after the controller's F6 check and
 * the service's validation, before (create) or inside (update) the write's transaction,
 * ahead of its locks. The one point where a single process can play a concurrent commit.
 */
function a6DuringWrite(?Closure $race): void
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
    $executor->race = $race;

    app()->instance(HookExecutor::class, $executor);
    app()->forgetInstance(RecordService::class);
}

/** What a concurrent revoke of Carol's read grant on $record commits. */
function a6RevokeCarol(array $f, Record $record): Closure
{
    return fn () => DB::table('records')->where('id', $record->id)->update([
        'acl' => json_encode(['read' => ['app_users' => [$f['alice']->id]], 'write' => ['app_users' => [$f['alice']->id]]]),
    ]);
}

/** What a concurrent close of the conversations collection to app-user reads commits. */
function a6CloseReadGate(array $f): Closure
{
    return fn () => DB::table('collections')->where('id', $f['conversations']->id)->update([
        'app_user_permissions' => json_encode(['create' => true, 'read' => false, 'update' => true, 'delete' => true]),
    ]);
}

/**
 * Every SQL statement run while $run runs, lowercased, in order.
 *
 * @return array<int, string>
 */
function a6Capture(callable $run): array
{
    $statements = [];
    $listening = true;

    DB::listen(function (QueryExecuted $query) use (&$statements, &$listening): void {
        if ($listening) {
            $statements[] = strtolower($query->sql);
        }
    });

    $run();
    $listening = false;

    return $statements;
}

/**
 * The row locks taken, in order, as "table:share" or "table:update". Reads both the
 * PostgreSQL and the MySQL/MariaDB spelling of the shared lock.
 *
 * @return array<int, string>
 */
function a6Locks(array $statements): array
{
    $locks = [];

    foreach ($statements as $sql) {
        $kind = match (true) {
            str_contains($sql, ' for update') => 'update',
            str_contains($sql, ' for share'), str_contains($sql, ' lock in share mode') => 'share',
            default => null,
        };

        if ($kind !== null && preg_match('/ from [`"]?(\w+)[`"]?/', $sql, $table) === 1) {
            $locks[] = "{$table[1]}:{$kind}";
        }
    }

    return $locks;
}

/** Index of the last statement containing $needle, or null. */
function a6Last(array $statements, string $needle): ?int
{
    $found = null;

    foreach ($statements as $index => $sql) {
        if (str_contains($sql, $needle)) {
            $found = $index;
        }
    }

    return $found;
}

/** Index of the first statement containing $needle, or null. */
function a6First(array $statements, string $needle): ?int
{
    foreach ($statements as $index => $sql) {
        if (str_contains($sql, $needle)) {
            return $index;
        }
    }

    return null;
}

dataset('a6 writes', ['POST', 'PUT', 'PATCH']);

/** The same write, naming $id, as POST to the collection or PUT/PATCH to the probe. */
function a6Write(array $f, string $method, array $data): \Illuminate\Testing\TestResponse
{
    $url = $method === 'POST' ? a6Url($f['app'], $f['probes']) : a6Url($f['app'], $f['probes'], $f['probe']);

    return test()->json($method, $url, ['data' => $data], $f['headers']);
}

/*
|--------------------------------------------------------------------------
| A revoke between the check and the write is refused as missing
|--------------------------------------------------------------------------
*/

test('a target whose ACL stops granting read before the write is refused exactly like a missing one', function (string $method): void {
    $f = a6Fixture();

    a6DuringWrite(a6RevokeCarol($f, $f['shared']));
    $raced = a6Write($f, $method, ['label' => 'probe', 'conv_ref' => $f['shared']->id]);

    a6DuringWrite(null);
    $missing = a6Write($f, $method, ['label' => 'probe', 'conv_ref' => $f['missing']]);

    $missing->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors', ['data.conv_ref' => ['The conv_ref relation references missing records in conversations.']]);
    $raced->assertStatus(422);

    expect($raced->getContent())->toBe($missing->getContent())
        ->and(Record::query()->where('collection_id', $f['probes']->id)->count())->toBe(1)
        ->and($f['probe']->fresh()->data)->toBe(['label' => 'mine']);
})->with('a6 writes');

test('a target whose collection closes to app-user reads before the write is refused exactly like a missing one', function (string $method): void {
    $f = a6Fixture();

    a6DuringWrite(a6CloseReadGate($f));
    $raced = a6Write($f, $method, ['conv_ref' => $f['shared']->id]);

    a6DuringWrite(null);
    $missing = a6Write($f, $method, ['conv_ref' => $f['missing']]);

    $missing->assertStatus(422);
    $raced->assertStatus(422);

    expect($raced->getContent())->toBe($missing->getContent())
        ->and(Record::query()->where('collection_id', $f['probes']->id)->count())->toBe(1)
        ->and($f['probe']->fresh()->data)->toBe(['label' => 'mine']);
})->with('a6 writes');

test('many mode: one revoked id among readable ones answers like one missing id', function (string $method): void {
    $f = a6Fixture();

    a6DuringWrite(a6RevokeCarol($f, $f['shared']));
    $raced = a6Write($f, $method, ['conv_refs' => [$f['mine']->id, $f['shared']->id, $f['later']->id]]);

    a6DuringWrite(null);
    $missing = a6Write($f, $method, ['conv_refs' => [$f['mine']->id, $f['missing'], $f['later']->id]]);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.conv_refs' => ['The conv_refs relation references missing records in conversations.']]);
    expect($raced->getContent())->toBe($missing->getContent())
        ->and(Record::query()->where('collection_id', $f['probes']->id)->count())->toBe(1)
        ->and($f['probe']->fresh()->data)->toBe(['label' => 'mine']);
})->with('a6 writes');

test('a revoke that leaves the caller a reader, or hits a target the write does not name, changes nothing', function (string $method): void {
    $f = a6Fixture();

    // `shared` is rewritten with Carol still a reader; `later` loses Carol but is not named.
    a6DuringWrite(function () use ($f): void {
        DB::table('records')->where('id', $f['shared']->id)->update([
            'acl' => json_encode(['read' => ['app_users' => [$f['carol']->id]], 'write' => ['app_users' => [$f['alice']->id]]]),
        ]);
        a6RevokeCarol($f, $f['later'])();
    });

    a6Write($f, $method, ['conv_ref' => $f['shared']->id])->assertSuccessful();

    $written = $method === 'POST'
        ? Record::query()->where('collection_id', $f['probes']->id)->latest('id')->first()
        : $f['probe']->fresh();

    expect($written->data['conv_ref'])->toBe($f['shared']->id);
})->with('a6 writes');

test('the dashboard owner is not re-checked for readability', function (): void {
    $f = a6Fixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);

    a6DuringWrite(a6RevokeCarol($f, $f['shared']));

    $statements = a6Capture(fn () => $this->actingAs($owner, 'sanctum')
        ->postJson(a6Url($f['app'], $f['probes']), ['data' => ['conv_ref' => $f['shared']->id]])
        ->assertCreated());

    // No delete rule and no app user: nothing to lock, as before 1.1.2.
    expect(a6Locks($statements))->toBe([]);
});

test('with the readability flag off no readability lock is taken', function (): void {
    config(['mozia.records.relation_require_readable' => false]);
    $f = a6Fixture();

    $statements = a6Capture(fn () => $this->postJson(a6Url($f['app'], $f['probes']), ['data' => ['conv_ref' => $f['shared']->id]], $f['headers'])
        ->assertCreated());

    expect(a6Locks($statements))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Lock order
|--------------------------------------------------------------------------
*/

test('an app-user create locks its targets, then their collection, before the insert', function (): void {
    $f = a6Fixture();

    $statements = a6Capture(fn () => $this->postJson(a6Url($f['app'], $f['probes']), ['data' => [
        'conv_ref' => $f['later']->id,
        'conv_refs' => [$f['later']->id, $f['shared']->id],
    ]], $f['headers'])->assertCreated());

    $lastLock = max(a6Last($statements, ' for share') ?? -1, a6Last($statements, ' lock in share mode') ?? -1);
    $insertedAt = a6First($statements, 'insert into "records"') ?? a6First($statements, 'insert into `records`');

    // One statement for both targets (ascending id), one for the collection.
    expect(a6Locks($statements))->toBe(['records:share', 'collections:share'])
        ->and($insertedAt)->not->toBeNull()
        ->and($lastLock)->toBeLessThan($insertedAt);
});

test('an app-user update takes its record and target locks in id order, then the collection', function (string $method): void {
    $f = a6Fixture();

    // $f['shared'] < probe < $f['later']; the body names them out of order.
    $statements = a6Capture(fn () => a6Write($f, $method, ['conv_refs' => [$f['later']->id, $f['shared']->id]])->assertOk());

    expect(a6Locks($statements))->toBe(['records:share', 'records:update', 'records:share', 'collections:share'])
        ->and($f['probe']->fresh()->data['conv_refs'])->toBe([$f['later']->id, $f['shared']->id]);
})->with(['PUT', 'PATCH']);

test('two updates that point records at each other take their locks in the same order', function (): void {
    $f = a6Fixture();
    $nodes = Collection::factory()->create([
        'app_id' => $f['app']->id,
        'name' => 'nodes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'schema' => ['fields' => [['name' => 'peer', 'type' => 'relation', 'target_collection' => 'nodes', 'mode' => 'one']]],
    ]);
    $node = fn (): Record => Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $nodes->id,
        'created_by' => $f['carol']->id,
        'data' => [],
        'acl' => ['read' => ['app_users' => [$f['carol']->id]], 'write' => ['app_users' => [$f['carol']->id]]],
    ]);
    $low = $node();
    $high = $node();

    $lowToHigh = a6Capture(fn () => $this->putJson(a6Url($f['app'], $nodes, $low), ['data' => ['peer' => $high->id]], $f['headers'])->assertOk());
    $highToLow = a6Capture(fn () => $this->putJson(a6Url($f['app'], $nodes, $high), ['data' => ['peer' => $low->id]], $f['headers'])->assertOk());

    // Both lock $low first and $high second, whichever is written: they wait for each
    // other instead of each holding the row the other needs.
    expect(a6Locks($lowToHigh))->toBe(['records:update', 'records:share', 'collections:share'])
        ->and(a6Locks($highToLow))->toBe(['records:share', 'records:update', 'collections:share']);
});

test('an ACL-only update locks the record it changes before it writes', function (): void {
    $f = a6Fixture();

    // Alice, the owner, revokes Carol: the revoke the writers above wait for.
    $statements = a6Capture(fn () => $this->putJson(a6Url($f['app'], $f['conversations'], $f['shared']), [
        'acl' => ['read' => ['app_users' => [$f['alice']->id]], 'write' => ['app_users' => [$f['alice']->id]]],
    ], $f['aliceHeaders'])->assertOk());

    $lockedAt = a6First($statements, ' for update');
    $updatedAt = a6First($statements, 'update "records"') ?? a6First($statements, 'update `records`');

    expect(a6Locks($statements))->toBe(['records:update'])
        ->and($updatedAt)->not->toBeNull()
        ->and($lockedAt)->toBeLessThan($updatedAt);
});

test('a collection delete locks its records before it deletes the collection row', function (): void {
    $f = a6Fixture();
    $owner = User::factory()->create();
    $f['app']->update(['owner_id' => $owner->id]);
    $f['app']->users()->attach($owner->id, ['role' => 'admin']);
    $f['later']->delete();

    $statements = a6Capture(fn () => $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$f['app']->id}/collections/{$f['conversations']->id}")
        ->assertOk());

    $lockedAt = a6First($statements, ' for update');
    $deletedAt = a6First($statements, 'delete from "collections"') ?? a6First($statements, 'delete from `collections`');

    expect(a6Locks($statements))->toContain('records:update')
        ->and($lockedAt)->not->toBeNull()
        ->and($deletedAt)->not->toBeNull()
        ->and($lockedAt)->toBeLessThan($deletedAt)
        ->and(Record::query()->withTrashed()->where('collection_id', $f['conversations']->id)->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| The update merges onto its row as locked
|--------------------------------------------------------------------------
*/

test('an update keeps what another update committed after the record was loaded', function (string $method): void {
    $f = a6Fixture();

    a6DuringWrite(fn () => DB::table('records')->where('id', $f['probe']->id)->update([
        'data' => json_encode(['label' => 'concurrent', 'count' => 7]),
    ]));

    a6Write($f, $method, ['conv_ref' => $f['shared']->id])->assertOk();

    expect($f['probe']->fresh()->data)->toEqual(['label' => 'concurrent', 'count' => 7, 'conv_ref' => $f['shared']->id]);
})->with(['PUT', 'PATCH']);

test('a stale update cannot write back a reference that a restricted delete has since relied on', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $customers = Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers', 'schema' => null]);
    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'customer', 'type' => 'relation', 'target_collection' => 'customers', 'mode' => 'one', 'on_delete' => 'restrict'],
        ]],
    ]);
    $old = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $customers->id, 'data' => []]);
    $new = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $customers->id, 'data' => []]);
    $order = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $orders->id, 'data' => ['title' => 'first', 'customer' => $old->id]]);

    // While the title update is in flight: another update moves the order to $new, and
    // $old, no longer referenced, is deleted past its restrict rule.
    a6DuringWrite(function () use ($order, $old, $new): void {
        DB::table('records')->where('id', $order->id)->update(['data' => json_encode(['title' => 'first', 'customer' => $new->id])]);
        DB::table('records')->where('id', $old->id)->update(['deleted_at' => now()]);
    });

    $this->actingAs($owner, 'sanctum')
        ->putJson(a6Url($app, $orders, $order), ['data' => ['title' => 'renamed']])
        ->assertOk();

    // Merged onto the copy loaded before, the update would have written $old back: a live
    // reference to a record whose delete the rule should have refused.
    expect($order->fresh()->data)->toEqual(['title' => 'renamed', 'customer' => $new->id]);
});
