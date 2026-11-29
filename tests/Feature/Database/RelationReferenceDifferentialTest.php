<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Schema\LegacyRelationDeleteRules;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| DB-8 -- the A2 reference SQL agrees with its definition on every engine
|--------------------------------------------------------------------------
|
| LegacyRelationDeleteRules::referencedIds() is what counts as a reference. Each value
| below is stored on a referencing record, read back from the engine under test (MySQL
| normalises JSON, MariaDB keeps it verbatim), and judged twice: by referencedIds() on
| the value as read back, and by the dialect's SQL. The two must agree exactly -- a
| reference the SQL misses would let a restricted delete through, and one it invents
| would refuse a delete nothing protects.
|
| Not in the corpus: an object whose keys are exactly "0".."n-1". PHP decodes it to a
| list, so referencedIds() reads its values, while every engine's SQL sees an object and
| reads nothing. DB-21 (G3) stores such values as lists; until then this is a documented
| under-inclusion on every engine, PostgreSQL included (pre-existing).
*/

function rrdEngineSupported(): bool
{
    return app(DialectResolver::class)->for()->engine()->isSupported();
}

/**
 * Values of the `ref` field, as raw JSON text so numbers keep the spelling they were
 * written with. `%d` is the target id; `%n` is another existing id.
 *
 * @return array<string, string>
 */
function rrdCorpus(): array
{
    return [
        'integer' => '%d',
        'numeric string' => '"%d"',
        'decimal number' => '%d.0',
        'fraction number' => '%d.75',
        'exponent number' => '%de0',
        'zero-padded string' => '"0%d"',
        'spaced string' => '" %d "',
        'leading-space string' => '" %d"',
        'trailing-space string' => '"%d "',
        'tab and newline string' => '"\t%d\n"',
        'plus string' => '"+%d"',
        'exponent string' => '"%de0"',
        'padded exponent string' => '"%de00000"',
        'fraction string' => '"%d.9"',
        'trailing-dot string' => '"%d."',
        'huge exponent string' => '"1e9999"',
        'negative string' => '"-%d"',
        'negative number' => '-%d',
        'other id' => '%n',
        'digits after the id' => '"%d1"',
        'letters after the id' => '"%dabc"',
        'hex string' => '"0x1"',
        'empty string' => '""',
        'boolean' => 'true',
        'null' => 'null',
        'object' => '{"id": %d}',
        'nested list' => '[[%d]]',
        'list with the id' => '[%n, %d]',
        'list with the id as a string' => '["x", "%d"]',
        'list with the id as a decimal' => '[%d.0]',
        'list without the id' => '[%n, "abc", null, true]',
        'empty list' => '[]',
        'list of objects' => '[{"id": %d}]',
    ];
}

test('the reference SQL names exactly the records referencedIds() names', function (string $case, string $json): void {
    $app = App::factory()->create();
    $targets = Collection::factory()->create(['app_id' => $app->id, 'name' => 'targets', 'schema' => null]);
    $refs = Collection::factory()->create(['app_id' => $app->id, 'name' => 'refs', 'schema' => null]);
    $target = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);
    $other = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);
    $gone = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);

    $value = strtr($json, ['%d' => (string) $target->id, '%n' => (string) $other->id]);
    $id = DB::table('records')->insertGetId([
        'app_id' => $app->id,
        'collection_id' => $refs->id,
        'data' => '{"ref": '.$value.'}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // The oracle judges the value as this engine stores and returns it.
    $stored = Record::query()->findOrFail($id)->data['ref'] ?? null;
    $expected = in_array((int) $target->id, LegacyRelationDeleteRules::referencedIds($stored), true);

    $relations = app(DialectResolver::class)->for()->relations();
    $query = fn () => Record::query()->whereKey($id);
    $data = fn ($builder): string => $builder->getQuery()->getGrammar()->wrap($builder->qualifyColumn('data'));

    $byId = $query();
    $fragment = $relations->referencesId($data($byId), 'ref', (int) $target->id);
    $sqlNames = $byId->whereRaw($fragment->sql, $fragment->bindings)->exists();

    expect($sqlNames)->toBe($expected, "{$case}: stored ".json_encode($stored));

    // The live-record form: every record of `targets` is live; then, soft-deleted, none is.
    $live = $query();
    $fragment = $relations->referencesLiveRecordIn($data($live), 'ref', (int) $app->id, (int) $targets->id);
    $liveIds = [(int) $target->id, (int) $other->id, (int) $gone->id];
    $expectLive = array_intersect(LegacyRelationDeleteRules::referencedIds($stored), $liveIds) !== [];

    expect($live->whereRaw($fragment->sql, $fragment->bindings)->exists())->toBe($expectLive, "{$case} (live)");

    $target->delete();
    $other->delete();
    $gone->delete();

    $none = $query();
    $fragment = $relations->referencesLiveRecordIn($data($none), 'ref', (int) $app->id, (int) $targets->id);

    expect($none->whereRaw($fragment->sql, $fragment->bindings)->exists())->toBeFalse("{$case} (all deleted)");
})->with(function (): array {
    return collect(rrdCorpus())->map(fn (string $json, string $case): array => [$case, $json])->all();
})->skip(fn (): bool => ! rrdEngineSupported(), 'not a supported engine');

test('a missing field, and a field of another name, name nothing', function (): void {
    $app = App::factory()->create();
    $targets = Collection::factory()->create(['app_id' => $app->id, 'name' => 'targets', 'schema' => null]);
    $refs = Collection::factory()->create(['app_id' => $app->id, 'name' => 'refs', 'schema' => null]);
    $target = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $refs->id, 'data' => ['other' => $target->id, 'ref.x' => $target->id]]);

    $relations = app(DialectResolver::class)->for()->relations();

    foreach (['ref', 'ref.x'] as $field) {
        $query = Record::query()->whereKey($record->id);
        $fragment = $relations->referencesId($query->getQuery()->getGrammar()->wrap($query->qualifyColumn('data')), $field, (int) $target->id);

        // `ref` is absent; `ref.x` is one key with a dot in it, and does name the target.
        expect($query->whereRaw($fragment->sql, $fragment->bindings)->exists())->toBe($field === 'ref.x', $field);
    }
})->skip(fn (): bool => ! rrdEngineSupported(), 'not a supported engine');
