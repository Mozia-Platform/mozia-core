<?php

use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryParser;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * D4 / D4a -- record sort and string comparison are byte order, the same on every engine.
 *
 * Strings compare by their UTF-8 bytes, which is code point order: "B" < "a" < "é", and a
 * trailing space is significant. Before 1.2.0 PostgreSQL used the database collation
 * (en_US.UTF-8 on most installs: "a" < "B"), MariaDB sorted the quoted JSON rendering, and
 * MySQL sorted JSON values by its own JSON comparison.
 *
 * D4a: every ordering but a declared number is the key tuple [number, text]. Numbers come
 * first, numerically; then strings and booleans ('true'/'false') in byte order; then arrays,
 * objects, JSON null and a missing key, as one missing group ordered by id. The missing
 * group is last in both directions, and so is each key's own NULLs, so a descending order
 * still lists numbers before strings.
 *
 * Every assertion compares record ids in order, and every walk is compared with the
 * unpaginated answer, which is the only comparison that can see a skip or a repeat.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create([
        'app_id' => $this->moziaApp->id,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => false]]],
    ]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

/**
 * One record per label, created in this order, so ids ascend in it.
 *
 * @param  array<string, array<string, mixed>>  $rows
 * @return array<string, int>
 */
function bosSeed(array $rows): array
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

/** @return array<string, array<string, mixed>> the mixed-type fixture on the undeclared field `v` */
function bosMixed(): array
{
    return [
        'n10' => ['v' => 10],
        'sB' => ['v' => 'B'],
        'arr' => ['v' => [1, 2]],
        'sE' => ['v' => 'é'],
        'n2' => ['v' => 2],
        'sa' => ['v' => 'a'],
        'bTrue' => ['v' => true],
        'obj' => ['v' => ['a' => 1]],
        'saSpace' => ['v' => 'a '],
        'nNeg' => ['v' => -1],
        'sZ' => ['v' => 'Z'],
        'saa' => ['v' => 'aa'],
        'jsonNull' => ['v' => null],
        'bFalse' => ['v' => false],
        'sb' => ['v' => 'b'],
        'nFrac' => ['v' => 1.5],
        'sDigits' => ['v' => '10'],
        'sEmpty' => ['v' => ''],
        'absent' => ['other' => 1],
    ];
}

function bosQuery(?string $order, array $where = [], int $limit = 50, ?string $cursor = null, string $direction = 'after'): QueryDTO
{
    $parsed = test()->parser->parseFromArray($where === [] ? null : $where, $order);

    return new QueryDTO(
        conditions: $parsed->conditions,
        orders: $parsed->orders,
        limit: $limit,
        cursor: $cursor,
        cursorDirection: $direction,
    );
}

/** @return array<int, int> record ids in the order returned */
function bosIds(string $order, array $where = []): array
{
    return test()->repository->query(test()->collection, bosQuery($order, $where))['items']
        ->map(fn (Record $r) => $r->id)->values()->all();
}

/** @return array<int, int> matching record ids, sorted */
function bosMatch(array $where): array
{
    $ids = bosIds('id', $where);
    sort($ids);

    return $ids;
}

/**
 * @param  array<string, int>  $ids
 * @param  array<int, string>  $labels
 * @return array<int, int>
 */
function bosPick(array $ids, array $labels, bool $sorted = false): array
{
    $picked = array_map(static fn (string $l): int => $ids[$l], $labels);

    if ($sorted) {
        sort($picked);
    }

    return $picked;
}

/**
 * Walk forward from the first page with next_cursor, then back from the last page with
 * prev_cursor. Raw concatenations, so a repeat is visible.
 *
 * @return array{forward: array<int, int>, backward: array<int, int>}
 */
function bosWalk(string $order, int $limit): array
{
    $pages = [];
    $page = test()->repository->query(test()->collection, bosQuery($order, [], $limit));

    for ($guard = 0; ; $guard++) {
        if ($guard > 60) {
            throw new RuntimeException('forward walk did not terminate');
        }

        $pages[] = $page;

        if (($page['next_cursor'] ?? null) === null) {
            break;
        }

        $page = test()->repository->query(test()->collection, bosQuery($order, [], $limit, $page['next_cursor']));
    }

    $forward = [];
    foreach ($pages as $p) {
        foreach ($p['items'] as $record) {
            $forward[] = $record->id;
        }
    }

    $back = [];
    $prev = $pages[count($pages) - 1]['prev_cursor'] ?? null;

    for ($guard = 0; $prev !== null; $guard++) {
        if ($guard > 60) {
            throw new RuntimeException('backward walk did not terminate');
        }

        $page = test()->repository->query(test()->collection, bosQuery($order, [], $limit, $prev, 'before'));
        array_unshift($back, $page['items']->map(fn (Record $r) => $r->id)->values()->all());
        $prev = $page['prev_cursor'] ?? null;
    }

    $lastPage = $pages[count($pages) - 1]['items']->map(fn (Record $r) => $r->id)->values()->all();

    return ['forward' => $forward, 'backward' => array_merge(...$back, ...[$lastPage])];
}

it('orders strings by code point on every engine', function (): void {
    $ids = bosSeed([
        'sE' => ['v' => 'é'],
        'sa' => ['v' => 'a'],
        'sB' => ['v' => 'B'],
        'sZ' => ['v' => 'Z'],
        'sb' => ['v' => 'b'],
    ]);

    // Byte order: 'B' (0x42) < 'Z' (0x5A) < 'a' (0x61) < 'b' < 'é' (0xC3 0xA9). A locale
    // collation answers a, B, b, é, Z or similar, and differed between servers.
    expect(bosIds('v'))->toBe(bosPick($ids, ['sB', 'sZ', 'sa', 'sb', 'sE']))
        ->and(bosIds('-v'))->toBe(bosPick($ids, ['sE', 'sb', 'sa', 'sZ', 'sB']));
});

