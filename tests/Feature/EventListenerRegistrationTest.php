<?php

use App\Events\CollectionCreated;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Listeners\CreateCollectionPartition;
use App\Listeners\InvalidateRecordCache;
use App\Listeners\RecordVersionHistory;
use App\Listeners\TrackEventAnalytics;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * REL-14 G11 -- every listener runs once per event.
 *
 * AppServiceProvider::configureEvents() registers the app's listeners explicitly, and
 * Laravel's event discovery registered everything in app/Listeners a second time (as
 * `Listener@handle`). Each record write therefore queued two RecordVersionHistory jobs
 * and stored two version rows, and the record cache was invalidated twice. The G11
 * queue rehearsal measured 90 version rows for 45 writes. Present since the initial
 * snapshot; the backend suite never counted.
 */
function elrListenerCounts(string $event): array
{
    $names = array_map(
        fn ($listener) => is_string($listener) ? explode('@', $listener)[0] : 'closure',
        Event::getRawListeners()[$event] ?? [],
    );

    return array_count_values($names);
}

it('registers each app listener exactly once for its event', function (string $event, string $listener): void {
    expect(elrListenerCounts($event)[$listener] ?? 0)->toBe(1);
})->with([
    'version history on create' => [RecordCreated::class, RecordVersionHistory::class],
    'version history on update' => [RecordUpdated::class, RecordVersionHistory::class],
    'version history on delete' => [RecordDeleted::class, RecordVersionHistory::class],
    'cache invalidation on create' => [RecordCreated::class, InvalidateRecordCache::class],
    // Analytics binds each concrete MoziaEvent since PL-F2-1 (never the abstract parent,
    // which Laravel does not dispatch); assert it is registered exactly once on a concrete one.
    'analytics on create' => [RecordCreated::class, TrackEventAnalytics::class],
    'collection partition' => [CollectionCreated::class, CreateCollectionPartition::class],
]);

it('writes one version row per record event', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    $before = DB::table('record_versions')->where('record_id', $record->id)->count();

    event(new RecordCreated($app, $record));
    event(new RecordUpdated($app, $record));

    expect(DB::table('record_versions')->where('record_id', $record->id)->count() - $before)->toBe(2);
});
