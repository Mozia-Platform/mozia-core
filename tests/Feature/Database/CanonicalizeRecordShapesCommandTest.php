<?php

use App\Models\User;
use App\Support\Records\LegacyRecordShapes;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
| DB-21b: pre-1.2.0 records whose stored top-level `data` is a JSON array are converted only
| on request, by `mozia:records:canonicalize-shapes --apply`. A legacy row is made by
| writing the column directly, as 1.1.x stored it; every other row must come out of the
| command byte for byte as it went in.
*/

function legacyShapesApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    return [$app, $collection];
}

function legacyShapesRecord(App $app, Collection $collection, string $storedData): Record
{
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['seed' => true]]);

    DB::table('records')->where('id', $record->id)->update(['data' => $storedData]);

    return $record;
}

function legacyShapesStored(Record $record): string
{
    return (string) DB::table('records')->where('id', $record->id)->value('data');
}

function legacyShapesIsList(Record $record): bool
{
    return is_array(json_decode(legacyShapesStored($record)));
}

test('a dry run is the default and changes nothing', function () {
    [$app, $collection] = legacyShapesApp();
    $legacy = legacyShapesRecord($app, $collection, '["a","b"]');
    $before = legacyShapesStored($legacy);

    $this->artisan('mozia:records:canonicalize-shapes')
        ->expectsOutputToContain('1 record(s) store their top-level data as a list')
        ->expectsOutputToContain('Dry run: nothing was changed')
        ->assertSuccessful();

    expect(legacyShapesStored($legacy))->toBe($before)
        ->and(legacyShapesIsList($legacy))->toBeTrue()
        ->and(app(LegacyRecordShapes::class)->count())->toBe(1);
});

test('--apply converts only list-shaped rows, keeps every other row and updated_at, and is idempotent', function () {
    [$app, $collection] = legacyShapesApp();
    $legacy = legacyShapesRecord($app, $collection, '["a",{"1":"y","0":"x"}]');
    $trashed = legacyShapesRecord($app, $collection, '["t"]');
    Record::query()->whereKey($trashed->id)->delete();
    $object = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['title' => 'kept', 'm' => ['10' => 'a']]]);
    $objectBefore = legacyShapesStored($object);
    $updatedAt = DB::table('records')->where('id', $legacy->id)->value('updated_at');

    $this->artisan('mozia:records:canonicalize-shapes', ['--apply' => true, '--batch' => 1])
        ->expectsOutputToContain('Converted 2 of 2 record(s); 0 left.')
        ->assertSuccessful();

    // The same document the RecordData cast writes: an index-keyed object at the top, the
    // shape rules below (keys 0..n-1 out of order are the list).
    expect(json_decode(legacyShapesStored($legacy), true))->toBe(['a', ['x', 'y']])
        ->and(json_decode(legacyShapesStored($legacy)))->toBeInstanceOf(stdClass::class)
        ->and(json_decode(legacyShapesStored($trashed)))->toBeInstanceOf(stdClass::class)
        ->and(legacyShapesStored($object))->toBe($objectBefore)
        ->and(DB::table('records')->where('id', $legacy->id)->value('updated_at'))->toBe($updatedAt)
        ->and(Record::query()->findOrFail($legacy->id)->data)->toBe(['a', ['x', 'y']])
        ->and(app(LegacyRecordShapes::class)->count())->toBe(0);

    $this->artisan('mozia:records:canonicalize-shapes', ['--apply' => true])
        ->expectsOutputToContain('Nothing to do')
        ->assertSuccessful();
});

test('--app limits the conversion to one app', function () {
    [$appA, $collectionA] = legacyShapesApp();
    [$appB, $collectionB] = legacyShapesApp();
    $inA = legacyShapesRecord($appA, $collectionA, '["a"]');
    $inB = legacyShapesRecord($appB, $collectionB, '["b"]');

    $this->artisan('mozia:records:canonicalize-shapes', ['--apply' => true, '--app' => (string) $appA->id])
        ->assertSuccessful();

    expect(legacyShapesIsList($inA))->toBeFalse()
        ->and(legacyShapesIsList($inB))->toBeTrue()
        ->and(app(LegacyRecordShapes::class)->count())->toBe(1)
        ->and(app(LegacyRecordShapes::class)->count($appB->id))->toBe(1);
});

test('records written by 1.2.0, list-shaped or empty, are never counted as legacy', function () {
    [$app, $collection] = legacyShapesApp();
    Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['a', 'b']]);
    Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => []]);

    expect(app(LegacyRecordShapes::class)->count())->toBe(0);
});
