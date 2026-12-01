<?php

use App\Events\AppCreated;
use App\Events\MoziaEvent;
use App\Listeners\TrackEventAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Modules\Analytics\app\Models\Analytic;
use Modules\Analytics\app\Services\AnalyticsService;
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

/*
 * PL-F2-1 follow-up: the listener now fires on every write, so it must respect the module
 * lifecycle and never let an analytics failure break the operation that dispatched it.
 * Coverage: installed+enabled, disabled, not installed, and a failing analytics backend.
 */

test('analytics is available when the module is installed and enabled', function () {
    // The default test environment has Analytics enabled; the happy-path record above proves
    // tracking then works end to end.
    expect(app(AnalyticsService::class)->isAvailable())->toBeTrue();
});

test('analytics is unavailable and tracking is skipped when the module is disabled', function () {
    $app = App::factory()->create();

    // A module registry reporting Analytics present but disabled, without mutating the shared
    // module status on disk (which would risk leaking into other tests).
    $module = Mockery::mock();
    $module->shouldReceive('isEnabled')->andReturnFalse();
    $registry = Mockery::mock();
    $registry->shouldReceive('find')->with('Analytics')->andReturn($module);
    app()->instance('modules', $registry);

    expect(app(AnalyticsService::class)->isAvailable())->toBeFalse();
    AppCreated::dispatch($app);
    expect(Analytic::query()->where('app_id', $app->id)->exists())->toBeFalse();
});

test('analytics is unavailable when the module is not installed', function () {
    // A registry that does not know Analytics stands in for an install without the module.
    $registry = Mockery::mock();
    $registry->shouldReceive('find')->with('Analytics')->andReturnNull();
    app()->instance('modules', $registry);

    expect(app(AnalyticsService::class)->isAvailable())->toBeFalse();
});

test('the listener records nothing when analytics is unavailable', function () {
    $app = App::factory()->create();
    // A real subclass (AnalyticsService is not final) reports itself unavailable — the state
    // for both a disabled and a not-installed module — so the listener must never call track().
    $service = new class extends AnalyticsService
    {
        public bool $tracked = false;

        public function isAvailable(): bool
        {
            return false;
        }

        public function track(App $app, array $data): Analytic
        {
            $this->tracked = true;

            return new Analytic;
        }
    };

    (new TrackEventAnalytics($service))->handle(new AppCreated($app));

    expect($service->tracked)->toBeFalse();
});

test('an analytics failure never breaks the write and is logged without record data', function () {
    $app = App::factory()->create();
    // Available, but its write fails as it would when the table is absent. The thrown message
    // carries a would-be record value to prove it is not leaked into the log.
    $service = new class extends AnalyticsService
    {
        public function isAvailable(): bool
        {
            return true;
        }

        public function track(App $app, array $data): Analytic
        {
            throw new RuntimeException('no such table: analytics; title=secret-value');
        }
    };
    Log::spy();

    // The failure is swallowed: the dispatch does not throw, so the triggering write is safe.
    $threw = false;
    try {
        (new TrackEventAnalytics($service))->handle(new AppCreated($app));
    } catch (Throwable) {
        $threw = true;
    }
    expect($threw)->toBeFalse();

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        $json = (string) json_encode($context);

        return ($context['event'] ?? null) === 'platform.AppCreated'
            && ! array_key_exists('payload', $context)
            && ! str_contains($json, 'secret-value')
            && ! str_contains($json, 'no such table');
    })->once();
});
