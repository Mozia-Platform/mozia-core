<?php

use App\Contracts\QuotaServiceInterface;
use App\Exceptions\RelationDeleteRestrictedException;
use App\Models\CollectionMigration;
use App\Models\User;
use App\Services\NullQuotaService;
use App\Support\Schema\CollectionSchemaValidator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;

/*
|--------------------------------------------------------------------------
| Relation on_delete: no new rules, stored rules enforced as restrict (A2, 1.1.2)
|--------------------------------------------------------------------------
|
| Up to 1.1.1 a relation field accepted `on_delete` restrict, nullify or cascade, stored
| it and showed it in the Dashboard (which wrote `restrict` by default), and deleting a
| target never enforced any of them. In 1.1.2:
|
| - a new or changed non-null value is refused (422); a stored one may be sent back
|   unchanged on the same relation (same name and target), and null/absent removes it;
| - stored values are returned by the API as they are;
| - every stored rule is enforced as restrict: deleting a record that a live record
|   references through a ruled field is refused (409 RELATION_DELETE_RESTRICTED), and
|   so is deleting a collection whose live records are referenced that way from another
|   collection. Nullify and cascade are never performed.
|
| Concurrency is covered by what one process can show: the delete takes FOR UPDATE on
| the target before it looks for references, writes through a ruled field take FOR
| SHARE on their targets (in id order, interleaved with FOR UPDATE on the record being
| updated), and a target that disappears between validation and the write is refused
| exactly as a missing one. That the two lock modes serialise a real concurrent delete
| and write is the engine's row-lock behaviour; observing it needs two connections and
| is not provable here (DB-9, RestrictDeleteIsolationTest).
|
| Engine-neutral (Core 1.2.0, DB-8): the reference check is the dialect's SQL on every
| engine, and the helpers read each grammar's quoting and lock spelling.
*/

/**
 * @return array{0: App, 1: User, 2: Collection}
 */
function odlApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $customers = Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers', 'schema' => null]);

    return [$app, $owner, $customers];
}

/**
 * @return array<string, mixed>
 */
function odlField(array $overrides = []): array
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
function odlLegacy(App $app, string $rule = 'restrict', string $mode = 'one'): Collection
{
    return Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            odlField(['mode' => $mode, 'on_delete' => $rule]),
        ]],
    ]);
}

/**
 * The schema as the database holds it, not as the API presents it. Compared with toEqual:
 * PostgreSQL jsonb does not keep key order.
 */
function odlStored(Collection $collection): array
{
    return json_decode((string) DB::table('collections')->where('id', $collection->id)->value('schema'), true);
}

/** A record written past the API, as data stored before 1.1.2 may be. */
function odlRecord(App $app, Collection $collection, array $data = []): Record
{
    return Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => $data]);
}

function odlRecordUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * Every SQL statement run while $run runs, lowercased, in order.
 *
 * @return array<int, string>
 */
function odlCapture(callable $run): array
{
    $statements = [];
    $listening = true;

    DB::listen(function (QueryExecuted $query) use (&$statements, &$listening): void {
        if ($listening) {
            $statements[] = strtolower($query->sql);
        }
    });

    $run();
    $listening = false;

    return $statements;
}

/** The records table as this connection's grammar quotes it, lowercased. */
function odlTable(string $table = 'records'): string
{
    return strtolower(DB::connection()->getQueryGrammar()->wrapTable($table));
}

/** How this connection's grammar spells a shared row lock. */
function odlShare(): string
{
    return DB::connection()->getDriverName() === 'pgsql' ? ' for share' : ' lock in share mode';
}

/** A fragment every reference-check statement carries on this engine (DB-8). */
function odlReferenceCheck(): string
{
    return DB::connection()->getDriverName() === 'pgsql' ? 'jsonb_array_elements' : 'json_table';
}

/** Index of the first statement containing every needle, or null. */
function odlFirst(array $statements, string ...$needles): ?int
{
    foreach ($statements as $index => $sql) {
        if (array_filter($needles, fn (string $needle): bool => ! str_contains($sql, $needle)) === []) {
            return $index;
        }
    }

    return null;
}

/**
 * The row locks taken on records, in order: 'update' or 'share'.
 *
 * @return array<int, string>
 */
