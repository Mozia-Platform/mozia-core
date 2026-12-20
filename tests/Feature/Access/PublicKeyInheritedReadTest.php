<?php

/*
 * ADR 0001 §F8 — a public key (anonymous, ships inside a client) must be gated by the parent on an
 * inheriting collection, exactly like an app user without an id: the mandatory parent term denies it
 * any child whose parent is not public/unrestricted-readable, even under child_read_acl: narrow where
 * the child may carry its own null/public read. Before the fix a public key reached such a child
 * through the plain unrestricted-only key rule — a parent-authorization bypass.
 *
 * Negative regressions across read / list / count / search / include, plus the model backstop and the
 * realtime path, and a positive case (public parent ⇒ public key may read) proving the rule is
 * "parent mandatory", not a blunt fail-closed. Non-inheriting key behaviour is unchanged.
 */

use App\Jobs\BroadcastRealtimeEventJob;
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
use Plugins\Search\SearchService;

uses(RefreshDatabase::class);

function pkiFixture(): array
{
    $app = App::factory()->create();
    $conversations = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'conversations',
        'public_key_permissions' => ['read' => true],
        'app_user_permissions' => ['read' => true],
    ]);
    // child_read_acl: narrow — the vulnerable mode, where a child keeps its own read ACL.
    $messages = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'messages',
        'public_key_permissions' => ['read' => true],
        'app_user_permissions' => ['read' => true, 'create' => true],
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'collection_id' => $conversations->id, 'create_child' => 'read', 'child_read_acl' => 'narrow'],
        ],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);

    $privateParent = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $conversations->id,
        'data' => json_encode(['title' => 'private']),
        'acl' => json_encode(['read' => ['app_users' => [$alice->id]]]), // NOT public
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $publicParent = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $conversations->id,
        'data' => json_encode(['title' => 'public']),
        'acl' => json_encode(['read' => ['public' => true]]),
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $mkChild = fn (int $parent, ?array $acl, string $body) => DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['conversation_id' => $parent, 'body' => $body]),
        'acl' => $acl === null ? null : json_encode($acl),
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Under the PRIVATE parent: a child with a null read and a public read — both must stay hidden
    // from a public key, because the parent is not public.
    $privNull = $mkChild($privateParent, null, 'zebrafish privnull');
    $privPublic = $mkChild($privateParent, ['read' => ['public' => true]], 'zebrafish privpublic');
    // Under the PUBLIC parent: a null-read child is readable by a public key (parent authorises).
    $pubNull = $mkChild($publicParent, null, 'zebrafish pubnull');

    $publicKey = new PrincipalDTO(type: 'key', appId: $app->id); // appKey null ⇒ isPublicKey() true

    return compact('app', 'messages', 'publicKey', 'privNull', 'privPublic', 'pubNull');
}

function pkiSqlIds(App $app, Collection $messages, PrincipalDTO $principal): array
{
    $scope = RecordReadScope::resolve(null, $app, $principal, $messages);
    $q = Record::query()->where('app_id', $app->id)->where('collection_id', $messages->id);
    $scope->apply($q);

    return $q->pluck('id')->sort()->values()->all();
}

it('§F8: a public key is gated by the parent on list/count — private-parent children hidden, public-parent child shown', function (): void {
    ['app' => $app, 'messages' => $messages, 'publicKey' => $pk, 'privNull' => $privNull, 'privPublic' => $privPublic, 'pubNull' => $pubNull] = pkiFixture();

    $ids = pkiSqlIds($app, $messages, $pk);

    expect($ids)->toContain($pubNull)           // parent public ⇒ allowed (parent authorises)
        ->and($ids)->not->toContain($privNull)  // parent private ⇒ denied, even with null child read
        ->and($ids)->not->toContain($privPublic); // parent private ⇒ denied, even with a public child read
});

it('§F8: the SQL scope equals RecordAccess::canRead for a public key', function (): void {
    ['app' => $app, 'messages' => $messages, 'publicKey' => $pk] = pkiFixture();

    $access = new RecordAccess;
    $cache = new ParentAccessCache;
    $model = Record::query()->where('app_id', $app->id)->where('collection_id', $messages->id)->get()
        ->filter(fn (Record $r) => $access->canRead($r, $messages, $pk, $app, $cache))
        ->pluck('id')->sort()->values()->all();

    expect(pkiSqlIds($app, $messages, $pk))->toEqual($model);
});

it('§F8: search for a public key hides private-parent children and counts only readable ones', function (): void {
    ['app' => $app, 'messages' => $messages, 'publicKey' => $pk, 'privNull' => $privNull, 'pubNull' => $pubNull] = pkiFixture();

    $result = app(SearchService::class)->search($app, 'zebrafish', principal: $pk);
    $foundIds = $result['items']->pluck('id')->all();

    expect($foundIds)->toContain($pubNull)
        ->and($foundIds)->not->toContain($privNull)
        ->and($result['total'])->toBe(1); // only the public-parent child
});

it('§F8: the parent decision (used by realtime isVisible and ?include=) denies a private-parent child to a public key', function (): void {
    ['app' => $app, 'messages' => $messages, 'publicKey' => $pk, 'privNull' => $privNull, 'privPublic' => $privPublic, 'pubNull' => $pubNull] = pkiFixture();

    // BroadcastRealtimeEventJob::isVisible and RecordRelationResolver::canReadRecord both route a
    // public key on an inheriting collection through RecordAccess::canRead, so this is the decision
    // both of those paths make.
    $access = new RecordAccess;
    $cache = new ParentAccessCache;

    expect($access->canRead(Record::find($privNull), $messages, $pk, $app, $cache))->toBeFalse()
        ->and($access->canRead(Record::find($privPublic), $messages, $pk, $app, $cache))->toBeFalse()
        ->and($access->canRead(Record::find($pubNull), $messages, $pk, $app, $cache))->toBeTrue();
});

it('§F8: non-inheriting key reads are unchanged (an unrestricted record is still readable)', function (): void {
    ['app' => $app, 'publicKey' => $pk] = pkiFixture();
    $plain = Collection::factory()->create(['app_id' => $app->id, 'name' => 'plain', 'public_key_permissions' => ['read' => true]]);
    $open = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $plain->id, 'data' => json_encode(['x' => 1]), 'acl' => null,
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $scope = RecordReadScope::resolve(null, $app, $pk, $plain);
    expect($scope->kind)->toBe(RecordReadScope::UNRESTRICTED_ONLY);
    $q = Record::query()->where('collection_id', $plain->id);
    $scope->apply($q);
    expect($q->pluck('id')->all())->toContain($open);
});
