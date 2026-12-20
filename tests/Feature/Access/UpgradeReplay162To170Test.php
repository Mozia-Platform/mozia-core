<?php

/*
 * Released 1.6.2 → candidate 1.7.0 upgrade replay with representative existing data, on whichever
 * engine runs this. The only schema change in 1.7.0 is the additive, nullable collections.access_policy
 * column, so the replay is: build the 1.6.2 schema (roll the one new migration back), seed data the way
 * a 1.6.x app stores it (per-record ACLs, no policy), apply the 1.7.0 migration, and prove:
 *   (1) every existing row survives untouched;
 *   (2) reads are byte-identical to 1.6.2 while access_policy stays null;
 *   (3) the new capability works on the upgraded database (opt a collection in, inheritance applies).
 *
 * No RefreshDatabase: this test drives the migrator itself, so run it in isolation.
 */

use App\Support\Access\ParentAccessCache;
use App\Support\Access\RecordAccess;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

it('replays a 1.6.2 → 1.7.0 upgrade on representative data', function (): void {
    // --- Arrive at the 1.6.2 schema: full migrate, then roll back the single 1.7.0 migration. ---
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('migrate:rollback', ['--step' => 1, '--force' => true]);
    expect(Schema::hasColumn('collections', 'access_policy'))->toBeFalse('precondition: 1.6.2 schema has no access_policy');

    // --- Seed as a 1.6.x app does: collections with no policy, records carrying their own ACLs. ---
    $app = App::factory()->create(); // creates its owner
    $appId = $app->id;
    $convId = DB::table('collections')->insertGetId(['app_id' => $appId, 'name' => 'conversations', 'created_at' => now(), 'updated_at' => now()]);
    $msgId = DB::table('collections')->insertGetId(['app_id' => $appId, 'name' => 'messages', 'created_at' => now(), 'updated_at' => now()]);

    $alice = \Modules\Apps\app\Models\AppUser::factory()->create(['app_id' => $appId])->id;
    $bob = \Modules\Apps\app\Models\AppUser::factory()->create(['app_id' => $appId])->id;

    $conversation = DB::table('records')->insertGetId([
        'app_id' => $appId, 'collection_id' => $convId,
        'data' => json_encode(['title' => 'legacy thread']),
        'acl' => json_encode(['read' => ['app_users' => [$alice, $bob]]]),
        'created_by' => $alice, 'created_at' => now(), 'updated_at' => now(),
    ]);
    // 1.6.x "trusted relay" messages: each carries an explicit per-record grant.
    $m1 = DB::table('records')->insertGetId([
        'app_id' => $appId, 'collection_id' => $msgId,
        'data' => json_encode(['conversation_id' => $conversation, 'body' => 'hello']),
        'acl' => json_encode(['read' => ['app_users' => [$alice, $bob]]]),
        'created_by' => $alice, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $m2 = DB::table('records')->insertGetId([
        'app_id' => $appId, 'collection_id' => $msgId,
        'data' => json_encode(['conversation_id' => $conversation, 'body' => 'world']),
        'acl' => json_encode(['read' => ['app_users' => [$alice]]]), // only alice
        'created_by' => $alice, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $rowCountBefore = DB::table('records')->count();
    $aclBefore = DB::table('records')->where('id', $m1)->value('acl');

    // Pre-upgrade read decision for Bob over messages (1.6.2 per-record rule).
    $bobPrincipal = new PrincipalDTO(type: 'app_user', appId: $appId, appUserId: $bob);
    $readBefore = function () use ($appId, $msgId, $bobPrincipal): array {
        $app = App::find($appId);
        $scope = RecordReadScope::resolve(null, $app, $bobPrincipal); // no collection: plain per-record
        $q = Record::query()->where('app_id', $appId)->where('collection_id', $msgId);
        $scope->apply($q);

        return $q->pluck('id')->sort()->values()->all();
    };
    $bobReadable162 = $readBefore();
    expect($bobReadable162)->toEqual([$m1]); // m1 grants bob; m2 does not

    // --- Apply the 1.7.0 upgrade. ---
    Artisan::call('migrate', ['--force' => true]);
    expect(Schema::hasColumn('collections', 'access_policy'))->toBeTrue('upgrade added access_policy');

    // (1) Every row survived untouched.
    expect(DB::table('records')->count())->toBe($rowCountBefore)
        ->and(DB::table('records')->where('id', $m1)->value('acl'))->toBe($aclBefore)
        ->and(DB::table('collections')->whereNotNull('access_policy')->count())->toBe(0); // all null post-upgrade

    // (2) Reads are byte-identical to 1.6.2 while access_policy is null.
    $app = App::find($appId);
    $scope = RecordReadScope::resolve(null, $app, $bobPrincipal, Collection::find($msgId));
    expect($scope->kind)->toBe(RecordReadScope::APP_USER); // null policy ⇒ not the inherited scope
    $q = Record::query()->where('app_id', $appId)->where('collection_id', $msgId);
    $scope->apply($q);
    expect($q->pluck('id')->sort()->values()->all())->toEqual($bobReadable162); // unchanged

    // (3) The new capability works on the upgraded database.
    DB::table('collections')->where('id', $msgId)->update(['access_policy' => json_encode([
        'version' => 1,
        'parent' => ['field' => 'conversation_id', 'collection_id' => $convId, 'create_child' => 'read', 'child_read_acl' => 'reject'],
    ])]);
    $messages = Collection::find($msgId);

    // Upgrade semantics: a child's EXISTING ACL still narrows under child_read_acl: reject, so opting
    // the collection in does NOT retroactively widen access. Bob (a conversation member) reads m1
    // (its ACL names him) but NOT m2 (its ACL named only alice) — the read is parent AND narrowing,
    // and the pre-existing narrowing excludes him. This is the safe, non-widening upgrade behaviour.
    $access = new RecordAccess;
    $cache = new ParentAccessCache;
    $inheritScope = RecordReadScope::resolve(null, $app, $bobPrincipal, $messages);
    expect($inheritScope->kind)->toBe(RecordReadScope::APP_USER_INHERITED);
    $iq = Record::query()->where('app_id', $appId)->where('collection_id', $msgId);
    $inheritScope->apply($iq);
    $inheritIds = $iq->pluck('id')->sort()->values()->all();

    expect($inheritIds)->toEqual([$m1]) // m1 names bob (narrows open); m2 named only alice (narrows closed)
        ->and($access->canRead(Record::find($m2), $messages, $bobPrincipal, $app, $cache))->toBeFalse()
        ->and($access->canRead(Record::find($m1), $messages, $bobPrincipal, $app, $cache))->toBeTrue();

    // Revoke Bob from the parent → both children become unreadable, with no child rewrite.
    DB::table('records')->where('id', $conversation)->update(['acl' => json_encode(['read' => ['app_users' => [$alice]]])]);
    $rq = Record::query()->where('app_id', $appId)->where('collection_id', $msgId);
    RecordReadScope::resolve(null, $app, $bobPrincipal, Collection::find($msgId))->apply($rq);
    expect($rq->pluck('id')->all())->toBe([]);
});
