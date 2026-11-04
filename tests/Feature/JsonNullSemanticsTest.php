<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-NULL-01 -- explicit JSON null, a missing field and a value are three states.
 *
 * Approved contract:
 *
 *                        $eq: null   $ne: null   $exists: true   $exists: false
 *   present, non-null      false       true          true            false
 *   present, JSON null     true        false         true            false
 *   missing                false       false         false           true
 *
 * Before this, `$eq: null` matched nothing at all and `$ne: null` returned precisely the
 * JSON-null and missing records -- the inverse of its meaning -- because the operand fell
 * to an untyped `extract = ?` with a NULL binding. `extract = NULL` is unknown, NOT unknown
 * is unknown, so only the null/missing disjunct could match.
 *
 * The missing-field rule for the NULL operand departs from how $ne treats a missing field
 * for every other operand, where missing still satisfies $ne. That is deliberate and
 * scoped: a field that is not there is neither equal to null nor unequal to it, and
 * `$exists: false` is the question that asks about absence. The non-null behaviour is
 * unchanged and is asserted below so it cannot drift.
 *
 * Field-queryability is not re-asserted here: the query security parity group already drives a
 * hidden field through `?where=` and `?order=` on all four engines and expects 422, and
 * that gate runs before any expression this change touches.
 *
 * Record ids throughout. The three states are one record apart, so a count cannot tell
 * "found the null" from "found something else".
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

/** @return array<string, int> */
function nsSeed(): array
{
    $rows = [
        'jsonNull' => ['v' => null],
        'absent' => ['other' => 1],
        'str' => ['v' => 'John'],
        'emptyStr' => ['v' => ''],
        'num' => ['v' => 9],
        'zero' => ['v' => 0],
        'boolTrue' => ['v' => true],
        'boolFalse' => ['v' => false],
        'arr' => ['v' => [1, 2]],
        'obj' => ['v' => ['a' => 1]],
        'emptyArr' => ['v' => []],
    ];

    $ids = [];
    foreach ($rows as $label => $data) {
        $ids[$label] = Record::query()->create([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => $data,
        ])->id;
    }

    return $ids;
}

