<?php

/*
 * ADR 0001 §F7 — the InheritedReadSql EXISTS-on-parent predicate equals RecordAccess::canRead, on
 * whichever engine runs this. The model is the oracle: for an app-user principal the ids the SQL
 * scope admits over an inheriting collection must be exactly the ids RecordAccess::canRead admits,
 * record by record, as the engine stores and returns them. Equality with one oracle on every engine
 * is what lets a listing or a search count and page over the readable set (exact meta.total, real
 * cursors, parent-granted children found) without reopening the A1 page-gap oracle.
 *
 * The corpus exercises each branch: the parent term (unrestricted / public / creator / granted by
 * list and by object / granted to nobody / soft-deleted / cross-collection / non-canonical id) and
 * the narrowing term (the {"parent":true} marker, absent, public-only object, a grant naming the
 * reader, a grant naming someone else, author shortcut, a scalar read).
 */

use App\Support\Access\ParentAccessCache;
use App\Support\Access\RecordAccess;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

uses(RefreshDatabase::class);

function irdFixture(): array
{
    $app = App::factory()->create();
    $conversations = Collection::factory()->create(['app_id' => $app->id, 'name' => 'conversations']);
    $other = Collection::factory()->create(['app_id' => $app->id, 'name' => 'other_parents']);
    $messages = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'collection_id' => $conversations->id, 'create_child' => 'read', 'child_read_acl' => 'reject'],
            'author' => ['expose' => true, 'field' => 'sender_id'],
        ],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    // Parents with the full range of read rules.
    $parent = function (?array $acl, ?int $createdBy = null, ?int $collectionId = null, bool $trashed = false) use ($app, $conversations) {
        return DB::table('records')->insertGetId([
            'app_id' => $app->id,
            'collection_id' => $collectionId ?? $conversations->id,
            'data' => json_encode(['title' => 'c']),
            'acl' => $acl === null ? null : json_encode($acl),
            'created_by' => $createdBy,
            'deleted_at' => $trashed ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    $parents = [
        'unrestricted' => $parent(null),
        'public' => $parent(['read' => ['public' => true]]),
        'granted_alice_list' => $parent(['read' => ['app_users' => [$alice->id]]]),
        'granted_alice_object' => $parent(['read' => ['app_users' => ['0' => $alice->id]]]),
        'creator_alice_grant_bob' => $parent(['read' => ['app_users' => [$bob->id]]], createdBy: $alice->id),
        'granted_nobody' => $parent(['read' => ['app_users' => []]]),
        'trashed' => $parent(null, trashed: true),
        'wrong_collection' => $parent(null, collectionId: $other->id),
    ];

    // Children: for every parent, a spread of narrowing shapes; plus canonicalisation edges.
    $childAcls = [
        'marker' => ['read' => ['parent' => true]],
        'absent' => null,
        'public_only' => ['read' => ['public' => true]],
        'narrow_alice' => ['read' => ['app_users' => [$alice->id]]],
        'narrow_bob' => ['read' => ['app_users' => [$bob->id]]],
        'scalar_read' => ['read' => 'x'],
        // Record::narrowsToAppUser treats a list-shaped read and an object with no grant key as
        // "no grant list" → narrows to true. (Independent review finding 1.)
        'array_read' => ['read' => [1, 2, 3]],
        'object_no_grant' => ['read' => ['public' => false]],
    ];

    $child = function (mixed $conversationId, ?array $acl, ?int $createdBy = null) use ($app, $messages, $alice) {
        return DB::table('records')->insertGetId([
            'app_id' => $app->id,
            'collection_id' => $messages->id,
            'data' => json_encode(['conversation_id' => $conversationId, 'sender_id' => $alice->id, 'body' => 'm']),
            'acl' => $acl === null ? null : json_encode($acl),
            'created_by' => $createdBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    foreach ($parents as $pid) {
        foreach ($childAcls as $acl) {
            $child($pid, $acl);
        }
        // author shortcut: child authored by bob under this parent, narrowing names nobody readable
        $child($pid, ['read' => ['app_users' => [$alice->id]]], createdBy: $bob->id);
    }

    // Canonicalisation edges, all under the unrestricted parent so only the id-shape decides.
    $u = $parents['unrestricted'];
    $child((string) $u, ['read' => ['parent' => true]]);       // "5" canonical string → matches
    $child($u + 0.5, ['read' => ['parent' => true]]);          // float → names no parent
    $child([$u], ['read' => ['parent' => true]]);              // array → names no parent
    $child('0'.$u, ['read' => ['parent' => true]]);            // leading zero → not canonical
    $child(null, ['read' => ['parent' => true]]);              // null → names no parent
    DB::table('records')->insertGetId([                         // missing field entirely
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['body' => 'no parent key']), 'acl' => json_encode(['read' => ['parent' => true]]),
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return compact('app', 'messages', 'alice', 'bob');
}

/** The oracle: the child ids RecordAccess::canRead admits for a principal, over the records as stored. */
function irdModelIds(App $app, Collection $messages, PrincipalDTO $principal): array
{
    $access = new RecordAccess;
    $cache = new ParentAccessCache;

    return Record::query()->where('app_id', $app->id)->where('collection_id', $messages->id)
        ->get()
        ->filter(fn (Record $r) => $access->canRead($r, $messages, $principal, $app, $cache))
        ->pluck('id')->sort()->values()->all();
}

/** The SQL scope's admitted child ids for the same principal. */
function irdSqlIds(App $app, Collection $messages, PrincipalDTO $principal): array
{
    $scope = RecordReadScope::resolve(null, $app, $principal, $messages);
    $q = Record::query()->where('app_id', $app->id)->where('collection_id', $messages->id);
    $scope->apply($q);

    return $q->pluck('id')->sort()->values()->all();
}

it('F7: the SQL inherited-read predicate equals RecordAccess::canRead for every app user', function (): void {
    ['app' => $app, 'messages' => $messages, 'alice' => $alice, 'bob' => $bob] = irdFixture();

    foreach (['alice' => $alice, 'bob' => $bob] as $name => $user) {
        $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $user->id);

        $model = irdModelIds($app, $messages, $principal);
        $sql = irdSqlIds($app, $messages, $principal);

        expect($sql)->toEqual($model, "SQL and model disagree for {$name}");
        // Exactness is the point of F7: the SQL count is the model count, so meta.total is exact.
        expect(count($sql))->toBe(count($model));
    }
});

it('F7: an app user without an id sees only unrestricted / public / no-grant children', function (): void {
    ['app' => $app, 'messages' => $messages] = irdFixture();

    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id); // appUserId null

    expect(irdSqlIds($app, $messages, $principal))->toEqual(irdModelIds($app, $messages, $principal));
});