function odlRecordLocks(array $statements): array
{
    $locks = [];

    foreach ($statements as $sql) {
        if (! str_contains($sql, odlTable())) {
            continue;
        }

        if (str_contains($sql, ' for update')) {
            $locks[] = 'update';
        } elseif (str_contains($sql, odlShare())) {
            $locks[] = 'share';
        }
    }

    return $locks;
}

/*
|--------------------------------------------------------------------------
| Schema writes
|--------------------------------------------------------------------------
*/

test('creating a collection with any on_delete value is refused and nothing is stored', function (mixed $onDelete) {
    [$app, $owner] = odlApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => ['fields' => [odlField(['on_delete' => $onDelete])]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'schema.fields.0.on_delete' => CollectionSchemaValidator::ON_DELETE_UNSUPPORTED_MESSAGE,
        ]);

    expect(Collection::query()->where('app_id', $app->id)->where('name', 'orders')->exists())->toBeFalse();
})->with(['restrict', 'nullify', 'cascade', 'unknown', true, 1]);

test('updating a schema to add any on_delete value is refused and the stored schema is kept', function (string $onDelete) {
    [$app, $owner] = odlApp();
    $schema = ['fields' => [odlField()]];
    $orders = Collection::factory()->create(['app_id' => $app->id, 'name' => 'orders', 'schema' => $schema]);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", [
            'schema' => ['fields' => [odlField(['on_delete' => $onDelete])]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'schema.fields.0.on_delete' => CollectionSchemaValidator::ON_DELETE_UNSUPPORTED_MESSAGE,
        ]);

    expect(odlStored($orders))->toEqual($schema)
        ->and(CollectionMigration::query()->where('collection_id', $orders->id)->exists())->toBeFalse();
})->with(['restrict', 'nullify', 'cascade']);

test('on_delete is refused on a non-relation field too', function () {
    [$app, $owner] = odlApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'notes',
            'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'on_delete' => 'cascade']]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['schema.fields.0.on_delete']);
});

test('a relation field without on_delete, or with on_delete null, is accepted', function (array $field) {
    [$app, $owner] = odlApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => ['fields' => [$field]],
        ])
        ->assertCreated()
        ->assertJsonPath('data.schema.fields.0.type', 'relation')
        ->assertJsonPath('data.schema.fields.0.target_collection', 'customers')
        ->assertJsonPath('data.schema.fields.0.mode', 'one')
        ->assertJsonPath('data.schema.fields.0.on_delete', null);
})->with([
    'absent' => [odlField()],
    'null' => [odlField(['on_delete' => null])],
]);

test('a relation field without on_delete still validates and stores record references', function () {
    [$app, $owner, $customers] = odlApp();
    $customer = odlRecord($app, $customers);

    $ordersId = $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'orders',
            'schema' => ['fields' => [odlField(['required' => true])]],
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

test('a stored on_delete is returned by the API as it is stored', function () {
    [$app, $owner] = odlApp();
    $orders = odlLegacy($app, 'restrict');

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$orders->id}")
        ->assertOk()
        ->assertJsonPath('data.schema.fields.1.target_collection', 'customers')
        ->assertJsonPath('data.schema.fields.1.on_delete', 'restrict');

    $listed = collect($this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections")
        ->assertOk()
        ->json('data'))->firstWhere('id', $orders->id);

    expect($listed['schema']['fields'][1]['on_delete'])->toBe('restrict')
        ->and(odlStored($orders)['fields'][1]['on_delete'])->toBe('restrict');
});

test('a collection with a stored on_delete can still be renamed without touching its schema', function () {
    [$app, $owner] = odlApp();
    $orders = odlLegacy($app, 'cascade');

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['name' => 'purchases'])
        ->assertOk()
        ->assertJsonPath('data.name', 'purchases');

    expect(odlStored($orders)['fields'][1]['on_delete'])->toBe('cascade');
});

test('the schema read back from the API can be edited and saved, and keeps its stored rule', function (string $rule) {
    [$app, $owner] = odlApp();
    $orders = odlLegacy($app, $rule);

    $schema = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$orders->id}")
        ->assertOk()
        ->json('data.schema');
    $schema['fields'][] = ['name' => 'notes', 'type' => 'text'];

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['schema' => $schema])
        ->assertOk()
        ->assertJsonPath('data.schema.fields.1.on_delete', $rule)
        ->assertJsonPath('data.schema.fields.2.name', 'notes');

    expect(odlStored($orders)['fields'][1]['on_delete'])->toBe($rule)
        ->and(odlStored($orders)['fields'][1]['target_collection'])->toBe('customers');
})->with(['restrict', 'nullify', 'cascade']);

