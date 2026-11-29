<?php

use App\Models\RecordVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
| DB-21c (QA F4): the Dashboard's DevTools record views follow G1 like every other record
| body -- a record's or a version's `data` is a JSON object, also when it is stored as a
| list (pre-1.2.0 rows, record versions) or the keys left after redaction are 0..n-1.
*/

beforeEach(function (): void {
    config()->set('mozia.devtools.enabled', true);
});

function devtoolsShapesContext(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    return [$owner, $app, $collection];
}

test('records by collection returns each record data as an object', function () {
    [$owner, $app, $collection] = devtoolsShapesContext();
    $listShaped = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['a', 'b']]);
    $legacy = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['seed' => true]]);
    DB::table('records')->where('id', $legacy->id)->update(['data' => '["legacy"]']);

    $body = json_decode((string) $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/records-by-collection?collection_id={$collection->id}")
        ->assertOk()
        ->getContent());

    $byId = collect($body->data)->keyBy('id');

    expect($byId[$listShaped->id]->data)->toEqual((object) ['0' => 'a', '1' => 'b'])
        ->and($byId[$legacy->id]->data)->toEqual((object) ['0' => 'legacy']);
});

test('record versions return each version data as an object', function () {
    [$owner, $app, $collection] = devtoolsShapesContext();
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['title' => 'now']]);

    foreach ([['x', 'y'], []] as $i => $data) {
        RecordVersion::query()->create([
            'record_id' => $record->id,
            'collection_id' => $collection->id,
            'app_id' => $app->id,
            'data' => $data,
            'operation' => 'updated',
            'actor_id' => $owner->id,
            'created_at' => now()->addSeconds($i),
        ]);
    }

    $body = json_decode((string) $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/record-versions?record_id={$record->id}")
        ->assertOk()
        ->getContent());

    $versions = collect($body->data)->filter(fn (object $version): bool => $version->operation === 'updated')->values();

    expect($versions)->toHaveCount(2)
        ->and($versions[0]->data)->toEqual((object) ['0' => 'x', '1' => 'y'])
        ->and($versions[1]->data)->toEqual(new stdClass);
});
