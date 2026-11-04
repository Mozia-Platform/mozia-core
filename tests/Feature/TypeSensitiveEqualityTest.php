<?php

use App\Support\Query\RecordQueryParser;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-C2 -- a JSON boolean is not the JSON string spelling the same word.
 *
 * DB-COMPAT-02 (run 41630064150) measured C2's boolean_true_matched = 2 against a
 * contract of 1 on PostgreSQL 16, MariaDB 10.11 and MariaDB 11.4: `{"b": true}` matched
 * both the stored boolean and the stored string "true". MySQL 8.4 reported 1 and looked
 * correct, but by count only -- it matched the STRING row and missed the boolean, so the
 * single engine that "passed" returned exactly the wrong record.
 *
 * That is why these assertions name the record they expect rather than counting matches:
 * a count of 1 was how the MySQL defect stayed invisible for the life of the contract.
 *
 * DATA-01 is not re-asserted here: tests/Feature/Security/Data01FieldConfidentialityTest.php
 * already drives `?where=` and `?order=` on a hidden field through HTTP and expects 422,
 * and that gate runs before any expression this file changes. It is run as regression
 * evidence for this change rather than copied.
 *
 * Scope is equality. `$ne`, `$in` and `$nin` compare the same extracted text and carry
 * the same boolean/string confusion; they are untouched here and reported rather than
 * widened into, because C2 demonstrates equality.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

function c2Seed(array $rows): array
{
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

/** @return array<int, int> the ids of every matching record, sorted */
function c2Match(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

it('matches the boolean true and not the string "true"', function (): void {
    $ids = c2Seed([
        'bool' => ['b' => true],
        'string' => ['b' => 'true'],
    ]);

    // The C2 contract itself. Named, not counted.
    expect(c2Match(['b' => true]))->toBe([$ids['bool']]);
});

it('matches the string "true" and not the boolean true', function (): void {
    $ids = c2Seed([
        'bool' => ['b' => true],
        'string' => ['b' => 'true'],
    ]);

    // The same defect from the other side. C2 does not test this direction, so fixing
    // only the boolean operand would have left half the confusion in place.
    expect(c2Match(['b' => 'true']))->toBe([$ids['string']]);
});

it('matches the boolean false and not the string "false"', function (): void {
    $ids = c2Seed([
        'bool' => ['b' => false],
        'string' => ['b' => 'false'],
    ]);

    // false is the case most likely to regress: an implementation that treats the
    // expression as a SQL boolean rather than as text reads a stored false as "no match".
    expect(c2Match(['b' => false]))->toBe([$ids['bool']]);
});

it('matches the string "false" and not the boolean false', function (): void {
    $ids = c2Seed([
        'bool' => ['b' => false],
        'string' => ['b' => 'false'],
    ]);

    expect(c2Match(['b' => 'false']))->toBe([$ids['string']]);
});

it('does not match a boolean query against a number, null or a missing field', function (): void {
    c2Seed([
        'number' => ['b' => 1],
        'zero' => ['b' => 0],
        'null' => ['b' => null],
        'absent' => ['other' => 1],
    ]);

    // 1 is the classic stand-in for true. The guard is the stored JSON type, so none of
    // these are eligible, and an ineligible value yields NULL rather than an error.
    expect(c2Match(['b' => true]))->toBe([])
        ->and(c2Match(['b' => false]))->toBe([]);
});

it('keeps string equality textual', function (): void {
    $ids = c2Seed([
        'john' => ['s' => 'John'],
        'jane' => ['s' => 'Jane'],
        'empty' => ['s' => ''],
    ]);

    expect(c2Match(['s' => 'John']))->toBe([$ids['john']])
        ->and(c2Match(['s' => '']))->toBe([$ids['empty']])
        ->and(c2Match(['s' => 'Nobody']))->toBe([]);
});

it('leaves numeric equality from FIX-NUMERIC-01a unchanged', function (): void {
    $ids = c2Seed([
        'nine' => ['n' => 9],
        'nineString' => ['n' => '9'],
        'ninePointZero' => ['n' => 9.0],
    ]);

    // A numeric operand never reaches applyEqCondition -- applyJsonCondition sends it to
    // the numeric expression -- so this asserts the C2 change did not divert that path.
    // 9 and 9.0 are the same number, so both are correct answers; "9" is a string.
    expect(c2Match(['n' => 9]))->toBe([$ids['nine'], $ids['ninePointZero']]);
});

it('discriminates booleans on a nested path', function (): void {
    $ids = c2Seed([
        'bool' => ['meta' => ['flag' => true]],
        'string' => ['meta' => ['flag' => 'true']],
    ]);

    // The type test has to be built from the same path chain as the extraction; a nested
    // path is where that most easily comes apart.
    expect(c2Match(['meta.flag' => true]))->toBe([$ids['bool']])
        ->and(c2Match(['meta.flag' => 'true']))->toBe([$ids['string']]);
});

it('binds the operand rather than inlining it', function (): void {
    c2Seed(['bool' => ['b' => true]]);

    $captured = [];
    \Illuminate\Support\Facades\DB::listen(function ($q) use (&$captured): void {
        $captured[] = $q;
    });

    c2Match(['b' => true]);

    $selects = array_values(array_filter(
        $captured,
        static fn ($q): bool => str_contains($q->sql, 'records') && str_contains(strtolower($q->sql), 'select'),
    ));

    expect($selects)->not->toBeEmpty();

    // The type name is a literal in the generated SQL, which is fine -- it is ours. The
    // caller's operand must not be, and must arrive as a binding.
    foreach ($selects as $query) {
        expect($query->sql)->not->toContain("= 'true'");
    }

    $bindings = array_merge(...array_map(static fn ($q): array => $q->bindings, $selects));
    expect($bindings)->toContain('true');
});
