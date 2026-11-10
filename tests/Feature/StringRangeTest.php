<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-STRING-RANGE-01 -- a string range operand compares stored STRINGS only.
 *
 * The range operators read the raw text extraction, so a STRING operand was compared
 * against the rendered text of whatever was stored. Issue #22 item D1, measured on
 * PostgreSQL 16 at integration 35a93b7:
 *
 *   {"v": {"$lt": "9"}}  ->  arr, obj, num10, str10
 *
 * `arr` is [1,2] and `obj` is {"a":1}. Their JSON rendering was being compared lexically.
 * A numeric operand was already guarded by FIX-NUMERIC-01a; a string operand was not
 * guarded at all.
 *
 * Lexical ordering between strings is deliberately UNCHANGED here: "10" < "9" still holds,
 * because these are strings. Whether that is the ordering Mozia wants is #22 item D2, a
 * contract decision this correction does not answer. The tests below assert the current
 * lexical behaviour explicitly so that decision stays visible rather than implied.
 *
 * Record ids, never counts: the whole defect is which records come back.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

/**
 * The fixture issue #22 and the brief call for: the three strings whose lexical and
 * numeric orders disagree, their numeric twins, both booleans, an array, an object, a
 * JSON null and a missing field.
 *
 * @return array<string, int>
 */
