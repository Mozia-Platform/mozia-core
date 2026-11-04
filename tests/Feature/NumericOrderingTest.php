<?php

use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-NUMERIC-01b -- a numeric field sorts by number, and the cursor agrees with it.
 *
 * DB-COMPAT-02's C4 asked for `2, 9, 10` ascending and got `10, 2, 9` on PostgreSQL 16
 * and both MariaDBs: `orderByRaw("data->>'n' asc")` is a text sort. MySQL 8.4 answered
 * correctly, which makes it the worst possible reference engine for this -- it passes by
 * accident and would have hidden the defect in any single-engine check.
 *
 * Ordering alone is only half of it. A keyset cursor compares on the same key the sort
 * uses, so a text ORDER BY and a numeric comparator -- or either of them disagreeing
 * about where missing values go -- drops and repeats records across pages rather than
 * merely listing them oddly. Every traversal test below therefore checks the UNION of
 * the pages against the unpaginated answer, which is the only assertion that can see a
 * skip.
 *
 * Numbers here stay inside the domain FIX-NUMERIC-01a verified. NUMERIC-DOMAIN-01 is not
 * reopened: out-of-domain values affect ordering and cursor boundaries too, and nothing
 * in this file claims otherwise.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);

    // The schema is what makes `n` numeric. Not the stored values, and not the cursor.
    $this->collection = Collection::factory()->create([
        'app_id' => $this->moziaApp->id,
        'schema' => ['fields' => [
            ['name' => 'n', 'type' => 'number', 'required' => false],
            ['name' => 'label', 'type' => 'string', 'required' => false],
        ]],
    ]);

    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

/** @return int the new record's id */
function orderingSeed(array $data, ?Collection $collection = null): int
{
    return Record::query()->create([
        'app_id' => test()->moziaApp->id,
        'collection_id' => ($collection ?? test()->collection)->id,
        'data' => $data,
    ])->id;
}

/**
 * Build the DTO through the real parser for conditions and ordering, then add the
 * pagination fields the parser only reads off a Request.
 */
function orderingQuery(string $order, array $where = [], int $limit = 20, ?string $cursor = null): QueryDTO
{
    $parsed = test()->parser->parseFromArray($where === [] ? null : $where, $order);

    return new QueryDTO(
        conditions: $parsed->conditions,
        orders: $parsed->orders,
        limit: $limit,
        cursor: $cursor,
    );
}

/** @return array<int, mixed> the `n` of every row, in the order returned */
function orderingValues(string $order, array $where = [], ?Collection $collection = null): array
{
    $result = test()->repository->query($collection ?? test()->collection, orderingQuery($order, $where));

    return $result['items']->map(fn (Record $r) => $r->data['n'] ?? null)->values()->all();
}

/** @return array<int, int> record ids, in the order returned */
function orderingIds(string $order, ?Collection $collection = null): array
{
    $result = test()->repository->query($collection ?? test()->collection, orderingQuery($order));

    return $result['items']->map(fn (Record $r) => $r->id)->values()->all();
}

/**
 * The cursor payload a client has to build for itself to begin a walk.
 *
 * The API does not emit a cursor for the first page: executeCursorQuery only runs when
 * a cursor is already present, so `next_cursor` is absent until you supply one. The
 * repository's own test in AdvancedArchitectureTest hand-builds this same token for the
 * same reason. Reproducing the format here is therefore not test convenience -- it is
 * what a caller must do, and if the shape ever drifts these walks fail.
 */
function orderingCursorFor(Record $record, string $field, bool $numeric = true): string
{
    $value = data_get($record->data, $field);

    return base64_encode(json_encode([
        'id' => $record->id,
        'field' => $field,
        'value' => $numeric && ! is_int($value) && ! is_float($value) ? null : $value,
    ]));
}

/**
 * Walk every page with the cursor and return the ids in traversal order.
 *
 * Deliberately returns the raw concatenation, duplicates included, so a test can see a
 * repeat rather than having it silently collapsed by a unique().
 *
 * @return array<int, int>
 */
function orderingWalk(string $order, int $pageSize, ?Collection $collection = null): array
{
    $collection ??= test()->collection;
    $field = ltrim($order, '-');

    $first = test()->repository->query($collection, orderingQuery($order, [], $pageSize));
    $ids = $first['items']->map(fn (Record $r) => $r->id)->values()->all();

    if ($first['items']->isEmpty()) {
        return $ids;
    }

    $cursor = orderingCursorFor($first['items']->last(), $field);
    $guard = 0;

    while ($cursor !== null) {
        $page = test()->repository->query($collection, orderingQuery($order, [], $pageSize, $cursor));

        foreach ($page['items'] as $record) {
            $ids[] = $record->id;
        }

        $cursor = $page['next_cursor'] ?? null;

        // A cursor that never clears is the failure this loop exists to catch; without a
        // bound the test would hang instead of reporting it.
        if (++$guard > 50) {
            throw new RuntimeException('cursor walk did not terminate');
        }
    }

    return $ids;
}

