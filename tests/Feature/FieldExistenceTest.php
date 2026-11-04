<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;

/**
 * FIX-QUERY-C1 -- a field present with JSON null exists.
 *
 * DB-COMPAT-02 measured C1's matched_count = 1 against a contract of 2 on PostgreSQL 16;
 * MySQL 8.4, MariaDB 10.11 and 11.4 were already correct. The cause is that `$exists` was
 * answered from the TEXT path, and `data->>'s'` yields SQL NULL for a missing key and for
 * a stored JSON null alike -- so a record holding `{"s": null}` was reported as not having
 * the field at all.
 *
 * The contract: `$exists: true` means the key is present even when its value is JSON null;
 * `$exists: false` means the key is absent; the two states stay distinct. That is Parse's
 * behaviour, and it is the one Mozia's API documents.
 *
 * Assertions name record ids rather than counting matches, because C2 showed a correct
 * count hiding the wrong record. The two states here are exactly one record apart, so a
 * count alone cannot tell "found the null" from "found something else".
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

function c1Seed(array $rows): array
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
function c1Match(array $where): array
{
    $dto = test()->parser->parseFromArray($where);
    $result = test()->repository->query(test()->collection, $dto);

    $ids = $result['items']->map(fn (Record $r) => $r->id)->values()->all();
    sort($ids);

    return $ids;
}

it('reports a field present with JSON null as existing', function (): void {
    $ids = c1Seed([
        'string' => ['s' => 'John'],
        'jsonNull' => ['s' => null],
        'absent' => ['other' => 1],
    ]);

    // The C1 contract itself. PostgreSQL returned only the string record.
    expect(c1Match(['s' => ['$exists' => true]]))
        ->toBe([$ids['string'], $ids['jsonNull']]);
});

it('reports only the absent field for $exists false', function (): void {
    $ids = c1Seed([
        'string' => ['s' => 'John'],
        'jsonNull' => ['s' => null],
        'absent' => ['other' => 1],
    ]);

    // The complement. If this and the test above do not partition the collection, one of
    // the two states has been lost -- which is precisely the defect.
    expect(c1Match(['s' => ['$exists' => false]]))->toBe([$ids['absent']]);
});

it('keeps JSON null and a missing field distinct', function (): void {
    $ids = c1Seed([
        'jsonNull' => ['s' => null],
        'absent' => ['other' => 1],
    ]);

    // Stated as the invariant rather than as two counts: the same query must not return
    // both, and must not return neither.
    expect(c1Match(['s' => ['$exists' => true]]))->toBe([$ids['jsonNull']])
        ->and(c1Match(['s' => ['$exists' => false]]))->toBe([$ids['absent']]);
});

it('reports every stored JSON type as existing', function (): void {
    $ids = c1Seed([
        'string' => ['v' => 'John'],
        'emptyString' => ['v' => ''],
        'number' => ['v' => 42],
        'zero' => ['v' => 0],
        'boolTrue' => ['v' => true],
        'boolFalse' => ['v' => false],
        'jsonNull' => ['v' => null],
        'array' => ['v' => [1, 2]],
        'object' => ['v' => ['a' => 1]],
        'emptyArray' => ['v' => []],
    ]);

    // Falsy-but-present values are where an existence check most easily goes wrong: 0, '',
    // false and [] are all present and must all be reported so.
    expect(c1Match(['v' => ['$exists' => true]]))->toBe(array_values($ids))
        ->and(c1Match(['v' => ['$exists' => false]]))->toBe([]);
});

it('applies the same semantics to a nested JSON null', function (): void {
    $ids = c1Seed([
        'nestedValue' => ['author' => ['name' => 'John']],
        'nestedNull' => ['author' => ['name' => null]],
        'nestedMissing' => ['author' => ['other' => 1]],
        'parentMissing' => ['unrelated' => 1],
    ]);

    // The JSON-typed path has to be chained the same way as the text path, and a nested
    // null is where a half-converted expression shows up.
    expect(c1Match(['author.name' => ['$exists' => true]]))
        ->toBe([$ids['nestedValue'], $ids['nestedNull']])
        ->and(c1Match(['author.name' => ['$exists' => false]]))
        ->toBe([$ids['nestedMissing'], $ids['parentMissing']]);
});

it('treats a missing parent as a missing nested field', function (): void {
    $ids = c1Seed([
        'present' => ['author' => ['name' => 'John']],
        'noParent' => ['title' => 'x'],
    ]);

    expect(c1Match(['author.name' => ['$exists' => true]]))->toBe([$ids['present']])
        ->and(c1Match(['author.name' => ['$exists' => false]]))->toBe([$ids['noParent']]);
});

it('does not change $ne semantics for a null or missing field', function (): void {
    $ids = c1Seed([
        'john' => ['s' => 'John'],
        'jane' => ['s' => 'Jane'],
        'jsonNull' => ['s' => null],
        'absent' => ['other' => 1],
    ]);

    // $ne shares jsonNullCheck(), which this change deliberately leaves alone. A null or
    // missing field satisfies $ne today; if that moved, the fix reached further than C1.
    expect(c1Match(['s' => ['$ne' => 'John']]))
        ->toBe([$ids['jane'], $ids['jsonNull'], $ids['absent']]);
});

it('leaves equality and numeric filtering unchanged', function (): void {
    $ids = c1Seed([
        'john' => ['s' => 'John'],
        'jsonNull' => ['s' => null],
        'nine' => ['n' => 9],
    ]);

    expect(c1Match(['s' => 'John']))->toBe([$ids['john']])
        ->and(c1Match(['n' => ['$gt' => 5]]))->toBe([$ids['nine']]);
});

it('scopes existence queries to the calling collection', function (): void {
    $other = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $other->id,
        'data' => ['s' => null],
    ]);

    $ids = c1Seed(['mine' => ['s' => null]]);

    expect(c1Match(['s' => ['$exists' => true]]))->toBe([$ids['mine']]);
});

it('scopes existence queries to the calling app', function (): void {
    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherCollection = Collection::factory()->create(['app_id' => $otherApp->id]);
    Record::query()->create([
        'app_id' => $otherApp->id,
        'collection_id' => $otherCollection->id,
        'data' => ['s' => null],
    ]);

    $ids = c1Seed(['mine' => ['s' => null]]);

    // A JSON-null record in another tenant must not become visible just because the
    // existence expression changed.
    expect(c1Match(['s' => ['$exists' => true]]))->toBe([$ids['mine']]);
});

it('builds the existence check without binding caller text into the SQL', function (): void {
    c1Seed(['jsonNull' => ['s' => null]]);

    $captured = [];
    DB::listen(function ($q) use (&$captured): void {
        $captured[] = $q;
    });

    c1Match(['s' => ['$exists' => true]]);

    $selects = array_values(array_filter(
        $captured,
        static fn ($q): bool => str_contains($q->sql, 'records') && str_contains(strtolower($q->sql), 'select'),
    ));

    expect($selects)->not->toBeEmpty();

    // The field name is part of the path expression, so it is validated and quoted by the
    // existing path builder rather than bound. What must never appear is a raw question
    // mark from PostgreSQL's jsonb existence operator, which would collide with PDO's
    // positional placeholders -- the reason `data ? 's'` was not used.
    foreach ($selects as $query) {
        expect($query->sql)->not->toContain('data ?')
            ->and($query->sql)->not->toContain("data->'s' ?");
    }
});
