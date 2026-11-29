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
| The values are written with DB::table, past the API and DB-21's canonicalisation, as a
| row stored before 1.2.0 may be. That includes objects keyed exactly "0".."n-1" in or out
| of order, which are the lists they represent (PGC-11), and strings padded with Unicode
| spaces, which name nothing and must not fail the numeric cast (PGC-12).
*/

function rrdEngineSupported(): bool
{
    return app(DialectResolver::class)->for()->engine()->isSupported();
}

/**
 * Values of the `ref` field, as raw JSON text so numbers keep the spelling they were
 * written with. `%d` is the target id; `%n` is another record of the same collection;
 * `%r` is a live record of another collection of the app, `%x` a live record of another
 * app's collection of the same name: neither is in the target collection.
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
        'leading tab and newline string' => '"\t\n%d"',
        'leading newline and tab, trailing carriage return string' => '"\n\t%d\r\n"',
        'vertical tab and form feed string' => '"\u000b\f%d"',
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
        'index-keyed object' => '{"0": %n, "1": %d}',
        'index-keyed object out of order' => '{"1": %d, "0": %n}',
        'index-keyed object, ten keys' => '{"0": 0, "1": 0, "2": 0, "3": 0, "4": 0, "5": 0, "6": 0, "7": 0, "8": 0, "9": 0, "10": %d}',
        'index-keyed object with a string id' => '{"0": "%d"}',
        'object with a gap in its keys' => '{"0": %n, "2": %d}',
        'object with a padded key' => '{"00": %d}',
        'object with a word key' => '{"0": %n, "id": %d}',
        'index-keyed object of objects' => '{"0": {"id": %d}}',
        'empty object' => '{}',
        'em space string' => '"\u2003%d"',
        'no-break space string' => '"\u00a0%d "',
        'trailing ideographic space string' => '"%d\u3000"',
        // ICU's $ would match before these (QA2-DB8-1); the MySQL family ends at \z.
        'trailing line separator string' => '"%d\u2028"',
        'trailing paragraph separator string' => '"%d\u2029"',
        'trailing next-line string' => '"%d\u0085"',
        // The live-record form looks only in the target collection of the target app.
        'live record of another collection' => '%r',
        'live record of another app' => '%x',
        'list of records outside the target collection' => '[%r, "%x"]',
    ];
}

test('the reference SQL names exactly the records referencedIds() names', function (string $case, string $json): void {
    $app = App::factory()->create();
    $targets = Collection::factory()->create(['app_id' => $app->id, 'name' => 'targets', 'schema' => null]);
    $refs = Collection::factory()->create(['app_id' => $app->id, 'name' => 'refs', 'schema' => null]);
    $target = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);
    $other = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);
    $gone = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $targets->id, 'data' => []]);

    $sibling = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $refs->id, 'data' => []]);
    $otherApp = App::factory()->create();
    $foreignTargets = Collection::factory()->create(['app_id' => $otherApp->id, 'name' => 'targets', 'schema' => null]);
    $foreign = Record::factory()->create(['app_id' => $otherApp->id, 'collection_id' => $foreignTargets->id, 'data' => []]);

    $value = strtr($json, [
        '%d' => (string) $target->id,
        '%n' => (string) $other->id,
        '%r' => (string) $sibling->id,
        '%x' => (string) $foreign->id,
    ]);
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
