<?php

/*
 * ADR 0001 — server-assigned authorship is immutable and applies to author-only policies.
 * (Independent review finding 2.) Create fills the author field from created_by and refuses a forged
 * value; update may not change it; a policy with an author but NO parent still pins the author.
 */

use App\Support\PrincipalDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Services\RecordService;

uses(RefreshDatabase::class);

function saaFixture(array $policy): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'posts',
        'app_user_permissions' => ['read' => true, 'create' => true, 'update' => true, 'delete' => true],
        'schema' => ['fields' => [
            ['name' => 'author_id', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one', 'required' => false],
            ['name' => 'body', 'type' => 'string', 'required' => false],
        ]],
        'access_policy' => $policy,
    ]);
    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    return [$app, $collection, $alice, $bob];
}

it('assigns the author from created_by for an AUTHOR-ONLY policy (no parent)', function (): void {
    // A collection that pins authorship without any parent derivation.
    [$app, $collection, $alice, $bob] = saaFixture([
        'version' => 1,
        'author' => ['expose' => true, 'field' => 'author_id'],
    ]);

    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $alice->id);

    // Omitting the author field: Core fills it from created_by.
    $record = app(RecordService::class)->create($app, $collection->fresh(), [
        'data' => ['body' => 'hi'],
    ], principal: $principal);
    expect($record->data['author_id'])->toBe($alice->id)
        ->and($record->created_by)->toBe($alice->id);

    // Forging a different author is refused (FIELD_SERVER_ASSIGNED), even with no parent.
    expect(fn () => app(RecordService::class)->create($app, $collection->fresh(), [
        'data' => ['author_id' => $bob->id, 'body' => 'x'],
    ], principal: $principal))->toThrow(ValidationException::class);
});

it('refuses changing the author field on update (FIELD_SERVER_ASSIGNED)', function (): void {
    [$app, $collection, $alice, $bob] = saaFixture([
        'version' => 1,
        'author' => ['expose' => true, 'field' => 'author_id'],
    ]);
    $principal = new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $alice->id);

    $record = app(RecordService::class)->create($app, $collection->fresh(), [
        'data' => ['author_id' => $alice->id, 'body' => 'v1'],
    ], principal: $principal);

    // Same author value is a no-op (accepted); a different one is refused.
    app(RecordService::class)->update($record->fresh(), ['data' => ['author_id' => $alice->id, 'body' => 'v2']], app: $app, collection: $collection->fresh(), principal: $principal);
    expect($record->fresh()->data['body'])->toBe('v2');

    expect(fn () => app(RecordService::class)->update($record->fresh(), ['data' => ['author_id' => $bob->id, 'body' => 'v3']], app: $app, collection: $collection->fresh(), principal: $principal))
        ->toThrow(ValidationException::class);
});