it('sorts a numeric field by value, not as text', function (): void {
    // The C4 fixture exactly. As text, "10" precedes "2" because "1" precedes "2".
    foreach ([10, 2, 9] as $n) {
        orderingSeed(['n' => $n]);
    }

    expect(orderingValues('n'))->toBe([2, 9, 10]);
});

it('reverses numeric ordering exactly', function (): void {
    foreach ([10, 2, 9] as $n) {
        orderingSeed(['n' => $n]);
    }

    expect(orderingValues('-n'))->toBe([10, 9, 2]);
});

it('keeps text fields sorting as text', function (): void {
    // The scope guard. Only a declared numeric field changes behaviour; `label` is a
    // string and "10" before "2" is the correct answer for it.
    foreach (['10', '2', '9'] as $label) {
        orderingSeed(['label' => $label]);
    }

    $labels = test()->repository->query(test()->collection, orderingQuery('label'))['items']
        ->map(fn (Record $r) => $r->data['label'])->values()->all();

    expect($labels)->toBe(['10', '2', '9']);
});

it('orders negatives and zero numerically', function (): void {
    foreach ([-10, -2, 0, 2, 10] as $n) {
        orderingSeed(['n' => $n]);
    }

    // As text this is the worst case: "-10" sorts before "-2", and both before "0".
    expect(orderingValues('n'))->toBe([-10, -2, 0, 2, 10]);
});

it('breaks ties on the record id, deterministically', function (): void {
    $ids = [];
    foreach ([5, 5, 5] as $n) {
        $ids[] = orderingSeed(['n' => $n]);
    }

    // Equal sort keys have no order of their own, so without a tiebreaker the engine may
    // return them however it likes -- and a cursor placed on one of them cannot tell the
    // other two apart. Ascending must give the ids ascending.
    expect(orderingIds('n'))->toBe($ids);
});

it('places missing and null values last, in both directions', function (): void {
    $two = orderingSeed(['n' => 2]);
    $ten = orderingSeed(['n' => 10]);
    $null = orderingSeed(['n' => null]);
    $absent = orderingSeed(['other' => 1]);

    // Last in BOTH directions, which is the policy, not an accident of the sort: the
    // missing group is ordered ahead of the key itself, so reversing the key does not
    // move it.
    //
    // Descending is therefore not a whole-list reverse -- it is the reverse of the
    // present values with the missing group pinned behind them. Inside that group the id
    // tiebreaker still runs in the primary direction, so it flips too. Both halves are
    // asserted here so neither can drift.
    expect(orderingIds('n'))->toBe([$two, $ten, $null, $absent])
        ->and(orderingIds('-n'))->toBe([$ten, $two, $absent, $null]);
});

it('puts a non-numeric legacy value in the same class as missing', function (): void {
    // Made explicit rather than left to the engine. A string in a declared numeric field
    // has no numeric position; FIX-NUMERIC-01a's expression yields NULL for it, so it
    // joins the missing group instead of sorting as text somewhere in the middle.
    $two = orderingSeed(['n' => 2]);
    $text = orderingSeed(['n' => 'not-a-number']);
    $null = orderingSeed(['n' => null]);

    expect(orderingIds('n'))->toBe([$two, $text, $null]);
});

it('walks every record exactly once at page sizes 1, 2 and 3', function (): void {
    foreach ([10, 2, 9, 0, -5] as $n) {
        orderingSeed(['n' => $n]);
    }

    $expected = orderingIds('n');
    expect($expected)->toHaveCount(5);

    foreach ([1, 2, 3] as $pageSize) {
        // Identity, not set equality: the walk must reproduce the unpaginated ORDER BY
        // exactly, with no duplicate and nothing dropped.
        expect(orderingWalk('n', $pageSize))->toBe($expected);
    }
});

it('walks ties without repeating or skipping any of them', function (): void {
    // Equal keys are where a keyset walk breaks: the boundary is the same value on both
    // sides of the page edge, so without the id tiebreaker in the comparator the page
    // either re-reads the row it stopped on or steps over its neighbours.
    foreach ([5, 5, 5, 5, 1] as $n) {
        orderingSeed(['n' => $n]);
    }

    $expected = orderingIds('n');

    foreach ([1, 2, 3] as $pageSize) {
        expect(orderingWalk('n', $pageSize))->toBe($expected);
    }
});

