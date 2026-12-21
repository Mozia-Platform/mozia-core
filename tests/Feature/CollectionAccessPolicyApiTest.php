<?php

/*
 * Dashboard / REST management of access_policy. The Dashboard SPA manages collections through the
 * sanctum /api/apps/{app}/collections endpoints; this pins that those endpoints accept, persist and
 * validate access_policy on create and update — i.e. access_policy is manageable through the same
 * authenticated interface the Dashboard and the CLI use. (A dedicated Dashboard form is a separate
 * frontend concern; the management capability it would call is proven here.)
 */

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

uses(RefreshDatabase::class);

function capOwnerApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'conversations']);

    return [$owner, $app];
}

$messagesSchema = [
    'fields' => [
        ['name' => 'conversation_id', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one', 'required' => true],
        ['name' => 'sender_id', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one', 'required' => false],
        ['name' => 'body', 'type' => 'string', 'required' => false],
    ],
];

it('creates a collection with an access_policy through the management API', function () use ($messagesSchema): void {
    [$owner, $app] = capOwnerApp();

    $resp = $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/collections", [
        'name' => 'messages',
        'schema' => $messagesSchema,
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'create_child' => 'read', 'child_read_acl' => 'reject'],
            'author' => ['expose' => true, 'field' => 'sender_id'],
        ],
    ]);

    $resp->assertSuccessful();
    $stored = Collection::where('app_id', $app->id)->where('name', 'messages')->first();
    expect($stored->accessPolicy()->hasParent())->toBeTrue()
        ->and($stored->access_policy['parent']['field'])->toBe('conversation_id')
        // the server resolved and stored the parent collection id (a rename never re-points children)
        ->and($stored->access_policy['parent']['collection_id'])->toBeInt();
});

it('updates a collection to set and then clear an access_policy through the management API', function () use ($messagesSchema): void {
    [$owner, $app] = capOwnerApp();
    $messages = Collection::factory()->create(['app_id' => $app->id, 'name' => 'messages', 'schema' => $messagesSchema]);

    $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/collections/{$messages->id}", [
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'create_child' => 'read', 'child_read_acl' => 'reject'],
        ],
    ])->assertSuccessful();
    expect($messages->fresh()->accessPolicy()->hasParent())->toBeTrue();

    // Clearing it (null) returns to plain per-record behaviour.
    $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/collections/{$messages->id}", [
        'access_policy' => null,
    ])->assertSuccessful();
    expect($messages->fresh()->accessPolicy()->hasParent())->toBeFalse();
});

it('rejects a malformed access_policy through the management API (422)', function () use ($messagesSchema): void {
    [$owner, $app] = capOwnerApp();
    $messages = Collection::factory()->create(['app_id' => $app->id, 'name' => 'messages', 'schema' => $messagesSchema]);

    // parent.field names a non-relation (body) → refused at save time.
    $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/collections/{$messages->id}", [
        'access_policy' => ['version' => 1, 'parent' => ['field' => 'body']],
    ])->assertStatus(422)->assertJsonValidationErrors('access_policy');
});

it('exposes the stored access_policy to a managing caller in the collection response', function () use ($messagesSchema): void {
    // The Dashboard access-policy editor reads the current policy from the collection response.
    // It must be present for a caller who may manage the collection. The complementary rule —
    // hidden from a non-manager — rides the same `$this->when($manages, …)` gate as the
    // permission maps, covered by Auth02PermissionMapDisclosureTest.
    [$owner, $app] = capOwnerApp();
    $messages = Collection::factory()->create(['app_id' => $app->id, 'name' => 'messages', 'schema' => $messagesSchema]);

    $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/collections/{$messages->id}", [
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'create_child' => 'read', 'child_read_acl' => 'reject'],
            'author' => ['expose' => true, 'field' => 'sender_id'],
        ],
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.access_policy.parent.field', 'conversation_id')
        ->assertJsonPath('data.access_policy.parent.child_read_acl', 'reject')
        ->assertJsonPath('data.access_policy.author.expose', true);

    // A collection with no policy reports it as null (not omitted) to a manager.
    $plain = Collection::factory()->create(['app_id' => $app->id, 'name' => 'plain']);
    $this->actingAs($owner, 'sanctum')->putJson("/api/apps/{$app->id}/collections/{$plain->id}", [
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => true]]],
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.access_policy', null);
});
