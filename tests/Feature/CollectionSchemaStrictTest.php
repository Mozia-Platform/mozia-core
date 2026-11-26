<?php

use App\Models\CollectionMigration;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/*
|--------------------------------------------------------------------------
| schema.strict survives the collection API
|--------------------------------------------------------------------------
|
| RecordSchemaValidator rejects fields outside the schema when the collection's
| schema has `strict: true`, and the docs tell clients to set it. But the create and
| update requests had no rule for `schema.strict`, and `validated()` keeps only the
| keys it has rules for, so the flag was silently dropped: a "strict" collection
| accepted anything. It is now accepted as a nullable boolean and stored with the
| schema. Absent still means not strict, and a schema without it is stored as sent.
*/

/**
 * @return array{0: App, 1: User}
 */
function strictApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    return [$app, $owner];
}

function strictFields(): array
{
    return [
        ['name' => 'title', 'type' => 'string', 'required' => true],
    ];
}

function strictCreate(App $app, User $owner, array $schema, string $name = 'notes'): TestResponse
{
    return test()->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", ['name' => $name, 'schema' => $schema]);
}

function strictRecord(App $app, User $owner, int $collectionId, array $data): TestResponse
{
    return test()->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collectionId}/records", ['data' => $data]);
}

test('a collection created with strict: true keeps the flag and rejects unknown fields', function () {
    [$app, $owner] = strictApp();

    $created = strictCreate($app, $owner, ['strict' => true, 'fields' => strictFields()])
        ->assertCreated()
        ->assertJsonPath('data.schema.strict', true);
    $id = $created->json('data.id');

    expect(Collection::query()->find($id)->schema['strict'] ?? null)->toBeTrue();

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$id}")
        ->assertOk()
        ->assertJsonPath('data.schema.strict', true);

    strictRecord($app, $owner, $id, ['title' => 'Hello', 'unknown_field' => 'x'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['data.unknown_field'], 'errors');

    $record = strictRecord($app, $owner, $id, ['title' => 'Hello'])->assertCreated();
    $recordId = $record->json('data.id');

    foreach (['putJson', 'patchJson'] as $method) {
        $this->actingAs($owner, 'sanctum')
            ->{$method}("/api/apps/{$app->id}/collections/{$id}/records/{$recordId}", [
                'data' => ['unknown_field' => 'x'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['data.unknown_field'], 'errors');
    }
});

test('strict: false accepts unknown fields', function () {
    [$app, $owner] = strictApp();

    $id = strictCreate($app, $owner, ['strict' => false, 'fields' => strictFields()])
        ->assertCreated()
        ->assertJsonPath('data.schema.strict', false)
        ->json('data.id');

    strictRecord($app, $owner, $id, ['title' => 'Hello', 'unknown_field' => 'x'])->assertCreated();
});

test('a schema without strict is stored as sent and accepts unknown fields', function () {
    [$app, $owner] = strictApp();
    $schema = ['fields' => strictFields()];

    $id = strictCreate($app, $owner, $schema)->assertCreated()->json('data.id');

    expect(Collection::query()->find($id)->schema)->toBe($schema)
        ->and(CollectionMigration::query()->where('collection_id', $id)->first()->schema_after)->toBe($schema);

    strictRecord($app, $owner, $id, ['title' => 'Hello', 'unknown_field' => 'x'])->assertCreated();
});

test('strict must be a boolean', function () {
    [$app, $owner] = strictApp();

    strictCreate($app, $owner, ['strict' => 'very', 'fields' => strictFields()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['schema.strict'], 'errors');

    expect(Collection::query()->where('app_id', $app->id)->count())->toBe(0);
});

test('turning strict on through an update takes effect and is recorded in the schema history', function () {
    [$app, $owner] = strictApp();
    $id = strictCreate($app, $owner, ['strict' => false, 'fields' => strictFields()])
        ->assertCreated()
        ->json('data.id');

    strictRecord($app, $owner, $id, ['title' => 'Before', 'extra' => 1])->assertCreated();

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$id}", [
            'schema' => ['strict' => true, 'fields' => strictFields()],
            'migration_description' => 'Lock the schema',
        ])
        ->assertOk()
        ->assertJsonPath('data.schema.strict', true);

    strictRecord($app, $owner, $id, ['title' => 'After', 'extra' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['data.extra'], 'errors');

    $history = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$id}/migrations")
        ->assertOk();

    expect($history->json('data.0.version'))->toBe(2)
        ->and($history->json('data.0.description'))->toBe('Lock the schema')
        ->and($history->json('data.0.schema_before.strict'))->toBeFalse()
        ->and($history->json('data.0.schema_after.strict'))->toBeTrue()
        ->and($history->json('data.1.schema_after.strict'))->toBeFalse();

    // Rolling back restores the earlier, non-strict schema.
    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$id}/migrations/rollback")
        ->assertOk()
        ->assertJsonPath('data.schema.strict', false);

    strictRecord($app, $owner, $id, ['title' => 'Rolled back', 'extra' => 1])->assertCreated();
});

test('turning strict off through an update lets unknown fields through again', function () {
    [$app, $owner] = strictApp();
    $id = strictCreate($app, $owner, ['strict' => true, 'fields' => strictFields()])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$id}", [
            'schema' => ['strict' => false, 'fields' => strictFields()],
        ])
        ->assertOk()
        ->assertJsonPath('data.schema.strict', false);

    strictRecord($app, $owner, $id, ['title' => 'Hello', 'extra' => 1])->assertCreated();
});

test('an existing collection stored without the key is unchanged by an update that does not touch its schema', function () {
    [$app, $owner] = strictApp();
    $schema = ['fields' => strictFields()];
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'legacy', 'schema' => $schema]);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}", ['name' => 'legacy_renamed'])
        ->assertOk();

    expect($collection->refresh()->schema)->toBe($schema)
        ->and(CollectionMigration::query()->where('collection_id', $collection->id)->count())->toBe(0);

    strictRecord($app, $owner, $collection->id, ['title' => 'Hello', 'extra' => 1])->assertCreated();
});
