<?php

/*
 * Core 1.7.0 (ADR 0001) — F1/F2/F3 negative regression tests.
 *
 * Each finding is driven as the ORIGINAL attack over the real HTTP stack, twice:
 *  - BASELINE (collection WITHOUT access_policy): the attack REPRODUCES, exactly as the Secure Chat
 *    38D.0 review and the Phase 5 acceptance found on Core ≤1.6.2.
 *  - CANDIDATE (same collection WITH an opt-in access_policy): the attack is PREVENTED.
 *
 * The policy is generic (parent/author); nothing here is chat-specific — `conversations`/`messages`
 * are just a parent collection and an inheriting child collection.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

uses(RefreshDatabase::class);

function pdaSession(App $app, AppUser $user): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/**
 * Build a parent (`conversations`) + inheriting child (`messages`) pair, four app users, and a
 * conversation whose members are Alice and Bob. When $withPolicy is true the child collection opts
 * in to the generic parent-derived policy.
 */
function pdaFixture(bool $withPolicy): array
{
    $app = App::factory()->create();
    $perms = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];

    $conversations = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'conversations',
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => false]]],
        'app_user_permissions' => $perms,
    ]);

    $messages = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
        'schema' => ['fields' => [
            ['name' => 'conversation_id', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one', 'required' => true],
            ['name' => 'sender_id', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one', 'required' => false],
            ['name' => 'body', 'type' => 'string', 'required' => false],
        ]],
        'app_user_permissions' => $perms,
    ]);

    if ($withPolicy) {
        $messages->update(['access_policy' => [
            'version' => 1,
            'parent' => [
                'field' => 'conversation_id',
                'collection_id' => $conversations->id,
                'create_child' => 'read',
                'child_read_acl' => 'reject',
            ],
            'author' => ['expose' => true, 'field' => 'sender_id'],
        ]]);
    }

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);

    // Alice creates a conversation whose members (read ACL) are Alice and Bob.
    $convoId = test()->withHeaders(pdaSession($app, $alice))
        ->postJson("/api/apps/{$app->id}/collections/{$conversations->id}/records", [
            'data' => ['title' => 'room'],
            'acl' => ['read' => ['app_users' => [$alice->id, $bob->id]], 'write' => ['app_users' => [$alice->id]]],
        ])->json('data.id');

    return compact('app', 'conversations', 'messages', 'alice', 'bob', 'carol', 'convoId');
}

function pdaUrl(App $app, Collection $c, $id = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$c->id}/records";

    return $id ? "{$base}/{$id}" : $base;
}

// ───────────────────────────── F1 — revocation of history ─────────────────────────────

it('F1 BASELINE: a removed member still reads history (reproduces)', function (): void {
    $f = pdaFixture(withPolicy: false);
    // Bob posts a message carrying the member list in its own ACL (the pre-1.7 chat pattern).
    $msgId = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
            'acl' => ['read' => ['app_users' => [$f['alice']->id, $f['bob']->id]]],
        ])->assertCreated()->json('data.id');

    // Alice removes Bob from the conversation.
    test()->withHeaders(pdaSession($f['app'], $f['alice']))
        ->patchJson(pdaUrl($f['app'], $f['conversations'], $f['convoId']), [
            'acl' => ['read' => ['app_users' => [$f['alice']->id]], 'write' => ['app_users' => [$f['alice']->id]]],
        ])->assertOk();

    // Bob STILL reads his message — the record ACL was never rewritten. F1 reproduces.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->getJson(pdaUrl($f['app'], $f['messages'], $msgId))->assertOk();
});

it('F1 CANDIDATE: a removed member loses history and live-future access (prevented)', function (): void {
    $f = pdaFixture(withPolicy: true);
    $msgId = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
        ])->assertCreated()->json('data.id');

    // Before removal Bob can read it.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->getJson(pdaUrl($f['app'], $f['messages'], $msgId))->assertOk();

    // Alice removes Bob (one write to the PARENT; no child ACL rewrite).
    test()->withHeaders(pdaSession($f['app'], $f['alice']))
        ->patchJson(pdaUrl($f['app'], $f['conversations'], $f['convoId']), [
            'acl' => ['read' => ['app_users' => [$f['alice']->id]], 'write' => ['app_users' => [$f['alice']->id]]],
        ])->assertOk();

    // Bob can no longer GET the message, nor list it; Alice still can.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->getJson(pdaUrl($f['app'], $f['messages'], $msgId))->assertNotFound();
    $bobList = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->getJson(pdaUrl($f['app'], $f['messages']).'?conversation_id='.$f['convoId']);
    expect(collect($bobList->json('data'))->pluck('id'))->not->toContain($msgId);
    test()->withHeaders(pdaSession($f['app'], $f['alice']))
        ->getJson(pdaUrl($f['app'], $f['messages'], $msgId))->assertOk();
});

it('F1 CANDIDATE: a removed member cannot FIND history via search (regression — security-review finding 1)', function (): void {
    $f = pdaFixture(withPolicy: true);
    $msgId = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'xyzzysecretphrase'],
        ])->assertCreated()->json('data.id');

    // Alice removes Bob.
    test()->withHeaders(pdaSession($f['app'], $f['alice']))
        ->patchJson(pdaUrl($f['app'], $f['conversations'], $f['convoId']), [
            'acl' => ['read' => ['app_users' => [$f['alice']->id]], 'write' => ['app_users' => [$f['alice']->id]]],
        ])->assertOk();

    // SECURITY (the proven bypass, now closed): Bob can no longer FIND his own authored message
    // through search once removed — the parent term is applied per matched inheriting child.
    $bob = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->getJson("/api/apps/{$f['app']->id}/search?q=xyzzysecretphrase")->assertOk();
    expect(collect($bob->json('data'))->pluck('id'))->not->toContain($msgId);
    // (Known functional limitation, documented in SearchService: because the SQL scope pre-filters to
    // the searcher's own/public/granted rows, search over an inheriting collection under-returns
    // children a member can read only via the parent. That is a completeness gap, NOT a leak; the
    // indexed EXISTS-on-parent predicate is the deferred fix.)
});