test('resending the stored schema unchanged is accepted and changes nothing', function () {
    [$app, $owner] = odlApp();
    $orders = odlLegacy($app, 'cascade');
    $stored = odlStored($orders);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['schema' => $stored])
        ->assertOk();

    expect(odlStored($orders))->toEqual($stored);
});

test('a stored rule cannot be changed, moved to another target, kept off a relation or carried to another field', function (array $change) {
    [$app, $owner] = odlApp();
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'vendors', 'schema' => null]);
    $orders = odlLegacy($app, 'cascade');
    $stored = odlStored($orders);

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            odlField(['on_delete' => 'cascade', ...$change]),
        ]]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'schema.fields.1.on_delete' => CollectionSchemaValidator::ON_DELETE_UNSUPPORTED_MESSAGE,
        ]);

    expect(odlStored($orders))->toEqual($stored);
})->with([
    'another rule' => [['on_delete' => 'restrict']],
    'another target' => [['target_collection' => 'vendors']],
    'no longer a relation' => [['type' => 'string']],
    'a renamed field' => [['name' => 'buyer']],
]);

test('removing a stored rule, with null or by leaving it out, is accepted and ends the protection', function (bool $sendNull) {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    $order = odlRecord($app, $orders, ['title' => 'first', 'customer' => $customer->id]);

    $field = $sendNull ? odlField(['on_delete' => null]) : odlField();

    $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$orders->id}", ['schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            $field,
        ]]])
        ->assertOk()
        ->assertJsonPath('data.schema.fields.1.on_delete', null);

    expect(odlStored($orders)['fields'][1]['on_delete'] ?? null)->toBeNull();

    // Without the rule a delete is the plain soft delete it always was: the reference stays.
    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertOk();

    expect(Record::query()->find($customer->id))->toBeNull()
        ->and($order->fresh()->data['customer'])->toBe($customer->id);
})->with(['null' => [true], 'absent' => [false]]);

/*
|--------------------------------------------------------------------------
| Record delete
|--------------------------------------------------------------------------
*/

test('deleting a referenced target is refused for every stored rule, mode and id form', function (string $rule, string $shape) {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, $rule, str_starts_with($shape, 'many') ? 'many' : 'one');
    $customer = odlRecord($app, $customers);
    $value = match ($shape) {
        'one, integer' => $customer->id,
        'one, numeric string' => (string) $customer->id,
        'many, integers' => [$customer->id + 1000000, $customer->id],
        'many, numeric strings' => [(string) ($customer->id + 1000000), (string) $customer->id],
    };
    $order = odlRecord($app, $orders, ['title' => 'first', 'customer' => $value]);

    $response = $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertStatus(409);

    expect($response->json())->toEqual([
        'success' => false,
        'message' => RelationDeleteRestrictedException::forRecord()->getMessage(),
        'code' => RelationDeleteRestrictedException::ERROR_CODE,
    ])
        // Generic: no collection or field name, no referencing record id, content or count.
        ->and($response->json('message'))->not->toMatch('/\d/');

    // Nothing was deleted, nullified or cascaded.
    expect(Record::query()->find($customer->id))->not->toBeNull()
        ->and($order->fresh()->data['customer'])->toBe($value);
})->with(['restrict', 'nullify', 'cascade'])
    ->with(['one, integer', 'one, numeric string', 'many, integers', 'many, numeric strings']);

