<?php

/*
 * ADR 0001 §F7 — search over an inheriting collection is complete and its total is exact. A member
 * of a conversation finds a message they did NOT author (the parent grants them read, the message
 * carries the {"parent":true} marker), which the pre-F7 per-record predicate dropped after the
 * count. A non-member finds nothing, and the total never counts a message the caller cannot read.
 */

use App\Support\PrincipalDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Plugins\Search\SearchService;

uses(RefreshDatabase::class);

function iscFixture(): array
{
    $app = App::factory()->create();
    $conversations = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'conversations',
        'app_user_permissions' => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
    ]);
    $messages = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'messages',
        'app_user_permissions' => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'collection_id' => $conversations->id, 'create_child' => 'read', 'child_read_acl' => 'reject'],
            'author' => ['expose' => true, 'field' => 'sender_id'],
        ],
    ]);

    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);

    // Alice owns the conversation; Bob is a member via its read ACL; Carol is not.
    $conversationId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $conversations->id,
        'data' => json_encode(['title' => 'launch planning']),
        'acl' => json_encode(['read' => ['app_users' => [$bob->id]]]),
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Alice posts a message Bob did not author, with the inherited-read marker.
    DB::table('records')->insert([
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['conversation_id' => $conversationId, 'sender_id' => $alice->id, 'body' => 'the zephyr proposal is ready']),
        'acl' => json_encode(['read' => ['parent' => true]]),
        'created_by' => $alice->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return compact('app', 'alice', 'bob', 'carol');
}

it('F7: a conversation member finds a message they did not author, with an exact total', function (): void {
    ['app' => $app, 'bob' => $bob] = iscFixture();

    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $bob->id);
    $result = app(SearchService::class)->search($app, 'zephyr', principal: $principal);

    expect($result['items'])->toHaveCount(1)
        ->and($result['total'])->toBe(1)
        ->and($result['items']->first()->data['body'])->toContain('zephyr');
});

it('F7: a non-member finds nothing and the total is zero', function (): void {
    ['app' => $app, 'carol' => $carol] = iscFixture();

    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $carol->id);
    $result = app(SearchService::class)->search($app, 'zephyr', principal: $principal);

    expect($result['items'])->toHaveCount(0)->and($result['total'])->toBe(0);
});
