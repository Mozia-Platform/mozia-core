<?php

use App\Support\Query\RecordQueryParser;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-NULL-MEMBERSHIP -- $in and $nin apply the approved explicit-null semantics.
 *
 * FIX-QUERY-NULL-01 settled the null operand for $eq and $ne and deliberately left the
 * membership operators alone. They carried the same defect: a null element reached the
 * untyped fallback and compared against SQL NULL, which is unknown rather than false.
 *
 *   {"v": {"$in":  [null]}}          returned nothing
 *   {"v": {"$nin": [null]}}          returned the JSON null it was told to exclude
 *   {"v": {"$in":  [null, "John"]}}  dropped the JSON null
 *
 * Approved contract:
 *
 *                        $in: [null]   $nin: [null]
 *   present, non-null      false          true
 *   present, JSON null     true           false
 *   missing                false          false
 *
 * The missing-field rule applies ONLY when the list names null. For a list without a null
 * element, a null or missing field still satisfies $nin -- unchanged, and asserted below,
 * because that is existing behaviour this correction must not sweep up.
 *
 * Record ids throughout. The states are one record apart, so counts cannot distinguish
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
function nmSeed(): array
{
    $rows = [
        'jsonNull' => ['v' => null],
        'absent' => ['other' => 1],
        'john' => ['v' => 'John'],
        'jane' => ['v' => 'Jane'],
        'num9' => ['v' => 9],
        'boolTrue' => ['v' => true],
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
function nmMatch(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

/** @param array<int, string> $labels */
function nmIds(array $ids, array $labels): array
{
    $picked = array_map(static fn (string $l): int => $ids[$l], $labels);
    sort($picked);

    return $picked;
}

it('matches the explicit JSON null for $in [null]', function (): void {
    $ids = nmSeed();

    expect(nmMatch(['v' => ['$in' => [null]]]))->toBe(nmIds($ids, ['jsonNull']));
});

it('excludes the explicit JSON null and the missing field for $nin [null]', function (): void {
    $ids = nmSeed();

    // $nin returned the JSON null it was told to exclude. Stated as the full expected set
    // so an over-exclusion is as visible as the under-exclusion that was the defect.
    expect(nmMatch(['v' => ['$nin' => [null]]]))
        ->toBe(nmIds($ids, ['john', 'jane', 'num9', 'boolTrue']));
});

it('keeps $in [null] and $nin [null] disjoint, with the missing field in neither', function (): void {
    $ids = nmSeed();

    $in = nmMatch(['v' => ['$in' => [null]]]);
    $nin = nmMatch(['v' => ['$nin' => [null]]]);

    expect(array_intersect($in, $nin))->toBe([])
        ->and($in)->not->toContain($ids['absent'])
        ->and($nin)->not->toContain($ids['absent'])
        ->and(array_values(array_unique(array_merge($in, $nin))))
        ->toHaveCount(count($ids) - 1);
});

it('discriminates a mixed list containing null', function (): void {
    $ids = nmSeed();

    // Each element carries its own type, null included -- the per-element discrimination
    // FIX-QUERY-OPERATORS-01 introduced, now extended to the null element.
    expect(nmMatch(['v' => ['$in' => [null, 'John']]]))->toBe(nmIds($ids, ['jsonNull', 'john']))
        ->and(nmMatch(['v' => ['$in' => [null, 9, true]]]))
        ->toBe(nmIds($ids, ['jsonNull', 'num9', 'boolTrue']))
        ->and(nmMatch(['v' => ['$nin' => [null, 'John']]]))
        ->toBe(nmIds($ids, ['jane', 'num9', 'boolTrue']));
});

it('does not match a numeric-looking string through a mixed null list', function (): void {
    $ids = nmSeed();
    $strNine = Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $this->collection->id,
        'data' => ['v' => '9'],
    ])->id;

    // Adding null to the list must not weaken the type discrimination of the other
    // elements: 9 is still only the stored number.
    expect(nmMatch(['v' => ['$in' => [null, 9]]]))->toBe(nmIds($ids, ['jsonNull', 'num9']))
        ->and(nmMatch(['v' => ['$in' => [null, '9']]]))
        ->toBe(collect([$ids['jsonNull'], $strNine])->sort()->values()->all());
});

it('leaves lists without a null element exactly as they were', function (): void {
    $ids = nmSeed();

    // The scope rule, pinned. Without a null in the list, a JSON null and a missing field
    // BOTH still satisfy $nin. If this moved, the correction reached further than approved.
    expect(nmMatch(['v' => ['$in' => ['John']]]))->toBe(nmIds($ids, ['john']))
        ->and(nmMatch(['v' => ['$nin' => ['John']]]))
        ->toBe(nmIds($ids, ['jsonNull', 'absent', 'jane', 'num9', 'boolTrue']))
        ->and(nmMatch(['v' => ['$nin' => ['John', 9]]]))
        ->toBe(nmIds($ids, ['jsonNull', 'absent', 'jane', 'boolTrue']));
});

it('leaves empty-list semantics unchanged', function (): void {
    $ids = nmSeed();

    // An empty list still matches nothing and excludes nothing, and must not produce
    // `IN ()`. Adding the null branch must not have changed which code path an empty
    // list takes -- it contains no null, so it keeps the original $nullCheck form.
    expect(nmMatch(['v' => ['$in' => []]]))->toBe([])
        ->and(nmMatch(['v' => ['$nin' => []]]))->toBe(nmIds($ids, array_keys($ids)));
});

it('leaves $eq, $ne and $exists untouched', function (): void {
    $ids = nmSeed();
    $all = array_keys($ids);

    expect(nmMatch(['v' => null]))->toBe(nmIds($ids, ['jsonNull']))
        ->and(nmMatch(['v' => ['$ne' => null]]))
        ->toBe(nmIds($ids, ['john', 'jane', 'num9', 'boolTrue']))
        ->and(nmMatch(['v' => ['$ne' => 'John']]))
        ->toBe(nmIds($ids, array_values(array_diff($all, ['john']))))
        ->and(nmMatch(['v' => ['$exists' => true]]))
        ->toBe(nmIds($ids, array_values(array_diff($all, ['absent']))))
        ->and(nmMatch(['v' => ['$exists' => false]]))->toBe(nmIds($ids, ['absent']));
});

it('applies null membership on a nested path', function (): void {
    $ids = [];
    foreach ([
        'nestedNull' => ['meta' => ['tag' => null]],
        'nestedValue' => ['meta' => ['tag' => 'x']],
        'nestedMissing' => ['meta' => ['other' => 1]],
    ] as $label => $data) {
        $ids[$label] = Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $this->collection->id,
            'data' => $data,
        ])->id;
    }

    expect(nmMatch(['meta.tag' => ['$in' => [null]]]))->toBe([$ids['nestedNull']])
        ->and(nmMatch(['meta.tag' => ['$nin' => [null]]]))->toBe([$ids['nestedValue']])
        ->and(nmMatch(['meta.tag' => ['$in' => [null, 'x']]]))
        ->toBe(collect([$ids['nestedNull'], $ids['nestedValue']])->sort()->values()->all());
});