test('any value the relation resolver reads as the target id protects it', function (string $form) {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    $id = (int) $customer->id;
    $value = match ($form) {
        'zero-padded string' => "0{$id}",
        'decimal string' => "{$id}.0",
        'exponent string' => "{$id}e0",
        'fractional number' => $id + 0.5,
    };
    odlRecord($app, $orders, ['title' => 'first', 'customer' => $value]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertStatus(409)
        ->assertJsonPath('code', 'RELATION_DELETE_RESTRICTED');
})->with(['zero-padded string', 'decimal string', 'exponent string', 'fractional number']);

test('a stored object keyed exactly "0".."n-1" protects the targets it lists, in either order (PGC-11)', function (string $order) {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict', 'many');
    $customer = odlRecord($app, $customers);
    $other = odlRecord($app, $customers);
    $json = $order === 'in order'
        ? sprintf('{"0": %d, "1": %d}', $other->id, $customer->id)
        : sprintf('{"1": %d, "0": %d}', $customer->id, $other->id);

    // Written as a row stored before 1.2.0 may be: past the API, as raw JSON.
    DB::table('records')->insert([
        'app_id' => $app->id,
        'collection_id' => $orders->id,
        'data' => '{"title": "legacy", "customer": '.$json.'}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertStatus(409)
        ->assertJsonPath('code', 'RELATION_DELETE_RESTRICTED');

    expect(Record::query()->find($customer->id))->not->toBeNull();
})->with(['in order', 'out of order']);

test('a string led by a tab and a newline still protects its target (DB-8b)', function (string $padding) {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'padded', 'customer' => $padding.$customer->id]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertStatus(409)
        ->assertJsonPath('code', 'RELATION_DELETE_RESTRICTED');

    expect(Record::query()->find($customer->id))->not->toBeNull();
})->with([
    // Keyed: an unkeyed value becomes the test name, and a raw vertical tab or form feed
    // there is not allowed in XML 1.0, which made junit.xml unreadable (F1).
    'tab, newline' => ["\t\n"],
    'newline, tab' => ["\n\t"],
    'vertical tab, form feed, space' => ["\x0B\f "],
]);

test('a string padded with a Unicode space names no target, and checking it is no 500 (PGC-12)', function (string $space) {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'spaced', 'customer' => $space.$customer->id]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertOk();

    expect(Record::query()->find($customer->id))->toBeNull();
})->with(["\u{2003}", "\u{00A0}", "\u{3000}"]);

test('an unreferenced target is deleted as before, and values that name no target do not count', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict', 'many');
    $customer = odlRecord($app, $customers);
    $other = odlRecord($app, $customers);
    $id = (int) $customer->id;

    foreach ([
        $other->id,
        [$other->id],
        (string) $other->id,
        $id * 10 + 1,
        'not a number',
        "{$id}abc",
        null,
        true,
        ['id' => $id],
        [[$id]],
    ] as $value) {
        odlRecord($app, $orders, ['title' => (string) $id, 'customer' => $value]);
    }

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertOk();

    expect(Record::query()->find($customer->id))->toBeNull()
        ->and(Record::query()->find($other->id))->not->toBeNull();
});

test('a soft-deleted referencing record does not block the delete', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'gone', 'customer' => $customer->id])->delete();

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertOk();

    expect(Record::query()->find($customer->id))->toBeNull();
});

test('in a self-referencing collection a record that only references itself can be deleted', function () {
    [$app, $owner] = odlApp();
    $people = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'people',
        'schema' => ['fields' => [
            ['name' => 'manager', 'type' => 'relation', 'target_collection' => 'people', 'mode' => 'one', 'on_delete' => 'restrict'],
        ]],
    ]);
    $solo = odlRecord($app, $people);
    $solo->update(['data' => ['manager' => $solo->id]]);
    $boss = odlRecord($app, $people);
    odlRecord($app, $people, ['manager' => $boss->id]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $people, $solo))
        ->assertOk();

    $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $people, $boss))
        ->assertStatus(409)
        ->assertJsonPath('message', RelationDeleteRestrictedException::forRecord()->getMessage());
});

test('without a stored rule targeting the collection a delete takes only its own record lock and leaves references as before', function () {
    [$app, $owner] = odlApp();
    // A rule exists in the app, but it targets customers, not vendors.
    odlLegacy($app, 'restrict');
    $vendors = Collection::factory()->create(['app_id' => $app->id, 'name' => 'vendors', 'schema' => null]);
    $supplies = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'supplies',
        'schema' => ['fields' => [['name' => 'vendor', 'type' => 'relation', 'target_collection' => 'vendors', 'mode' => 'one']]],
    ]);
    $vendor = odlRecord($app, $vendors);
    $supply = odlRecord($app, $supplies, ['vendor' => $vendor->id]);

    $statements = odlCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $vendors, $vendor))
        ->assertOk());

    // The one lock is the delete's own (5.7: the caller's delete authorization is
    // re-checked on the locked row); no rule, so no reference check and no other lock.
    expect(odlRecordLocks($statements))->toBe(['update'])
        ->and(Record::query()->find($vendor->id))->toBeNull()
        ->and($supply->fresh()->data['vendor'])->toBe($vendor->id);
});

