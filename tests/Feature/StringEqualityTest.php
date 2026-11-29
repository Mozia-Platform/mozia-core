<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-C5 -- "John" must not equal "John ".
 *
 * DB-COMPAT-02 measured C5's trailing_space = 1 against a contract of 0 on MariaDB 10.11
 * and 11.4: a query for `John ` matched a record storing `John`. PostgreSQL 16 and MySQL
 * 8.4 were already correct, which is the interesting part -- the same SQL, the same
 * dialect family, two different answers, because the collation behind MariaDB's JSON
 * comparison is PAD SPACE and compares as if the shorter string were blank-padded.
 *
 * Case sensitivity was already correct on all four engines, so C5 is narrower than its
 * name: only the trailing-space half ever failed. These tests assert both halves anyway,
 * because the fix must not buy space-significance by making comparison case-sensitive in
 * a new way, or by losing it.
 *
 * Assertions name the record id rather than counting matches. C2 taught that lesson:
 * MySQL reported the expected count of 1 while returning the wrong record, and a counting
 * contract could not tell the difference.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

function c5Seed(array $rows): array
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
function c5Match(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

it('does not match a trailing-space operand against an unpadded stored value', function (): void {
    c5Seed(['john' => ['s' => 'John']]);

    // The C5 contract itself. This returned the record on both MariaDBs.
    expect(c5Match(['s' => 'John ']))->toBe([]);
});

it('does not match an unpadded operand against a stored value with a trailing space', function (): void {
    c5Seed(['padded' => ['s' => 'John ']]);

    // The same question from the other side: PAD SPACE is symmetric, so a stored padded
    // value was equally reachable by an unpadded operand.
    expect(c5Match(['s' => 'John']))->toBe([]);
});

it('matches each padded and unpadded value to itself and to nothing else', function (): void {
    $ids = c5Seed([
        'plain' => ['s' => 'John'],
        'oneSpace' => ['s' => 'John '],
        'twoSpaces' => ['s' => 'John  '],
    ]);

    // Three values a PAD SPACE collation treats as one. Each must find only itself, which
    // also proves the fix distinguishes lengths rather than just rejecting any padding.
    expect(c5Match(['s' => 'John']))->toBe([$ids['plain']])
        ->and(c5Match(['s' => 'John ']))->toBe([$ids['oneSpace']])
        ->and(c5Match(['s' => 'John  ']))->toBe([$ids['twoSpaces']]);
});

it('keeps leading and inner spaces significant', function (): void {
    $ids = c5Seed([
        'plain' => ['s' => 'John'],
        'leading' => ['s' => ' John'],
        'inner' => ['s' => 'Jo hn'],
    ]);

    expect(c5Match(['s' => ' John']))->toBe([$ids['leading']])
        ->and(c5Match(['s' => 'Jo hn']))->toBe([$ids['inner']])
        ->and(c5Match(['s' => 'John']))->toBe([$ids['plain']]);
});

it('stays case-sensitive', function (): void {
    $ids = c5Seed([
        'upper' => ['s' => 'John'],
        'lower' => ['s' => 'john'],
    ]);

    // Asserted so no collation change can quietly relax it: since F-DB4-1 the MySQL family
    // compares bytes, so a `_ci` connection collation on MariaDB cannot either.
    expect(c5Match(['s' => 'John']))->toBe([$ids['upper']])
        ->and(c5Match(['s' => 'john']))->toBe([$ids['lower']]);
});

it('preserves multibyte and accented string comparisons', function (): void {
    $ids = c5Seed([
        'cafe' => ['s' => 'café'],
        'cafeAscii' => ['s' => 'cafe'],
        'arabic' => ['s' => 'مُخلص'],
        'emoji' => ['s' => 'John 👋'],
    ]);

    // A multibyte value must still match itself and nothing else. Since F-DB4-1 the MySQL
    // family compares bytes, as PostgreSQL already did: accents are significant ('café' is
    // not 'cafe') on every engine, which is what these expectations always said.
    expect(c5Match(['s' => 'café']))->toBe([$ids['cafe']])
        ->and(c5Match(['s' => 'cafe']))->toBe([$ids['cafeAscii']])
        ->and(c5Match(['s' => 'مُخلص']))->toBe([$ids['arabic']])
        ->and(c5Match(['s' => 'John 👋']))->toBe([$ids['emoji']]);
});

it('applies the same rule on a nested path', function (): void {
    $ids = c5Seed([
        'plain' => ['author' => ['name' => 'John']],
        'padded' => ['author' => ['name' => 'John ']],
    ]);

    // The guard has to be built from the same path chain as the extraction; a nested path
    // is where that most easily comes apart.
    expect(c5Match(['author.name' => 'John']))->toBe([$ids['plain']])
        ->and(c5Match(['author.name' => 'John ']))->toBe([$ids['padded']]);
});

it('leaves boolean equality from FIX-QUERY-C2 unchanged', function (): void {
    $ids = c5Seed([
        'bool' => ['b' => true],
        'string' => ['b' => 'true'],
    ]);

    // The string branch is the one C5 changes, and it is also the branch C2 guards. Both
    // directions must still hold.
    expect(c5Match(['b' => true]))->toBe([$ids['bool']])
        ->and(c5Match(['b' => 'true']))->toBe([$ids['string']]);
});

it('leaves numeric equality from FIX-NUMERIC-01a unchanged', function (): void {
    $ids = c5Seed([
        'nine' => ['n' => 9],
        'nineString' => ['n' => '9'],
    ]);

    // A NUMERIC operand never reaches the string branch: applyJsonCondition routes it to
    // the numeric expression, which admits only a stored JSON number.
    expect(c5Match(['n' => 9]))->toBe([$ids['nine']]);

    // A STRING operand reaches only the stored string. Until FIX-QUERY-OPERATORS-01 this
    // line asserted the opposite -- that "9" also matched the stored number 9 -- because
    // that was the measured behaviour and C5 was not the place to change it. The string
    // branch now has a jsonStringExpression() guard to match the boolean one, so the
    // assertion becomes the contract it always should have been.
    expect(c5Match(['n' => '9']))->toBe([$ids['nineString']]);
});

it('matches an empty string and a whitespace-only string distinctly', function (): void {
    $ids = c5Seed([
        'empty' => ['s' => ''],
        'space' => ['s' => ' '],
    ]);

    // Under PAD SPACE these are the same value. They are the degenerate case of the
    // defect and the one most likely to be missed.
    expect(c5Match(['s' => '']))->toBe([$ids['empty']])
        ->and(c5Match(['s' => ' ']))->toBe([$ids['space']]);
});

it('still scopes string queries to the calling collection', function (): void {
    $other = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $other->id,
        'data' => ['s' => 'John'],
    ]);

    $ids = c5Seed(['mine' => ['s' => 'John']]);

    // A new expression is a new chance to lose a scope clause.
    expect(c5Match(['s' => 'John']))->toBe([$ids['mine']]);
});

