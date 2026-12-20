<?php

/*
 * Core 1.7.0 (ADR 0001 §2.1) — save-time validation of a collection access_policy. A malformed,
 * self-referential, multi-level or wrong-typed policy is refused (422) so it can never be stored;
 * a valid one is normalised with the parent collection id resolved from its name.
 */

use App\Support\Access\CollectionAccessPolicyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

uses(RefreshDatabase::class);

function apvFixture(): array
{
    $app = App::factory()->create();
    $conversations = Collection::factory()->create(['app_id' => $app->id, 'name' => 'conversations']);
    $messagesSchema = ['fields' => [
        ['name' => 'conversation_id', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one', 'required' => true, 'on_delete' => 'restrict'],
        ['name' => 'sender_id', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one', 'required' => false],
        ['name' => 'body', 'type' => 'string', 'required' => false],
    ]];

    return [$app, $conversations, $messagesSchema];
}

it('accepts a valid policy and resolves the parent collection id', function (): void {
    [$app, $conversations, $schema] = apvFixture();

    $out = (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1,
        'parent' => ['field' => 'conversation_id', 'create_child' => 'read', 'child_read_acl' => 'reject'],
        'author' => ['expose' => true, 'field' => 'sender_id'],
    ]);

    expect($out['parent']['collection_id'])->toBe($conversations->id)
        ->and($out['parent']['field'])->toBe('conversation_id')
        ->and($out['author']['field'])->toBe('sender_id');
});

it('rejects a parent.field that is not a required one-relation', function (): void {
    [$app, , $schema] = apvFixture();
    (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1, 'parent' => ['field' => 'body'],
    ]);
})->throws(ValidationException::class);

it('rejects a parent.field that targets app_users', function (): void {
    [$app, , $schema] = apvFixture();
    (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1, 'parent' => ['field' => 'sender_id'],
    ]);
})->throws(ValidationException::class);

it('rejects an author.field that is not a relation to app_users', function (): void {
    [$app, , $schema] = apvFixture();
    (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1, 'author' => ['expose' => true, 'field' => 'conversation_id'],
    ]);
})->throws(ValidationException::class);

it('rejects a wrong version and unknown keys', function (): void {
    [$app, , $schema] = apvFixture();
    expect(fn () => (new CollectionAccessPolicyValidator)->validate($app, $schema, ['version' => 2]))
        ->toThrow(ValidationException::class);
    expect(fn () => (new CollectionAccessPolicyValidator)->validate($app, $schema, ['version' => 1, 'bogus' => 1]))
        ->toThrow(ValidationException::class);
});

it('refuses a second level of inheritance (parent already inherits)', function (): void {
    [$app, $conversations, $schema] = apvFixture();
    // Make conversations itself inherit from something, then try to point messages at it.
    $workspaces = Collection::factory()->create(['app_id' => $app->id, 'name' => 'workspaces']);
    $conversations->update(['access_policy' => [
        'version' => 1,
        'parent' => ['field' => 'workspace_id', 'collection_id' => $workspaces->id, 'create_child' => 'read', 'child_read_acl' => 'reject'],
    ]]);

    (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1, 'parent' => ['field' => 'conversation_id'],
    ]);
})->throws(ValidationException::class);

it('refuses a parent relation whose on_delete is nullify (unsupported deletion semantics)', function (): void {
    [$app, , ] = apvFixture();
    // A nullify parent could orphan children into an unreadable, un-revocable state; only restrict
    // (keep the parent) and cascade (remove the children with it) have defined inheritance semantics.
    $schema = ['fields' => [
        ['name' => 'conversation_id', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one', 'required' => true, 'on_delete' => 'nullify'],
    ]];
    (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1, 'parent' => ['field' => 'conversation_id'],
    ]);
})->throws(ValidationException::class);

it('refuses manage:creator_and_acl until delegation is implemented (review F4 footgun)', function (): void {
    [$app, , $schema] = apvFixture();
    (new CollectionAccessPolicyValidator)->validate($app, $schema, [
        'version' => 1,
        'parent' => ['field' => 'conversation_id'],
        'manage' => 'creator_and_acl',
    ]);
})->throws(ValidationException::class);

it('refuses a collection naming itself as parent', function (): void {
    [$app, $conversations] = apvFixture();
    $selfSchema = ['fields' => [['name' => 'self_id', 'type' => 'relation', 'target_collection' => 'conversations', 'mode' => 'one', 'required' => true, 'on_delete' => 'restrict']]];
    (new CollectionAccessPolicyValidator)->validate($app, $selfSchema, [
        'version' => 1, 'parent' => ['field' => 'self_id'],
    ], selfCollectionId: $conversations->id);
})->throws(ValidationException::class);