/*
|--------------------------------------------------------------------------
| Collection delete
|--------------------------------------------------------------------------
*/

test('deleting a collection whose live records are referenced through a stored rule is refused', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'nullify');
    $customer = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'first', 'customer' => (string) $customer->id]);

    $statements = odlCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$customers->id}")
        ->assertStatus(409)
        ->assertJsonPath('code', 'RELATION_DELETE_RESTRICTED')
        ->assertJsonPath('message', RelationDeleteRestrictedException::forCollection()->getMessage()));

    expect(Collection::query()->whereKey($customers->id)->exists())->toBeTrue()
        ->and(Record::query()->find($customer->id))->not->toBeNull();

    // The collection's records are locked before references are looked for.
    $lockedAt = odlFirst($statements, odlTable(), ' for update');
    $checkedAt = odlFirst($statements, odlReferenceCheck());

    expect($lockedAt)->not->toBeNull()
        ->and($checkedAt)->not->toBeNull()
        ->and($lockedAt)->toBeLessThan($checkedAt);
});

test('a collection referenced only by deleted records, or only through dangling ids, can be deleted', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $live = odlRecord($app, $customers);
    $gone = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'deleted order', 'customer' => $live->id])->delete();
    odlRecord($app, $orders, ['title' => 'dangling', 'customer' => $gone->id]);
    $gone->delete();

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$customers->id}")
        ->assertOk();

    expect(Collection::query()->whereKey($customers->id)->exists())->toBeFalse();
});

test('a collection that holds the rule, or that only references itself, can be deleted', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'first', 'customer' => $customer->id]);
    $people = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'people',
        'schema' => ['fields' => [
            ['name' => 'manager', 'type' => 'relation', 'target_collection' => 'people', 'mode' => 'one', 'on_delete' => 'cascade'],
        ]],
    ]);
    $boss = odlRecord($app, $people);
    odlRecord($app, $people, ['manager' => $boss->id]);

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$orders->id}")
        ->assertOk();

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$people->id}")
        ->assertOk();

    expect(Collection::query()->whereKey($orders->id)->exists())->toBeFalse()
        ->and(Collection::query()->whereKey($people->id)->exists())->toBeFalse()
        ->and(Record::query()->find($customer->id))->not->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Concurrency: the locks, and a target that vanishes under the write
|--------------------------------------------------------------------------
*/

test('a record delete locks the target FOR UPDATE before it looks for references', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);
    odlRecord($app, $orders, ['title' => 'first', 'customer' => $customer->id]);

    $statements = odlCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->deleteJson(odlRecordUrl($app, $customers, $customer))
        ->assertStatus(409));

    $lockedAt = odlFirst($statements, odlTable(), ' for update');
    $checkedAt = odlFirst($statements, odlReferenceCheck());

    // The delete's own lock (5.7), then A2's on the same row, which it already holds.
    expect(odlRecordLocks($statements))->toBe(['update', 'update'])
        ->and($lockedAt)->not->toBeNull()
        ->and($checkedAt)->not->toBeNull()
        ->and($lockedAt)->toBeLessThan($checkedAt);
});

test('creating a record through a ruled relation locks its target FOR SHARE before the insert', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);

    $statements = odlCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->postJson(odlRecordUrl($app, $orders), ['data' => ['title' => 'first', 'customer' => $customer->id]])
        ->assertCreated());

    $lockedAt = odlFirst($statements, odlTable(), odlShare());
    $insertedAt = odlFirst($statements, 'insert into '.odlTable());

    expect(odlRecordLocks($statements))->toBe(['share'])
        ->and($lockedAt)->not->toBeNull()
        ->and($insertedAt)->not->toBeNull()
        ->and($lockedAt)->toBeLessThan($insertedAt);
});

test('creating a record through a relation without a rule takes no lock', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string'], odlField()]],
    ]);
    $customer = odlRecord($app, $customers);

    $statements = odlCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->postJson(odlRecordUrl($app, $orders), ['data' => ['title' => 'first', 'customer' => $customer->id]])
        ->assertCreated());

    expect(odlRecordLocks($statements))->toBe([]);
});

