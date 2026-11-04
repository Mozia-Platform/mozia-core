<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-NUMERIC-01a -- only stored JSON numbers take part in numeric comparisons.
 *
 * DB-COMPAT-02 (run 41569727023) measured three different wrong answers to the same
 * question. PostgreSQL raised 22P02 and lost the whole result set; MariaDB read the string
 * "not-a-number" as 0, so it matched `> -1` and `= 0`; MySQL matched the malformed row at
 * every threshold. One defect, three symptoms, and C3 could not even see the MariaDB one
 * because above a positive threshold a coerced zero and a correctly excluded value give
 * the same answer.
 *
 * These run through the real path -- RecordQueryParser, RecordQueryBuilder,
 * RecordRepository -- rather than raw SQL, so they describe what a caller actually gets.
 * C3, C3b and C3c in the compatibility harness remain the cross-engine acceptance
 * contracts; this file is the per-behaviour detail behind them.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

function numericSeed(array $values): void
{
    foreach ($values as $data) {
        Record::query()->create([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => $data,
        ]);
    }
}

/**
 * @return array<int, mixed> the `n` value of every matching record, sorted
 *
 * Sorted because these queries carry no `order`, so their row order is whatever the
 * engine returns for records sharing a created_at second -- and that differs by engine.
 * Running this file on four engines for the first time proved it: MySQL 8.4 and MariaDB
 * 11.4 returned the right records in a different order and failed three assertions,
 * while MariaDB 10.11 and PostgreSQL happened to agree with how they were written.
 *
 * This file asks WHICH records match. Order is FIX-NUMERIC-01b's question and is
 * asserted in NumericOrderingTest against queries that actually specify one.
 */
function numericMatch(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $values = $result['items']->map(fn (Record $r) => $r->data['n'] ?? null)->values()->all();
    sort($values);

    return $values;
}

/** Every ineligible JSON shape, plus two real numbers to prove the query still works. */
function numericMixedFixture(): void
{
    numericSeed([
        ['n' => 7],                 // number, eligible
        ['n' => 42],                // number, eligible
        ['n' => '9'],               // numeric-looking string
        ['n' => 'not-a-number'],    // malformed string
        ['n' => true],              // boolean
        ['n' => ['a' => 1]],        // object
        ['n' => [1, 2]],            // array
        ['n' => null],              // JSON null
        ['other' => 1],             // field absent
    ]);
}

it('matches only stored JSON numbers in a range, ignoring every other type', function (): void {
    numericMixedFixture();

    // Covers scenarios 1-7 at once: whatever the engine does with the other seven rows,
    // the answer is the two real numbers.
    expect(numericMatch(['n' => ['$gt' => 1]]))->toBe([7, 42]);
});

it('does not treat a numeric-looking string as a number', function (): void {
    numericSeed([['n' => 7], ['n' => '9']]);

    // "9" would pass a naive cast and outrank 7. It is a string, so it is ineligible.
    expect(numericMatch(['n' => ['$gt' => 8]]))->toBe([]);
});

it('does not abort the query on a malformed stored value', function (): void {
    numericSeed([['n' => 7], ['n' => 'not-a-number']]);

    // PostgreSQL raised SQLSTATE 22P02 here and returned nothing at all: one bad record
    // made every range query on the collection a 500.
    expect(numericMatch(['n' => ['$gte' => 7]]))->toBe([7]);
});

it('does not read a non-numeric value as zero, at a negative threshold', function (): void {
    numericSeed([['n' => 9], ['n' => 10], ['n' => 'not-a-number']]);

    // The discriminating case. A value coerced to 0 matches `> -1`; an ineligible one
    // does not. MariaDB returned three rows here.
    expect(numericMatch(['n' => ['$gt' => -1]]))->toBe([9, 10]);
});

it('does not read a non-numeric value as zero, on equality with zero', function (): void {
    numericSeed([['n' => 0], ['n' => 'not-a-number'], ['n' => 'zero']]);

    // The other half of the same question, and the reason numeric equality had to join
    // the range operators: `json_extract(...) = 0` compares in a numeric context, so
    // MariaDB matched the malformed string.
    expect(numericMatch(['n' => 0]))->toBe([0]);
});

it('handles positive, zero and negative thresholds consistently', function (): void {
    numericSeed([['n' => -5], ['n' => 0], ['n' => 5], ['n' => 'x']]);

    expect(numericMatch(['n' => ['$gt' => 0]]))->toBe([5])
        ->and(numericMatch(['n' => ['$gte' => 0]]))->toBe([0, 5])
        ->and(numericMatch(['n' => ['$lt' => 0]]))->toBe([-5])
        ->and(numericMatch(['n' => ['$lte' => -5]]))->toBe([-5]);
});

it('applies the same rule to a nested numeric path', function (): void {
    numericSeed([
        ['meta' => ['score' => 12]],
        ['meta' => ['score' => 'high']],
        ['meta' => ['score' => null]],
    ]);

    $dto = $this->parser->parseFromArray(['meta.score' => ['$gt' => 1]]);
    $items = $this->repository->query($this->collection, $dto)['items'];

    expect($items)->toHaveCount(1)
        ->and($items->first()->data['meta']['score'])->toBe(12);
});

it('still scopes numeric queries to the calling tenant', function (): void {
    numericSeed([['n' => 7]]);

    // A second app with a record that would match, to prove the numeric predicate did
    // not widen the scope the repository applies.
    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    Record::query()->create([
        'app_id' => $otherApp->id,
        'collection_id' => $otherCollection->id,
        'data' => ['n' => 7],
    ]);

    expect(numericMatch(['n' => ['$gt' => 1]]))->toBe([7]);
});