// ───────────────────────────── F2 — sender impersonation ─────────────────────────────

it('F2 BASELINE: a forged sender_id is accepted and shown to readers (reproduces)', function (): void {
    $f = pdaFixture(withPolicy: false);
    $res = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'spoof', 'sender_id' => $f['alice']->id],
            'acl' => ['read' => ['app_users' => [$f['alice']->id, $f['bob']->id]]],
        ])->assertCreated();
    // Bob (author=bob) stamped sender_id = alice, and it is stored verbatim.
    expect($res->json('data.data.sender_id'))->toBe($f['alice']->id);
});

it('F2 CANDIDATE: a forged sender_id is refused; Core assigns the author (prevented)', function (): void {
    $f = pdaFixture(withPolicy: true);
    // Forged sender_id → 422 FIELD_SERVER_ASSIGNED.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'spoof', 'sender_id' => $f['alice']->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['data.sender_id']);

    // Without a sender_id Core fills it with the caller, and exposes a reader-visible author.
    $res = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
        ])->assertCreated();
    expect($res->json('data.data.sender_id'))->toBe($f['bob']->id);
    // Alice (a reader) sees the Core-assigned author id, not a client claim.
    $asAlice = test()->withHeaders(pdaSession($f['app'], $f['alice']))
        ->getJson(pdaUrl($f['app'], $f['messages'], $res->json('data.id')))->assertOk();
    expect($asAlice->json('data.author.id'))->toBe($f['bob']->id);
});

// ───────────────────────────── F3 — message injection / client-chosen ACL ─────────────────────────────

it('F3 BASELINE: a member may post with a client-chosen read ACL (reproduces)', function (): void {
    $f = pdaFixture(withPolicy: false);
    // Bob posts and grants read to an arbitrary set of his choosing — the client controls the ACL.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
            'acl' => ['read' => ['app_users' => [$f['bob']->id, $f['carol']->id]]],
        ])->assertCreated();
});

it('F3 CANDIDATE: a non-member cannot inject, and a member cannot choose the child ACL (prevented)', function (): void {
    $f = pdaFixture(withPolicy: true);
    // Carol is not a member (cannot read the conversation): her create is refused like a missing parent.
    test()->withHeaders(pdaSession($f['app'], $f['carol']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'inject'],
        ])->assertStatus(422)->assertJsonValidationErrors(['data.conversation_id']);

    // A member (Bob) may post, but may NOT choose the child's read ACL (ACL_INHERITED).
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
            'acl' => ['read' => ['app_users' => [$f['bob']->id, $f['carol']->id]]],
        ])->assertStatus(422)->assertJsonValidationErrors(['acl.read']);
});

it('F3 CANDIDATE: the 1.1.1 relation override does NOT reopen injection on an inheriting collection (security-review finding 3)', function (): void {
    $f = pdaFixture(withPolicy: true);
    // The global override that relaxes relation-readability for plain relations must NOT reopen F3.
    config()->set('mozia.records.relation_require_readable', false);
    test()->withHeaders(pdaSession($f['app'], $f['carol']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'inject'],
        ])->assertStatus(422);
});

it('F6 CANDIDATE: an app user cannot MOVE a child to another parent (422 PARENT_IMMUTABLE — review F6)', function (): void {
    $f = pdaFixture(withPolicy: true);
    $msgId = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
        ])->assertCreated()->json('data.id');

    // Bob owns a second conversation he can read.
    $convo2 = test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['conversations']), [
            'data' => ['title' => 'other'],
            'acl' => ['read' => ['app_users' => [$f['bob']->id]], 'write' => ['app_users' => [$f['bob']->id]]],
        ])->json('data.id');

    // Moving the message to another conversation is refused even though Bob reads both.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->patchJson(pdaUrl($f['app'], $f['messages'], $msgId), [
            'data' => ['conversation_id' => $convo2, 'body' => 'hi'],
        ])->assertStatus(422)->assertJsonValidationErrors(['data.conversation_id']);

    // The same parent value (an ordinary edit) is accepted.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->patchJson(pdaUrl($f['app'], $f['messages'], $msgId), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'edited'],
        ])->assertOk();
});

it('F3 CANDIDATE: a read-only member cannot post when create_child=write (403 PARENT_FORBIDDEN)', function (): void {
    $f = pdaFixture(withPolicy: true);
    // Make posting require the parent WRITE right (read-only members are then announcement-only).
    $f['messages']->update(['access_policy' => [
        'version' => 1,
        'parent' => ['field' => 'conversation_id', 'collection_id' => $f['conversations']->id, 'create_child' => 'write', 'child_read_acl' => 'reject'],
        'author' => ['expose' => true, 'field' => 'sender_id'],
    ]]);

    // Bob can READ the conversation (in acl.read) but is NOT in acl.write → read-only → 403.
    test()->withHeaders(pdaSession($f['app'], $f['bob']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
        ])->assertStatus(403);

    // Alice (the conversation creator, so a writer) may still post.
    test()->withHeaders(pdaSession($f['app'], $f['alice']))
        ->postJson(pdaUrl($f['app'], $f['messages']), [
            'data' => ['conversation_id' => $f['convoId'], 'body' => 'hi'],
        ])->assertCreated();
});