it('walks across the boundary into the missing group', function (): void {
    // The case a value-only comparator cannot answer at all: every comparison against
    // NULL is unknown, so the missing rows match no branch and the walk stops short of
    // them. Page size 2 puts the page edge inside the group.
    foreach ([3, 1] as $n) {
        orderingSeed(['n' => $n]);
    }
    orderingSeed(['n' => null]);
    orderingSeed(['other' => 1]);
    orderingSeed(['n' => 'text']);

    $expected = orderingIds('n');
    expect($expected)->toHaveCount(5);

    foreach ([1, 2, 3] as $pageSize) {
        expect(orderingWalk('n', $pageSize))->toBe($expected);
    }
});

it('walks descending with ties and missing values intact', function (): void {
    foreach ([7, 7, 2] as $n) {
        orderingSeed(['n' => $n]);
    }
    orderingSeed(['n' => null]);

    $expected = orderingIds('-n');

    foreach ([1, 2, 3] as $pageSize) {
        expect(orderingWalk('-n', $pageSize))->toBe($expected);
    }
});

it('does not let one collection leak into another collection ordering', function (): void {
    $other = Collection::factory()->create([
        'app_id' => $this->moziaApp->id,
        'schema' => ['fields' => [['name' => 'n', 'type' => 'number']]],
    ]);

    foreach ([2, 10] as $n) {
        orderingSeed(['n' => $n]);
    }
    foreach ([1, 3] as $n) {
        orderingSeed(['n' => $n], $other);
    }

    expect(orderingValues('n'))->toBe([2, 10])
        ->and(orderingValues('n', [], $other))->toBe([1, 3]);
});

it('does not let another app leak into an ordered cursor walk', function (): void {
    foreach ([2, 10] as $n) {
        orderingSeed(['n' => $n]);
    }

    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherCollection = Collection::factory()->create([
        'app_id' => $otherApp->id,
        'schema' => ['fields' => [['name' => 'n', 'type' => 'number']]],
    ]);
    Record::query()->create([
        'app_id' => $otherApp->id,
        'collection_id' => $otherCollection->id,
        'data' => ['n' => 5],   // would sort between 2 and 10 if the scope widened
    ]);

    // Page size 1, so the tenant boundary is crossed at every cursor step rather than
    // only in the first query.
    expect(orderingWalk('n', 1))->toHaveCount(2)
        ->and(orderingValues('n'))->toBe([2, 10]);
});

it('still filters numerically while ordering numerically', function (): void {
    // FIX-NUMERIC-01a must survive this change: the filter and the sort now share an
    // expression, so a regression in one would show here.
    foreach ([10, 2, 9] as $n) {
        orderingSeed(['n' => $n]);
    }
    orderingSeed(['n' => 'not-a-number']);

    expect(orderingValues('n', ['n' => ['$gt' => 1]]))->toBe([2, 9, 10]);
});

it('carries only the ordered field in the cursor, and reads it as the missing group', function (): void {
    // The token is base64 of plaintext JSON, so whatever it carries is readable by
    // anyone holding it. Two things are asserted: it names only the field actually
    // ordered on and the record id -- never other record data -- and a value that is not
    // a number is understood as the missing group rather than as a comparable value.
    //
    // DATA-01 is what keeps a hidden field out of here: ordering by a field redacted
    // from the caller is refused with 422 before a query runs, so no cursor is ever
    // built from one. This asserts the remaining half, that nothing else rides along.
    $two = orderingSeed(['n' => 2, 'label' => 'secret-ish']);
    orderingSeed(['n' => 'not-a-number', 'label' => 'other']);
    orderingSeed(['n' => null]);

    // Page two, so the response is in cursor mode and ends on the non-numeric row. The
    // first page cannot answer this: the API emits no cursor until one is supplied.
    $page = test()->repository->query(
        test()->collection,
        orderingQuery('n', [], 1, orderingCursorFor(Record::query()->find($two), 'n')),
    );

    $payload = json_decode(base64_decode($page['next_cursor']), true);

    expect(array_keys($payload))->toBe(['id', 'field', 'value'])
        ->and($payload['field'])->toBe('n')
        ->and(base64_decode($page['next_cursor']))->not->toContain('other');

    // And the boundary it encodes is the missing group: continuing from it reaches the
    // JSON-null row and stops, rather than restarting or skipping it.
    $next = test()->repository->query(
        test()->collection,
        orderingQuery('n', [], 1, $page['next_cursor']),
    );

    // array_key_exists, not ??: the row's `n` IS null, and `null ?? 'absent'` would
    // report the correct answer as a missing key.
    expect($next['items'])->toHaveCount(1)
        ->and(array_key_exists('n', $next['items']->first()->data))->toBeTrue()
        ->and($next['items']->first()->data['n'])->toBeNull();
});