it('leaves non-numeric operands on the existing comparison path', function (): void {
    // Scope guard. A string operand is not a numeric predicate, so it must keep whatever
    // behaviour it had -- this change is about stored values, not about redefining what a
    // non-numeric operand means.
    numericSeed([['n' => 'apple'], ['n' => 'banana']]);

    expect(numericMatch(['n' => 'apple']))->toBe(['apple']);
});

it('matches a large positive integer that MySQL types as UNSIGNED INTEGER', function (): void {
    // The regression. MySQL reports a large positive JSON integer as UNSIGNED INTEGER
    // rather than INTEGER, and an allowlist naming only INTEGER sent these rows to NULL
    // and dropped them silently. MariaDB reports INTEGER and never showed the fault, so
    // the fixture has to carry values big enough for MySQL to switch type names.
    //
    // Raw JSON text, not PHP ints: json_decode is exact for int64 but the point is to
    // store the literal the document carried.
    foreach (['9007199254740992', '9007199254740993', '9223372036854775807'] as $i => $literal) {
        DB::table('records')->insert([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => '{"n":'.$literal.'}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    expect(numericMatch(['n' => ['$gt' => 1]]))->toHaveCount(3)
        ->and(numericMatch(['n' => 9007199254740993]))->toHaveCount(1)
        ->and(numericMatch(['n' => 9223372036854775807]))->toHaveCount(1);
});

it('distinguishes 2^53 from 2^53 + 1', function (): void {
    // Adjacent integers either side of the double-precision boundary. If anything in the
    // path routed through a float they would collapse onto the same value.
    foreach (['9007199254740992', '9007199254740993'] as $literal) {
        DB::table('records')->insert([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => '{"n":'.$literal.'}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    expect(numericMatch(['n' => 9007199254740992]))->toHaveCount(1)
        ->and(numericMatch(['n' => ['$gt' => 9007199254740992]]))->toHaveCount(1);
});

it('keeps fractional values finer than ten decimal places', function (): void {
    // At scale 10 the first two rounded to 0.1234567890 and 0.0000000000, so the small
    // one was neither greater than nor less than zero and vanished from both sides of a
    // range query. Expectations are written as exact decimal literals rather than
    // computed in PHP, because PHP floats are the other thing under suspicion here.
    foreach (['0.12345678901', '0.00000000001', '-0.00000000001'] as $literal) {
        DB::table('records')->insert([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => '{"n":'.$literal.'}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // Straddling zero is the discriminating shape: a value rounded to zero is on neither
    // side, so it disappears from both counts.
    expect(numericMatch(['n' => ['$gt' => 0]]))->toHaveCount(2)
        ->and(numericMatch(['n' => ['$lt' => 0]]))->toHaveCount(1);
});

it('does not confuse a JSON number with a numeric-looking string at these magnitudes', function (): void {
    DB::table('records')->insert([
        ['app_id' => test()->moziaApp->id, 'collection_id' => test()->collection->id,
            'data' => '{"n":9007199254740993}', 'created_at' => now(), 'updated_at' => now()],
        ['app_id' => test()->moziaApp->id, 'collection_id' => test()->collection->id,
            'data' => '{"n":"9007199254740993"}', 'created_at' => now(), 'updated_at' => now()],
    ]);

    // Two records, the same digits, one a number and one a string. Only the number is
    // eligible, whatever type name the engine gives it.
    expect(numericMatch(['n' => 9007199254740993]))->toHaveCount(1);
});

it('reads exponent-form JSON numbers as numbers', function (): void {
    // A JSON document may write the same number as 1e30 or as thirty-one digits, and
    // nothing in the stack normalises the two. MariaDB's JSON_TYPE even reports an
    // exponent-form lexeme as INTEGER where MySQL reports DOUBLE, so "it is a number"
    // is the only property worth asserting -- the type NAME differs by engine.
    //
    // All three sit inside the verified domain: 1e30 needs 31 of the 35 integral digits
    // the cast allows, and 1e-20 needs 20 of its 30 fractional ones.
    foreach (['1e30', '1e-20', '-1e-20'] as $literal) {
        DB::table('records')->insert([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => '{"n":'.$literal.'}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // Straddling zero again: a tiny value rounded away is on neither side and would
    // vanish from both counts rather than fail one of them.
    expect(numericMatch(['n' => ['$gt' => 0]]))->toHaveCount(2)
        ->and(numericMatch(['n' => ['$lt' => 0]]))->toHaveCount(1)
        ->and(numericMatch(['n' => ['$gt' => 1.0e20]]))->toHaveCount(1);
});

it('matches a fractional value exactly, not merely within a range', function (): void {
    // The range probes above would pass against a value rounded to ten places. Equality
    // will not: at scale 10 this stored value became 0.1234567890 and `= 0.12345678901`
    // matched nothing. The neighbour exists so a rounded comparison would match two rows
    // instead of one.
    foreach (['0.12345678901', '0.12345678902'] as $literal) {
        DB::table('records')->insert([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => '{"n":'.$literal.'}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    expect(numericMatch(['n' => 0.12345678901]))->toHaveCount(1);
});

it('orders nothing, but still separates the signed 64-bit extremes', function (): void {
    // int64_min is the one boundary the UNSIGNED INTEGER fixture cannot reach: it is the
    // only value whose magnitude exceeds the positive int64 range, and a conversion that
    // went through an unsigned type would lose its sign rather than its precision.
    foreach (['-9223372036854775808', '9223372036854775807'] as $literal) {
        DB::table('records')->insert([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => '{"n":'.$literal.'}',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    expect(numericMatch(['n' => ['$lt' => 0]]))->toHaveCount(1)
        ->and(numericMatch(['n' => ['$gt' => 0]]))->toHaveCount(1)
        ->and(numericMatch(['n' => -9223372036854775807 - 1]))->toHaveCount(1);
});
