<?php

use App\Models\CollectionMigration;
use App\Models\User;
use App\Support\Schema\CollectionSchemaValidator;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| Relation on_delete is refused, not silently stored (A2, 1.1.2)
|--------------------------------------------------------------------------
|
| Up to 1.1.1 a relation field accepted `on_delete` restrict, nullify or cascade, stored
| it in the schema and showed it in the Dashboard (which wrote `restrict` by default),
| but deleting a target record never enforced any of them. Writing a non-null value is
| now a 422. A value already stored is left in the database untouched and is no longer
| returned, so no response claims a delete behaviour Core does not have.
*/

/**
 * @return array{0: App, 1: User}
 */
function onDeleteApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers', 'schema' => null]);

    return [$app, $owner];
}

/**
 * @return array<string, mixed>
 */
function onDeleteRelationField(array $overrides = []): array
{
    return [
        'name' => 'customer',
        'type' => 'relation',
        'target_collection' => 'customers',
        'mode' => 'one',
        ...$overrides,
    ];
}

/** A collection whose stored schema already carries on_delete, written past the API as 1.1.1 allowed. */
function onDeleteLegacyCollection(App $app, string $onDelete = 'cascade'): Collection
{
    return Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            onDeleteRelationField(['on_delete' => $onDelete]),
        ]],
    ]);
}

/**
 * The schema as the database holds it, not as the API presents it. Compared with toEqual:
 * PostgreSQL jsonb does not keep key order.
 */
function onDeleteStoredSchema(Collection $collection): array
{
    return json_decode((string) DB::table('collections')->where('id', $collection->id)->value('schema'), true);
}

test('creating a collection with any on_delete value is refused and nothing is stored', function (mixed $onDelete) {
    [$app, $owner] = onDeleteApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => ['fields' => [onDeleteRelationField(['on_delete' => $onDelete])]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'schema.fields.0.on_delete' => CollectionSchemaValidator::ON_DELETE_UNSUPPORTED_MESSAGE,
        ]);

    expect(Collection::query()->where('app_id', $app->id)->where('name', 'orders')->exists())->toBeFalse();
})->with(['restrict', 'nullify', 'cascade', 'unknown', true, 1]);

test('updating a schema to add any on_delete value is refused and the stored schema is kept', function (string $onDelete) {
    [$app, $owner] = onDeleteApp();
    $schema = ['fields' => [onDeleteRelationField()]];
    $orders = Collection::factory()->create(['app_id' => $app->id, 'name' => 'orders', 'schema' => $schema]);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", [
            'schema' => ['fields' => [onDeleteRelationField(['on_delete' => $onDelete])]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'schema.fields.0.on_delete' => CollectionSchemaValidator::ON_DELETE_UNSUPPORTED_MESSAGE,
        ]);

    expect(onDeleteStoredSchema($orders))->toEqual($schema)
        ->and(CollectionMigration::query()->where('collection_id', $orders->id)->exists())->toBeFalse();
})->with(['restrict', 'nullify', 'cascade']);

test('on_delete is refused on a non-relation field too', function () {
    [$app, $owner] = onDeleteApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'notes',
            'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'on_delete' => 'cascade']]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['schema.fields.0.on_delete']);
});

test('a relation field without on_delete, or with on_delete null, is accepted', function (array $field) {
    [$app, $owner] = onDeleteApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => ['fields' => [$field]],
        ])
        ->assertCreated()
        ->assertJsonPath('data.schema.fields.0.type', 'relation')
        ->assertJsonPath('data.schema.fields.0.target_collection', 'customers')
        ->assertJsonPath('data.schema.fields.0.mode', 'one')
        ->assertJsonMissingPath('data.schema.fields.0.on_delete');
})->with([
    'absent' => [onDeleteRelationField()],
    'null' => [onDeleteRelationField(['on_delete' => null])],
]);

test('a relation field without on_delete still validates and stores record references', function () {
    [$app, $owner] = onDeleteApp();
    $customers = Collection::query()->where('app_id', $app->id)->where('name', 'customers')->firstOrFail();
    $customer = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $customers->id]);

    $ordersId = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => ['fields' => [onDeleteRelationField(['required' => true])]],
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$ordersId}/records", ['data' => ['customer' => 999999]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['data.customer']);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$ordersId}/records", ['data' => ['customer' => $customer->id]])
        ->assertCreated()
        ->assertJsonPath('data.data.customer', $customer->id);
});

test('a stored on_delete is kept in the database but not returned by the API', function () {
    [$app, $owner] = onDeleteApp();
    $orders = onDeleteLegacyCollection($app, 'restrict');

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$orders->id}")
        ->assertOk()
        ->assertJsonPath('data.schema.fields.1.type', 'relation')
        ->assertJsonPath('data.schema.fields.1.target_collection', 'customers')
        ->assertJsonMissingPath('data.schema.fields.1.on_delete');

    $listed = collect($this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections")
        ->assertOk()
        ->json('data'))->firstWhere('id', $orders->id);

    expect($listed['schema']['fields'][1]['target_collection'])->toBe('customers')
        ->and($listed['schema']['fields'][1])->not->toHaveKey('on_delete');

    expect(onDeleteStoredSchema($orders)['fields'][1]['on_delete'])->toBe('restrict');
});

test('a collection with a stored on_delete can still be renamed without touching its schema', function () {
    [$app, $owner] = onDeleteApp();
    $orders = onDeleteLegacyCollection($app);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['name' => 'purchases'])
        ->assertOk()
        ->assertJsonPath('data.name', 'purchases');

    expect(onDeleteStoredSchema($orders)['fields'][1]['on_delete'])->toBe('cascade');
});

test('the schema read back from the API can be edited and saved, which drops the stored on_delete', function () {
    [$app, $owner] = onDeleteApp();
    $orders = onDeleteLegacyCollection($app);

    $schema = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$orders->id}")
        ->assertOk()
        ->json('data.schema');
    $schema['fields'][] = ['name' => 'notes', 'type' => 'text'];

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['schema' => $schema])
        ->assertOk()
        ->assertJsonPath('data.schema.fields.2.name', 'notes');

    expect(onDeleteStoredSchema($orders)['fields'][1])->not->toHaveKey('on_delete')
        ->and(onDeleteStoredSchema($orders)['fields'][1]['target_collection'])->toBe('customers');
});

test('resending a stored on_delete unchanged is refused with the message that says to remove it', function () {
    [$app, $owner] = onDeleteApp();
    $orders = onDeleteLegacyCollection($app);
    $stored = onDeleteStoredSchema($orders);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['schema' => $stored])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'schema.fields.1.on_delete' => CollectionSchemaValidator::ON_DELETE_UNSUPPORTED_MESSAGE,
        ]);

    expect(onDeleteStoredSchema($orders))->toEqual($stored);
});

test('deleting a target record neither restricts, nullifies nor cascades, whatever on_delete is stored', function (string $onDelete) {
    [$app, $owner] = onDeleteApp();
    $customers = Collection::query()->where('app_id', $app->id)->where('name', 'customers')->firstOrFail();
    $orders = onDeleteLegacyCollection($app, $onDelete);
    $customer = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $customers->id]);
    $order = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $orders->id,
        'data' => ['title' => 'First order', 'customer' => $customer->id],
    ]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$customers->id}/records/{$customer->id}")
        ->assertOk();

    expect(Record::query()->find($customer->id))->toBeNull()
        ->and(Record::query()->find($order->id))->not->toBeNull()
        ->and(Record::query()->find($order->id)->data['customer'])->toBe($customer->id);
})->with(['restrict', 'nullify', 'cascade']);