function srSeed(): array
{
    $rows = [
        'str2' => ['v' => '2'],
        'str9' => ['v' => '9'],
        'str10' => ['v' => '10'],
        'num2' => ['v' => 2],
        'num9' => ['v' => 9],
        'num10' => ['v' => 10],
        'boolTrue' => ['v' => true],
        'boolFalse' => ['v' => false],
        'arr' => ['v' => [1, 2]],
        'obj' => ['v' => ['a' => 1]],
        'jsonNull' => ['v' => null],
        'absent' => ['other' => 1],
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
function srMatch(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

/** @param array<int, string> $labels */
function srIds(array $ids, array $labels): array
{
    $picked = array_map(static fn (string $l): int => $ids[$l], $labels);
    sort($picked);

    return $picked;
}

it('excludes stored arrays and objects from a string range', function (): void {
    $ids = srSeed();

    // The defect itself. `$lt "9"` returned arr and obj.
    expect(srMatch(['v' => ['$lt' => '9']]))->toBe(srIds($ids, ['str2', 'str10']))
        ->and(srMatch(['v' => ['$lt' => '9']]))->not->toContain($ids['arr'])
        ->and(srMatch(['v' => ['$lt' => '9']]))->not->toContain($ids['obj']);
});

it('excludes stored numbers from a string range', function (): void {
    $ids = srSeed();

    // "2" is a string; 2 is a number. A string operand must not reach the number, in
    // either direction of the comparison.
    expect(srMatch(['v' => ['$gt' => '1']]))->toBe(srIds($ids, ['str2', 'str9', 'str10']))
        ->and(srMatch(['v' => ['$gte' => '2']]))->toBe(srIds($ids, ['str2', 'str9']));
});

it('excludes stored booleans from a string range', function (): void {
    $ids = srSeed();

    // `true` renders as the characters t-r-u-e, which sorts above every digit, so a
    // boolean used to satisfy any `$gt` on a numeric-looking string.
    expect(srMatch(['v' => ['$gt' => '0']]))->toBe(srIds($ids, ['str2', 'str9', 'str10']))
        ->and(srMatch(['v' => ['$gt' => '0']]))->not->toContain($ids['boolTrue'])
        ->and(srMatch(['v' => ['$gt' => '0']]))->not->toContain($ids['boolFalse']);
});

it('excludes JSON null and a missing field from a string range', function (): void {
    $ids = srSeed();

    // Neither has a string value, so neither is eligible. The expression yields NULL and
    // the comparison is unknown -- no error, no silent match.
    expect(srMatch(['v' => ['$gte' => '']]))->toBe(srIds($ids, ['str2', 'str9', 'str10']))
        ->and(srMatch(['v' => ['$gte' => '']]))->not->toContain($ids['jsonNull'])
        ->and(srMatch(['v' => ['$gte' => '']]))->not->toContain($ids['absent']);
});

it('covers all four range operators with a string operand', function (): void {
    $ids = srSeed();

    expect(srMatch(['v' => ['$gt' => '2']]))->toBe(srIds($ids, ['str9']))
        ->and(srMatch(['v' => ['$gte' => '2']]))->toBe(srIds($ids, ['str2', 'str9']))
        ->and(srMatch(['v' => ['$lt' => '2']]))->toBe(srIds($ids, ['str10']))
        ->and(srMatch(['v' => ['$lte' => '2']]))->toBe(srIds($ids, ['str2', 'str10']));
});

it('keeps lexical ordering between strings unchanged', function (): void {
    $ids = srSeed();

    // "10" sorts BELOW "2" and "9" because this is a string comparison, and that is
    // preserved on purpose. Asserted so the correction cannot be mistaken for a switch to
    // numeric semantics, and so #22 item D2 remains an open, visible decision.
    expect(srMatch(['v' => ['$lt' => '2']]))->toBe(srIds($ids, ['str10']))
        ->and(srMatch(['v' => ['$gt' => '10']]))->toBe(srIds($ids, ['str2', 'str9']));
});

it('leaves numeric range behaviour exactly as FIX-NUMERIC-01a left it', function (): void {
    $ids = srSeed();

    // A NUMERIC operand still reaches only stored numbers, and still orders numerically:
    // 10 is greater than 9, which is the whole point of C4.
    expect(srMatch(['v' => ['$gt' => 2]]))->toBe(srIds($ids, ['num9', 'num10']))
        ->and(srMatch(['v' => ['$gte' => 2]]))->toBe(srIds($ids, ['num2', 'num9', 'num10']))
        ->and(srMatch(['v' => ['$lt' => 10]]))->toBe(srIds($ids, ['num2', 'num9']))
        ->and(srMatch(['v' => ['$lte' => 9]]))->toBe(srIds($ids, ['num2', 'num9']));
});

it('applies the guard on a nested string path', function (): void {
    $ids = [];
    foreach ([
        'str' => ['meta' => ['tag' => '2']],
        'num' => ['meta' => ['tag' => 2]],
        'arr' => ['meta' => ['tag' => [1]]],
    ] as $label => $data) {
        $ids[$label] = Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $this->collection->id,
            'data' => $data,
        ])->id;
    }

    // The guard must be built from the same chained path as the extraction.
    expect(srMatch(['meta.tag' => ['$gte' => '2']]))->toBe([$ids['str']])
        ->and(srMatch(['meta.tag' => ['$gte' => 2]]))->toBe([$ids['num']]);
});

it('binds the operand rather than inlining it', function (): void {
    srSeed();

    $captured = [];
    DB::listen(function ($q) use (&$captured): void {
        $captured[] = $q;
    });

    srMatch(['v' => ['$gt' => '2']]);

    $selects = array_values(array_filter(
        $captured,
        static fn ($q): bool => str_contains($q->sql, 'records') && str_contains(strtolower($q->sql), 'select'),
    ));

    expect($selects)->not->toBeEmpty();

    foreach ($selects as $query) {
        expect($query->sql)->not->toContain("> '2'");
    }

    $bindings = array_merge(...array_map(static fn ($q): array => $q->bindings, $selects));
    expect($bindings)->toContain('2');
});

it('scopes string ranges to the calling collection and app', function (): void {
    $otherCollection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $otherCollection->id,
        'data' => ['v' => '9'],
    ]);

    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherAppCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    Record::query()->create([
        'app_id' => $otherApp->id,
        'collection_id' => $otherAppCollection->id,
        'data' => ['v' => '9'],
    ]);

    $ids = srSeed();

    expect(srMatch(['v' => ['$gt' => '2']]))->toBe(srIds($ids, ['str9']));
})->group('security');
