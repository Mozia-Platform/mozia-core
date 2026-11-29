<?php

use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryParser;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * P2 -- a digit-leading field name is an ordinary object key on every engine.
 *
 * R6 made numeric keys first-class, and RecordQueryParser admits `10`, `9lives` and
 * `meta.10.a`. The MySQL family built `$.10`, a JSON path syntax error (MySQL 3143), so
 * filtering or sorting on such a field answered 500 there. Every member is now quoted
 * (`$."10"."a"`). A quoted member is an object key, never an array index -- which is what
 * PostgreSQL's `->'10'` already meant -- so `list.0` does not reach into an array anywhere.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);

    // A key '0' next to another key keeps `meta` an object: a lone 0..n-1 map would be
    // written as a list.
    $this->ids = [];
    foreach ([
        'ten' => ['10' => 'ten', '9lives' => 'cat', 'meta' => ['0' => 'zero', '10' => ['a' => 5]], 'list' => ['a', 'b']],
        'eleven' => ['10' => 'eleven', '9lives' => 'dog', 'meta' => ['0' => 'one', '10' => ['a' => 1]]],
        'number' => ['10' => 7, 'meta' => ['10' => ['a' => 9]]],
        'none' => ['other' => 1],
    ] as $label => $data) {
        $this->ids[$label] = Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $this->collection->id,
            'data' => $data,
        ])->id;
    }
});

/** @return array<int, int> record ids in the order returned */
function jpqIds(?array $where, ?string $order = 'id'): array
{
    $parsed = test()->parser->parseFromArray($where, $order);
    $dto = new QueryDTO(conditions: $parsed->conditions, orders: $parsed->orders, limit: 50);

    return test()->repository->query(test()->collection, $dto)['items']
        ->map(fn (Record $r) => $r->id)->values()->all();
}

/** @param array<int, string> $labels */
function jpqPick(array $labels): array
{
    return array_map(static fn (string $l): int => test()->ids[$l], $labels);
}

it('filters on a numeric top-level key', function (): void {
    expect(jpqIds(['10' => 'ten']))->toBe(jpqPick(['ten']))
        ->and(jpqIds(['10' => 7]))->toBe(jpqPick(['number']))
        ->and(jpqIds(['10' => ['$in' => ['eleven', 7]]]))->toBe(jpqPick(['eleven', 'number']))
        ->and(jpqIds(['10' => ['$gt' => 'f']]))->toBe(jpqPick(['ten']))
        ->and(jpqIds(['10' => ['$exists' => false]]))->toBe(jpqPick(['none']))
        ->and(jpqIds(['10' => ['$ne' => 'ten']]))->toBe(jpqPick(['eleven', 'number', 'none']));
});

it('filters on a digit-leading key', function (): void {
    expect(jpqIds(['9lives' => 'dog']))->toBe(jpqPick(['eleven']))
        ->and(jpqIds(['9lives' => ['$exists' => true]]))->toBe(jpqPick(['ten', 'eleven']));
});

it('filters through numeric members of a nested path', function (): void {
    expect(jpqIds(['meta.10.a' => ['$gt' => 4]]))->toBe(jpqPick(['ten', 'number']))
        ->and(jpqIds(['meta.0' => 'one']))->toBe(jpqPick(['eleven']))
        ->and(jpqIds(['meta.0' => ['$exists' => true]]))->toBe(jpqPick(['ten', 'eleven']));
});

it('treats a numeric member as an object key, never an array index', function (): void {
    // `list` is ["a", "b"]. PostgreSQL's ->'0' on an array is NULL; the quoted member is
    // the same on the MySQL family.
    expect(jpqIds(['list.0' => 'a']))->toBe([])
        ->and(jpqIds(['list.0' => ['$exists' => true]]))->toBe([]);
});

it('sorts on numeric and digit-leading keys', function (): void {
    // Numbers first, then strings in byte order, then the missing group by id (D4a). The
    // missing group stays last descending, its ids descending.
    expect(jpqIds(null, '10'))->toBe(jpqPick(['number', 'eleven', 'ten', 'none']))
        ->and(jpqIds(null, '-9lives'))->toBe(jpqPick(['eleven', 'ten', 'none', 'number']))
        ->and(jpqIds(null, 'meta.10.a'))->toBe(jpqPick(['eleven', 'ten', 'number', 'none']));
});

it('serves a numeric key through the API without an error', function (): void {
    $owner = \App\Models\User::query()->findOrFail($this->moziaApp->owner_id);
    $this->moziaApp->users()->attach($owner->id, ['role' => 'admin']);
    $where = urlencode(json_encode(['10' => ['$exists' => true]]));

    $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$this->moziaApp->id}/collections/{$this->collection->id}/records?where={$where}&order=-10&limit=2")
        ->assertOk()
        ->assertJsonPath('meta.total', 3)
        // Descending still lists the number before the strings (D4a).
        ->assertJsonPath('data.0.id', $this->ids['number'])
        ->assertJsonPath('data.1.id', $this->ids['ten']);
});