it('binds both operands rather than inlining them', function (): void {
    c5Seed(['john' => ['s' => 'John']]);

    $captured = [];
    DB::listen(function ($q) use (&$captured): void {
        $captured[] = $q;
    });

    c5Match(['s' => 'John']);

    $selects = array_values(array_filter(
        $captured,
        static fn ($q): bool => str_contains($q->sql, 'records') && str_contains(strtolower($q->sql), 'select'),
    ));

    expect($selects)->not->toBeEmpty();

    // The caller's value is bound, never inlined: an expression built by string
    // concatenation would pass an equality assertion while putting caller text straight
    // into the SQL.
    foreach ($selects as $query) {
        expect($query->sql)->not->toContain("'John'");
    }

    $bindings = array_merge(...array_map(static fn ($q): array => $q->bindings, $selects));
    expect(array_count_values(array_map('strval', $bindings))['John'] ?? 0)
        ->toBeGreaterThanOrEqual(1);
});

it('compares bytes whatever the connection collation would say (F-DB4-1)', function (): void {
    $ids = c5Seed([
        'upper' => ['s' => 'ÉCOLE'],
        'lower' => ['s' => 'école'],
        'unaccented' => ['s' => 'ecole'],
        'padded' => ['s' => 'école  '],
    ]);

    // Each value equals itself only. A `_ci`/`_ai` or PAD SPACE collation would equate some
    // of these; byte comparison, which PostgreSQL has always used, equates none.
    expect(c5Match(['s' => 'école']))->toBe([$ids['lower']])
        ->and(c5Match(['s' => 'ÉCOLE']))->toBe([$ids['upper']])
        ->and(c5Match(['s' => 'ecole']))->toBe([$ids['unaccented']])
        ->and(c5Match(['s' => 'école  ']))->toBe([$ids['padded']])
        ->and(c5Match(['s' => ['$in' => ['ECOLE', 'Ecole', 'école ']]]))->toBe([])
        ->and(c5Match(['s' => ['$ne' => 'école']]))->toBe([$ids['upper'], $ids['unaccented'], $ids['padded']]);
});