it('scopes null membership to the calling collection and app', function (): void {
    $otherCollection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    foreach ([['v' => null], ['v' => 'John']] as $data) {
        Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $otherCollection->id,
            'data' => $data,
        ]);
    }

    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherAppCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    foreach ([['v' => null], ['v' => 'John']] as $data) {
        Record::query()->create([
            'app_id' => $otherApp->id,
            'collection_id' => $otherAppCollection->id,
            'data' => $data,
        ]);
    }

    $ids = nmSeed();

    // $nin is a COMPLEMENT operator, and this change rewrites its SQL. A lost scope clause
    // there does not hide our rows -- it returns the other tenant's.
    expect(nmMatch(['v' => ['$in' => [null]]]))->toBe(nmIds($ids, ['jsonNull']))
        ->and(nmMatch(['v' => ['$nin' => [null]]]))
        ->toBe(nmIds($ids, ['john', 'jane', 'num9', 'boolTrue']));
})->group('security');

it('applies the record ACL to null membership, including the complement', function (): void {
    $ids = nmSeed();

    $hidden = Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $this->collection->id,
        'data' => ['v' => 'Secret'],
        'acl' => ['read' => ['public' => false]],
    ])->id;

    // Through the repository the dashboard owner may read everything, so this asserts the
    // record is there to be filtered; the per-principal filtering itself is proven on four
    // engines by the query security parity group and C9, which are not duplicated here.
    expect(nmMatch(['v' => ['$nin' => [null]]]))->toContain($hidden)
        ->and(nmMatch(['v' => ['$in' => [null]]]))->toBe(nmIds($ids, ['jsonNull']));
})->group('security');
