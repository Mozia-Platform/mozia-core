<?php

use App\Events\AppCreated;
use App\Events\MoziaEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

/*
 * PL-F2-1: TrackEventAnalytics was registered on the abstract MoziaEvent, which Laravel
 * never dispatches (listeners fire for an event's own class, not a parent), so no
 * `platform.*` analytics event was ever recorded on any engine. It is now registered for
 * every concrete event.
 */

$concreteEvents = [
    \App\Events\AppCreated::class,
    \App\Events\AppUserLoggedIn::class,
    \App\Events\AppUserRegistered::class,
    \App\Events\CollectionCreated::class,
    \App\Events\CollectionDeleted::class,
    \App\Events\FileDeleted::class,
    \App\Events\FileUploaded::class,
    \App\Events\RecordCreated::class,
    \App\Events\RecordDeleted::class,
    \App\Events\RecordUpdated::class,
];

test('every concrete MoziaEvent has a listener registered', function (string $event) {
    expect(Event::hasListeners($event))->toBeTrue();
})->with($concreteEvents);

test('the abstract MoziaEvent has no listener (guards the PL-F2-1 regression)', function () {
    expect(Event::hasListeners(MoziaEvent::class))->toBeFalse();
});

test('dispatching a concrete MoziaEvent records a platform.* analytics event', function () {
    $app = App::factory()->create();

    AppCreated::dispatch($app);

    $analytic = Analytic::query()
        ->where('app_id', $app->id)
        ->where('event', 'platform.AppCreated')
        ->first();

    expect($analytic)->not->toBeNull()
        ->and($analytic->payload['event_class'])->toBe(AppCreated::class);
});
