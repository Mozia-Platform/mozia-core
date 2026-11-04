<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-OPERATORS-01 -- $eq, $ne, $in and $nin ask one question the same way.
 *
 * FIX-QUERY-C2 made $eq type-sensitive and left the other three alone, so Issue #17
 * measured what that cost on PostgreSQL 16 at integration 9fe066b:
 *
 *   {"b": {"$ne":  true}}   returned EVERY record, including the boolean it excludes
 *   {"b": {"$in":  [true]}} returned nothing
 *   {"b": {"$nin": [true]}} excluded nothing
 *   {"n": "9"}              matched the stored NUMBER 9 as well as the string "9"
 *
 * The first three share a cause beyond type confusion: they bound the raw PHP bool, which
 * PDO sends as 1, so `'true' != '1'` held for every row and `'true' IN ('1')` for none.
 * A $ne that returns the record it was told to exclude is worse than a wrong match -- it
 * is a filter that looks applied and is not.
 *
 * Every assertion names record ids. Issue #17's own evidence is why: C2's MySQL result
 * reported the expected count of 1 while returning the wrong record.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

/**
 * The fixture Issue #17 calls for: both booleans, both their string spellings, two
 * numbers with their numeric-string twins, a JSON null and a missing field.
 *
 * @return array<string, int>
 */
function opSeed(): array
{
    $rows = [
        'boolTrue' => ['v' => true],
        'boolFalse' => ['v' => false],
        'strTrue' => ['v' => 'true'],
        'strFalse' => ['v' => 'false'],
        'num1' => ['v' => 1],
        'str1' => ['v' => '1'],
        'num9' => ['v' => 9],
        'str9' => ['v' => '9'],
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

/** @return array<int, int> ids of matching records, sorted */
function opMatch(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

/** @param array<int, string> $labels */
function opIds(array $ids, array $labels): array
{
    $picked = array_map(static fn (string $l): int => $ids[$l], $labels);
    sort($picked);

    return $picked;
}

it('matches $eq by stored type across booleans, strings and numbers', function (): void {
    $ids = opSeed();

    expect(opMatch(['v' => true]))->toBe(opIds($ids, ['boolTrue']))
        ->and(opMatch(['v' => false]))->toBe(opIds($ids, ['boolFalse']))
        ->and(opMatch(['v' => 'true']))->toBe(opIds($ids, ['strTrue']))
        ->and(opMatch(['v' => 'false']))->toBe(opIds($ids, ['strFalse']))
        ->and(opMatch(['v' => 1]))->toBe(opIds($ids, ['num1']))
        ->and(opMatch(['v' => '1']))->toBe(opIds($ids, ['str1']))
        ->and(opMatch(['v' => 9]))->toBe(opIds($ids, ['num9']))
        ->and(opMatch(['v' => '9']))->toBe(opIds($ids, ['str9']));
});

it('excludes exactly the matching record with $ne, and nothing else', function (): void {
    $ids = opSeed();
    $all = array_keys($ids);

    // $ne returned every record before this change. Stated as "everything except the one",
    // so an over-exclusion is as visible as the under-exclusion that was the defect.
    expect(opMatch(['v' => ['$ne' => true]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['boolTrue']))))
        ->and(opMatch(['v' => ['$ne' => 'true']]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['strTrue']))))
        ->and(opMatch(['v' => ['$ne' => 9]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['num9']))))
        ->and(opMatch(['v' => ['$ne' => '9']]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['str9']))));
});

it('matches a boolean through $in rather than returning nothing', function (): void {
    $ids = opSeed();

    // $in: [true] returned the empty set, because the operand arrived as the integer 1.
    expect(opMatch(['v' => ['$in' => [true]]]))->toBe(opIds($ids, ['boolTrue']))
        ->and(opMatch(['v' => ['$in' => [false]]]))->toBe(opIds($ids, ['boolFalse']))
        ->and(opMatch(['v' => ['$in' => ['true']]]))->toBe(opIds($ids, ['strTrue']))
        ->and(opMatch(['v' => ['$in' => [9]]]))->toBe(opIds($ids, ['num9']))
        ->and(opMatch(['v' => ['$in' => ['9']]]))->toBe(opIds($ids, ['str9']));
});

it('excludes a boolean through $nin rather than excluding nothing', function (): void {
    $ids = opSeed();
    $all = array_keys($ids);

    expect(opMatch(['v' => ['$nin' => [true]]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['boolTrue']))))
        ->and(opMatch(['v' => ['$nin' => ['9']]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['str9']))));
});

it('discriminates every element of a mixed-type $in array', function (): void {
    $ids = opSeed();

    // The old single IN list forced every element through one text comparison, so a mixed
    // array was four questions answered as one. Each element carries its own type.
    expect(opMatch(['v' => ['$in' => [true, 'true', 9, '9']]]))
        ->toBe(opIds($ids, ['boolTrue', 'strTrue', 'num9', 'str9']))
        ->and(opMatch(['v' => ['$in' => [false, '1']]]))
        ->toBe(opIds($ids, ['boolFalse', 'str1']))
        ->and(opMatch(['v' => ['$in' => [1, '9']]]))
        ->toBe(opIds($ids, ['num1', 'str9']));
});