test('updating a record through a ruled relation takes its locks in id order', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict', 'many');
    // Ids come from one sequence: $low < $order < $high.
    $low = odlRecord($app, $customers);
    $order = odlRecord($app, $orders, ['title' => 'first', 'customer' => [$low->id]]);
    $high = odlRecord($app, $customers);

    $statements = odlCapture(fn () => $this->actingAs($owner, 'sanctum')
        ->putJson(odlRecordUrl($app, $orders, $order), ['data' => ['customer' => [$high->id, $low->id]]])
        ->assertOk());

    // FOR SHARE on the lower target, FOR UPDATE on the record itself, FOR SHARE on the
    // higher target: one global order, so two writers pointing records at each other
    // wait for one another instead of deadlocking.
    expect(odlRecordLocks($statements))->toBe(['share', 'update', 'share'])
        ->and($order->fresh()->data['customer'])->toBe([$high->id, $low->id]);
});

test('a target deleted after validation but before the write is refused exactly like a missing one', function () {
    [$app, $owner, $customers] = odlApp();
    $orders = odlLegacy($app, 'restrict');
    $customer = odlRecord($app, $customers);

    // The quota guard runs inside the write's transaction, after validation and before
    // the target lock: the one point where a single process can play a concurrent delete.
    $quota = new class extends NullQuotaService
    {
        public ?Closure $duringWrite = null;

        public function guardRecordCreation(App $app): ?array
        {
            if ($this->duringWrite !== null) {
                ($this->duringWrite)();
            }

            return null;
        }
    };
    app()->instance(QuotaServiceInterface::class, $quota);
    app()->forgetInstance(RecordService::class);

    $quota->duringWrite = fn () => Record::query()->whereKey($customer->id)->delete();
    $raced = $this->actingAs($owner, 'sanctum')
        ->postJson(odlRecordUrl($app, $orders), ['data' => ['title' => 'first', 'customer' => $customer->id]]);

    $quota->duringWrite = null;
    $customer->delete();
    $missing = $this->actingAs($owner, 'sanctum')
        ->postJson(odlRecordUrl($app, $orders), ['data' => ['title' => 'first', 'customer' => $customer->id]]);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.customer' => ['The customer relation references missing records in customers.']]);
    $raced->assertStatus(422);

    expect($raced->getContent())->toBe($missing->getContent())
        ->and(Record::query()->withTrashed()->where('collection_id', $orders->id)->count())->toBe(0);
});

/*
|--------------------------------------------------------------------------
| F6 is unchanged on ruled relations
|--------------------------------------------------------------------------
*/

test('for an app user an unreadable target on a ruled relation still answers exactly like a missing one', function () {
    $app = App::factory()->create();
    $all = ['create' => true, 'read' => true, 'update' => true, 'delete' => true];
    $customers = Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers', 'app_user_permissions' => $all, 'schema' => null]);
    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'app_user_permissions' => $all,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string'], odlField(['on_delete' => 'restrict'])]],
    ]);
    $alice = AppUser::factory()->create(['app_id' => $app->id]);
    $carol = AppUser::factory()->create(['app_id' => $app->id]);
    $hidden = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $customers->id,
        'created_by' => $alice->id,
        'data' => ['name' => 'alice only'],
        'acl' => ['read' => ['app_users' => [$alice->id]], 'write' => ['app_users' => [$alice->id]]],
    ]);
    $missingId = (int) Record::query()->withTrashed()->max('id') + 1000;

    $token = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $carol->id,
        'token_hash' => AppSession::hashToken($token),
        'expires_at' => now()->addDay(),
    ]);
    $headers = ['X-Mozia-Session-Token' => $token];

    $unreadable = $this->postJson(odlRecordUrl($app, $orders), ['data' => ['title' => 'x', 'customer' => $hidden->id]], $headers);
    $missing = $this->postJson(odlRecordUrl($app, $orders), ['data' => ['title' => 'x', 'customer' => $missingId]], $headers);

    $missing->assertStatus(422)
        ->assertJsonPath('errors', ['data.customer' => ['The customer relation references missing records in customers.']]);
    expect($unreadable->getContent())->toBe($missing->getContent());
});