it('orders a mixed undeclared field as numbers, then strings and booleans, then the missing group', function (): void {
    $ids = bosSeed(bosMixed());

    $text = ['sEmpty', 'sDigits', 'sB', 'sZ', 'sa', 'saSpace', 'saa', 'sb', 'bFalse', 'bTrue', 'sE'];

    expect(bosIds('v'))->toBe(bosPick($ids, [
        'nNeg', 'nFrac', 'n2', 'n10',
        ...$text,
        // D4a: containers and JSON null have no sort key; with the missing key they are
        // one group, by id.
        'arr', 'obj', 'jsonNull', 'absent',
    ]));

    // Each key keeps its NULLs last, so numbers still lead a descending order, and the
    // missing group is last with its ids descending.
    expect(bosIds('-v'))->toBe(bosPick($ids, [
        'n10', 'n2', 'nFrac', 'nNeg',
        ...array_reverse($text),
        'absent', 'jsonNull', 'obj', 'arr',
    ]));
});

it('puts a number stored in a declared text field before its strings (D4a)', function (): void {
    $ids = bosSeed([
        'sB' => ['title' => 'B'],
        'n9' => ['title' => 9],
        'sa' => ['title' => 'a'],
        'arr' => ['title' => ['x']],
        'n10' => ['title' => 10],
        'absent' => ['other' => 1],
    ]);

    expect(bosIds('title'))->toBe(bosPick($ids, ['n9', 'n10', 'sB', 'sa', 'arr', 'absent']));
});

it('compares strings in byte order in range filters, with trailing spaces significant', function (): void {
    $ids = bosSeed(bosMixed());

    // Strings only: numbers, booleans, containers and null never take part.
    expect(bosMatch(['v' => ['$gt' => 'Z']]))->toBe(bosPick($ids, ['sa', 'saSpace', 'saa', 'sb', 'sE'], true))
        ->and(bosMatch(['v' => ['$lt' => 'a']]))->toBe(bosPick($ids, ['sEmpty', 'sDigits', 'sB', 'sZ'], true))
        ->and(bosMatch(['v' => ['$gt' => 'a']]))->toBe(bosPick($ids, ['saSpace', 'saa', 'sb', 'sE'], true))
        ->and(bosMatch(['v' => ['$lte' => 'a']]))->toBe(bosPick($ids, ['sEmpty', 'sDigits', 'sB', 'sZ', 'sa'], true))
        ->and(bosMatch(['v' => ['$gte' => 'é']]))->toBe(bosPick($ids, ['sE'], true))
        ->and(bosMatch(['v' => ['$gte' => 'B', '$lt' => 'a']]))->toBe(bosPick($ids, ['sB', 'sZ'], true));
});

it('walks a mixed undeclared field once each way, at every page size and in both directions', function (): void {
    bosSeed(bosMixed());

    foreach (['v', '-v'] as $order) {
        $expected = bosIds($order);
        expect($expected)->toHaveCount(19);

        foreach ([1, 2, 3, 5, 19] as $limit) {
            $walk = bosWalk($order, $limit);

            // Pages that end on an array, an object, a boolean or JSON null continue: an
            // array or object is carried as null, the missing group's position.
            expect($walk['forward'])->toBe($expected, "order {$order}, limit {$limit}: forward")
                ->and($walk['backward'])->toBe($expected, "order {$order}, limit {$limit}: backward");
        }
    }
});

it('walks an undeclared boolean field with ties without repeating or skipping (F-1)', function (): void {
    bosSeed([
        't1' => ['v' => true], 'f1' => ['v' => false], 't2' => ['v' => true],
        'f2' => ['v' => false], 't3' => ['v' => true], 'none' => ['other' => 1], 'f3' => ['v' => false],
    ]);

    foreach (['v', '-v'] as $order) {
        $expected = bosIds($order);
        expect($expected)->toHaveCount(7);

        foreach ([1, 2, 3] as $limit) {
            $walk = bosWalk($order, $limit);

            expect($walk['forward'])->toBe($expected, "order {$order}, limit {$limit}: forward")
                ->and($walk['backward'])->toBe($expected, "order {$order}, limit {$limit}: backward");
        }
    }
});

it('walks long strings that share a prefix past any sort-length limit exactly once (Q7)', function (): void {
    // Longer than 1024 bytes in common, so MySQL and MariaDB, which sort only the first
    // max_sort_length bytes, would have disagreed with the comparator. Their order among
    // themselves is the engine's (by id on the MySQL family, by the whole string on
    // PostgreSQL); what must hold everywhere is that the walk reproduces the order.
    $prefix = str_repeat('é', 600);
    bosSeed([
        'longC' => ['v' => $prefix.'c'],
        'longA' => ['v' => $prefix.'a'],
        'longB' => ['v' => $prefix.'b'],
        'short' => ['v' => 'z'],
        'other' => ['v' => 'é'],
    ]);

    foreach (['v', '-v'] as $order) {
        $expected = bosIds($order);
        expect($expected)->toHaveCount(5);

        foreach ([1, 2] as $limit) {
            $walk = bosWalk($order, $limit);

            expect($walk['forward'])->toBe($expected, "order {$order}, limit {$limit}: forward")
                ->and($walk['backward'])->toBe($expected, "order {$order}, limit {$limit}: backward");
        }
    }
});