it('discriminates every element of a mixed-type $nin array', function (): void {
    $ids = opSeed();
    $all = array_keys($ids);

    expect(opMatch(['v' => ['$nin' => [true, '9']]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['boolTrue', 'str9']))))
        ->and(opMatch(['v' => ['$nin' => [1, 'true', false]]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['num1', 'strTrue', 'boolFalse']))));
});

it('keeps a numeric operand away from a numeric-looking string and back', function (): void {
    $ids = opSeed();

    // Issue #17 item 4, in both directions.
    expect(opMatch(['v' => 9]))->toBe(opIds($ids, ['num9']))
        ->and(opMatch(['v' => '9']))->toBe(opIds($ids, ['str9']))
        ->and(opMatch(['v' => 1]))->toBe(opIds($ids, ['num1']))
        ->and(opMatch(['v' => '1']))->toBe(opIds($ids, ['str1']));
});

it('preserves the existing null and missing semantics of $ne and $nin', function (): void {
    $ids = opSeed();

    // Deliberate compatibility rule: a JSON null and a missing field both satisfy $ne and
    // $nin, because those read jsonNullCheck() -- the text path, under which the two are
    // one state. $exists reads jsonKeyMissingCheck() and tells them apart. Two answers to
    // "null or missing", each correct for its operator; pinned so neither drifts.
    expect(opMatch(['v' => ['$ne' => true]]))->toContain($ids['jsonNull'], $ids['absent'])
        ->and(opMatch(['v' => ['$nin' => [true, 'true']]]))->toContain($ids['jsonNull'], $ids['absent']);

    // And $exists still separates them, unchanged by this PR.
    expect(opMatch(['v' => ['$exists' => false]]))->toBe(opIds($ids, ['absent']));
});

it('does not let an empty $in match anything, or an empty $nin exclude anything', function (): void {
    $ids = opSeed();

    // An empty list must not produce `IN ()`, which is a syntax error on every engine.
    expect(opMatch(['v' => ['$in' => []]]))->toBe([])
        ->and(opMatch(['v' => ['$nin' => []]]))->toBe(opIds($ids, array_keys($ids)));
});

it('applies type discrimination on a nested path for every operator', function (): void {
    $ids = [];
    foreach ([
        'bool' => ['meta' => ['flag' => true]],
        'string' => ['meta' => ['flag' => 'true']],
        'number' => ['meta' => ['flag' => 1]],
    ] as $label => $data) {
        $ids[$label] = Record::query()->create([
            'app_id' => $this->moziaApp->id,
            'collection_id' => $this->collection->id,
            'data' => $data,
        ])->id;
    }

    expect(opMatch(['meta.flag' => true]))->toBe([$ids['bool']])
        ->and(opMatch(['meta.flag' => ['$in' => [true]]]))->toBe([$ids['bool']])
        ->and(opMatch(['meta.flag' => ['$in' => ['true', 1]]]))
        ->toBe(collect([$ids['string'], $ids['number']])->sort()->values()->all())
        ->and(opMatch(['meta.flag' => ['$ne' => true]]))
        ->toBe(collect([$ids['string'], $ids['number']])->sort()->values()->all());
});

it('binds a boolean operand as its JSON spelling, never as an integer', function (): void {
    opSeed();

    $captured = [];
    DB::listen(function ($q) use (&$captured): void {
        $captured[] = $q;
    });

    opMatch(['v' => ['$in' => [true, 'x']]]);

    $selects = array_values(array_filter(
        $captured,
        static fn ($q): bool => str_contains($q->sql, 'records') && str_contains(strtolower($q->sql), 'select'),
    ));

    expect($selects)->not->toBeEmpty();

    $bindings = array_merge(...array_map(static fn ($q): array => $q->bindings, $selects));

    // The defect, asserted directly: the boolean must reach the database as the characters
    // `true`, never as 1. A PHP bool in the binding list is the bug itself.
    expect($bindings)->toContain('true')
        ->and(array_filter($bindings, 'is_bool'))->toBe([]);

    foreach ($selects as $query) {
        expect($query->sql)->not->toContain("= 'true'");
    }
});

it('scopes every operator to the calling collection and app', function (): void {
    $otherCollection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $otherCollection->id,
        'data' => ['v' => true],
    ]);

    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherAppCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    Record::query()->create([
        'app_id' => $otherApp->id,
        'collection_id' => $otherAppCollection->id,
        'data' => ['v' => true],
    ]);

    $ids = opSeed();
    $all = array_keys($ids);

    // A rewritten predicate is a new chance to drop a scope clause, and $ne/$nin are the
    // dangerous ones: they return the complement, so a lost scope leaks other tenants'
    // records rather than hiding our own.
    expect(opMatch(['v' => true]))->toBe(opIds($ids, ['boolTrue']))
        ->and(opMatch(['v' => ['$in' => [true]]]))->toBe(opIds($ids, ['boolTrue']))
        ->and(opMatch(['v' => ['$ne' => true]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['boolTrue']))))
        ->and(opMatch(['v' => ['$nin' => [true]]]))
        ->toBe(opIds($ids, array_values(array_diff($all, ['boolTrue']))));
})->group('security');
