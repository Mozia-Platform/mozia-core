<?php

/*
 * ADR 0001 §3 — concurrent membership revocation, parent deletion and stale-authorization behaviour.
 *
 * The decision is always read(P, R) AND narrowing against the parent's CURRENT row, resolved through
 * a request/job-scoped ParentAccessCache. So:
 *  - revoking membership is ONE write to the parent's acl.read; no child is rewritten, and the next
 *    request/search/count denies the removed member — reads, the exact total and the page all drop;
 *  - soft-deleting the parent makes every child fail closed at once (RecordAccess rejects a trashed
 *    or missing parent), with no child touched;
 *  - within a single in-flight request the cache is a snapshot, so a request that began before a
 *    revocation may finish with the pre-revocation view (bounded, request-scoped staleness) — it is
 *    never cached ACROSS requests, which is what would let a removed member keep reading.
 *
 * Real OS-thread concurrency is not reproducible in this suite; the sequence here is the observable
 * effect of a concurrent change: resolve, mutate the parent, resolve again.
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
use Plugins\Search\SearchService;

uses(RefreshDatabase::class);

function cmdFixture(): array
{
    $app = App::factory()->create();
    $conversations = Collection::factory()->create(['app_id' => $app->id, 'name' => 'conversations']);
    $messages = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'messages',
        'app_user_permissions' => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'collection_id' => $conversations->id, 'create_child' => 'read', 'child_read_acl' => 'reject'],
        ],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    $conversationId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $conversations->id,
        'data' => json_encode(['title' => 'c']),
        'acl' => json_encode(['read' => ['app_users' => [$alice->id, $bob->id]]]),
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $messageId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['conversation_id' => $conversationId, 'body' => 'xylophone concerto']),
        'acl' => json_encode(['read' => ['parent' => true]]),
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return compact('app', 'messages', 'alice', 'bob', 'conversationId', 'messageId');
}

function cmdSqlReadable(App $app, Collection $messages, int $appUserId): array
{
    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $appUserId);
    $scope = RecordReadScope::resolve(null, $app, $principal, $messages);
    $q = Record::query()->where('app_id', $app->id)->where('collection_id', $messages->id);
    $scope->apply($q);

    return $q->pluck('id')->all();
}

it('§3: revoking membership on the parent denies the child read, total and search immediately — no child rewrite', function (): void {
    ['app' => $app, 'messages' => $messages, 'alice' => $alice, 'bob' => $bob, 'conversationId' => $conversationId, 'messageId' => $messageId] = cmdFixture();

    // Before: Bob is a member and reads the message.
    expect(cmdSqlReadable($app, $messages, $bob->id))->toContain($messageId);
    $bobPrincipal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $bob->id);
    expect(app(SearchService::class)->search($app, 'xylophone', principal: $bobPrincipal)['total'])->toBe(1);

    $childAclBefore = DB::table('records')->where('id', $messageId)->value('acl');

    // Revoke Bob: ONE write to the parent's read ACL (Alice stays; Bob is dropped).
    DB::table('records')->where('id', $conversationId)
        ->update(['acl' => json_encode(['read' => ['app_users' => [$alice->id]]])]);

    // After: Bob can no longer read, the search total drops to 0, and the child row was NOT rewritten;
    // Alice (still a member) is unaffected.
    expect(cmdSqlReadable($app, $messages, $bob->id))->not->toContain($messageId);
    expect(app(SearchService::class)->search($app, 'xylophone', principal: $bobPrincipal)['total'])->toBe(0);
    expect(cmdSqlReadable($app, $messages, $alice->id))->toContain($messageId);
    expect(DB::table('records')->where('id', $messageId)->value('acl'))->toBe($childAclBefore);
});

it('§3: soft-deleting the parent makes every child fail closed at once', function (): void {
    ['app' => $app, 'messages' => $messages, 'alice' => $alice, 'conversationId' => $conversationId, 'messageId' => $messageId] = cmdFixture();

    expect(cmdSqlReadable($app, $messages, $alice->id))->toContain($messageId);

    DB::table('records')->where('id', $conversationId)->update(['deleted_at' => now()]);

    // Model and SQL agree: a trashed parent denies the child (no child row touched).
    expect(cmdSqlReadable($app, $messages, $alice->id))->not->toContain($messageId);

    $access = new RecordAccess;
    $cache = new ParentAccessCache;
    $record = Record::query()->find($messageId);
    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $alice->id);
    expect($access->canRead($record, $messages, $principal, $app, $cache))->toBeFalse();
});