/** @return array<int, int> */
function nsMatch(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

/** @param array<int, string> $labels */
function nsIds(array $ids, array $labels): array
{
    $picked = array_map(static fn (string $l): int => $ids[$l], $labels);
    sort($picked);

    return $picked;
}

it('matches only the explicit JSON null for $eq null', function (): void {
    $ids = nsSeed();

    // Falsy-but-present values are the trap: '', 0, false and [] are NOT null and must
    // not be swept in by an expression that tests emptiness instead of type.
    expect(nsMatch(['v' => null]))->toBe(nsIds($ids, ['jsonNull']));
});

it('matches only present non-null values for $ne null', function (): void {
    $ids = nsSeed();

    // Everything present except the JSON null. Notably NOT the missing record, which is
    // where this departs from $ne with any other operand.
    expect(nsMatch(['v' => ['$ne' => null]]))->toBe(nsIds($ids, [
        'str', 'emptyStr', 'num', 'zero', 'boolTrue', 'boolFalse', 'arr', 'obj', 'emptyArr',
    ]));
});

it('keeps $eq null and $ne null disjoint, and excludes the missing field from both', function (): void {
    $ids = nsSeed();

    $eq = nsMatch(['v' => null]);
    $ne = nsMatch(['v' => ['$ne' => null]]);

    // Stated as the invariant rather than two lists: the two must not overlap, and the
    // missing record must appear in neither. Together they are the collection minus
    // `absent`, which is what makes "missing is false on both sides" observable.
    expect(array_intersect($eq, $ne))->toBe([])
        ->and($eq)->not->toContain($ids['absent'])
        ->and($ne)->not->toContain($ids['absent'])
        ->and(array_values(array_unique(array_merge($eq, $ne))))
        ->toHaveCount(count($ids) - 1);
});

it('leaves $exists semantics exactly as FIX-QUERY-C1 left them', function (): void {
    $ids = nsSeed();
    $all = array_keys($ids);

    expect(nsMatch(['v' => ['$exists' => true]]))
        ->toBe(nsIds($ids, array_values(array_diff($all, ['absent']))))
        ->and(nsMatch(['v' => ['$exists' => false]]))->toBe(nsIds($ids, ['absent']));
});

it('does not change $ne for a non-null scalar operand', function (): void {
    $ids = nsSeed();
    $all = array_keys($ids);

    // The scope rule, pinned. For any operand other than null, a JSON null and a missing
    // field BOTH still satisfy $ne. If this moved, the fix reached further than approved.
    expect(nsMatch(['v' => ['$ne' => 'John']]))
        ->toBe(nsIds($ids, array_values(array_diff($all, ['str']))))
        ->and(nsMatch(['v' => ['$ne' => 9]]))
        ->toBe(nsIds($ids, array_values(array_diff($all, ['num']))))
        ->and(nsMatch(['v' => ['$ne' => true]]))
        ->toBe(nsIds($ids, array_values(array_diff($all, ['boolTrue']))));
});

it('leaves typed equality and mixed-type operators unchanged', function (): void {
    $ids = nsSeed();

    expect(nsMatch(['v' => 'John']))->toBe(nsIds($ids, ['str']))
        ->and(nsMatch(['v' => 9]))->toBe(nsIds($ids, ['num']))
        ->and(nsMatch(['v' => true]))->toBe(nsIds($ids, ['boolTrue']))
        ->and(nsMatch(['v' => ['$in' => [true, 'John', 9]]]))
        ->toBe(nsIds($ids, ['boolTrue', 'str', 'num']));
});

it('applies the same semantics to a nested JSON null and a nested missing field', function (): void {
    $ids = [];
    foreach ([
        'nestedNull' => ['meta' => ['tag' => null]],
        'nestedValue' => ['meta' => ['tag' => 'x']],
        'nestedMissing' => ['meta' => ['other' => 1]],
        'parentMissing' => ['unrelated' => 1],
    ] as $label => $data) {
        $ids[$label] = Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $this->collection->id,
            'data' => $data,
        ])->id;
    }

    // The type test must be chained down the same path as the extraction.
    expect(nsMatch(['meta.tag' => null]))->toBe([$ids['nestedNull']])
        ->and(nsMatch(['meta.tag' => ['$ne' => null]]))->toBe([$ids['nestedValue']])
        ->and(nsMatch(['meta.tag' => ['$exists' => true]]))
        ->toBe(collect([$ids['nestedNull'], $ids['nestedValue']])->sort()->values()->all())
        ->and(nsMatch(['meta.tag' => ['$exists' => false]]))
        ->toBe(collect([$ids['nestedMissing'], $ids['parentMissing']])->sort()->values()->all());
});

it('scopes the null operators to the calling collection and app', function (): void {
    $otherCollection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    foreach ([['v' => null], ['v' => 'other']] as $data) {
        Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $otherCollection->id,
            'data' => $data,
        ]);
    }

    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherAppCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    foreach ([['v' => null], ['v' => 'other']] as $data) {
        Record::query()->create([
            'app_id' => $otherApp->id,
            'collection_id' => $otherAppCollection->id,
            'data' => $data,
        ]);
    }

    $ids = nsSeed();

    // $ne is a COMPLEMENT operator: a lost scope clause does not hide our rows, it returns
    // everyone else's. That is the failure mode least likely to look like a bug.
    expect(nsMatch(['v' => null]))->toBe(nsIds($ids, ['jsonNull']))
        ->and(nsMatch(['v' => ['$ne' => null]]))->toBe(nsIds($ids, [
            'str', 'emptyStr', 'num', 'zero', 'boolTrue', 'boolFalse', 'arr', 'obj', 'emptyArr',
        ]));
})->group('security');

it('builds the null predicates without binding caller text into the SQL', function (): void {
    nsSeed();

    $captured = [];
    DB::listen(function ($q) use (&$captured): void {
        $captured[] = $q;
    });

    nsMatch(['v' => null]);
    nsMatch(['v' => ['$ne' => null]]);

    $selects = array_values(array_filter(
        $captured,
        static fn ($q): bool => str_contains($q->sql, 'records') && str_contains(strtolower($q->sql), 'select'),
    ));

    expect($selects)->not->toBeEmpty();

    // These predicates are pure type tests and take no operand, so no NULL may be bound --
    // a bound NULL is how the original defect compared against SQL NULL. The field name
    // reaches SQL through the existing validated path builder, as it does everywhere else.
    foreach ($selects as $query) {
        expect(array_filter($query->bindings, static fn ($b): bool => $b === null))->toBe([]);
    }
});
