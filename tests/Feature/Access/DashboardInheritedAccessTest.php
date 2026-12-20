<?php

/*
 * ADR 0001 §D14 — dashboard access to an INHERITING collection respects effective authorization and
 * introduces no implicit administrative bypass.
 *
 * Decision:
 *  - A dashboard user is never routed through the app-user parent-derived path: RecordReadScope
 *    resolves a session user (and a dashboard-user principal) to forDashboardUser BEFORE the app-user
 *    branch, so APP_USER_INHERITED is unreachable for them. Conversation membership is an app-user
 *    concept; a dashboard operator is not implicitly a conversation member.
 *  - The app owner and a super admin keep the FULL scope they have for EVERY collection. That is the
 *    pre-existing, explicit administrative role (an app owner can already read all of their app's
 *    data); it is not an inheritance-specific bypass.
 *  - A non-owner dashboard member reads an inheriting child only through the child's OWN ACL
 *    (dashboard_users / roles), exactly as for a non-inheriting collection. A child carrying the
 *    {"parent":true} marker names no dashboard user, so it is invisible to them: fail closed.
 */

use App\Models\User;
use App\Support\Query\RecordReadScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

uses(RefreshDatabase::class);

function diaFixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $conversations = Collection::factory()->create(['app_id' => $app->id, 'name' => 'conversations']);
    $messages = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'messages',
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'collection_id' => $conversations->id, 'create_child' => 'read', 'child_read_acl' => 'reject'],
        ],
    ]);

    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'member']);

    $conversationId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $conversations->id,
        'data' => json_encode(['title' => 'c']), 'acl' => null,
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // A message with the inherited-read marker (names no dashboard user) ...
    $markerId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['conversation_id' => $conversationId, 'body' => 'inherited only']),
        'acl' => json_encode(['read' => ['parent' => true]]),
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    // ... and one whose own ACL grants the dashboard member directly.
    $grantedId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['conversation_id' => $conversationId, 'body' => 'granted to the operator']),
        'acl' => json_encode(['read' => ['dashboard_users' => [$member->id]]]),
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return compact('app', 'owner', 'member', 'messages', 'markerId', 'grantedId');
}

it('D14: a dashboard user is never resolved to the app-user inherited scope', function (): void {
    ['app' => $app, 'owner' => $owner, 'member' => $member, 'messages' => $messages] = diaFixture();

    expect(RecordReadScope::resolve($owner, $app, null, $messages)->kind)->toBe(RecordReadScope::FULL)
        ->and(RecordReadScope::resolve($member, $app, null, $messages)->kind)->toBe(RecordReadScope::DASHBOARD_USER);
});

it('D14: the owner sees inheriting children (explicit admin role), a member only child-granted ones', function (): void {
    ['app' => $app, 'owner' => $owner, 'member' => $member, 'messages' => $messages, 'markerId' => $markerId, 'grantedId' => $grantedId] = diaFixture();

    $visibleTo = function (User $user) use ($app, $messages): array {
        $scope = RecordReadScope::resolve($user, $app, null, $messages);
        $q = Record::query()->where('app_id', $app->id)->where('collection_id', $messages->id);
        $scope->apply($q);

        return $q->pluck('id')->sort()->values()->all();
    };

    // Owner: FULL — both messages (administrative, same as every collection).
    expect($visibleTo($owner))->toEqual(collect([$markerId, $grantedId])->sort()->values()->all());

    // Non-owner dashboard member: only the message whose OWN ACL grants them. The {"parent":true}
    // marker is invisible — no implicit parent-derived membership.
    expect($visibleTo($member))->toEqual([$grantedId]);
});
