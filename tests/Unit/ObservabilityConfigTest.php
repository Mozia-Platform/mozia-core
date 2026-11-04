<?php

use Tests\TestCase;

uses(TestCase::class);

test('baseline observability config stays opt-in and queue aware', function () {
    expect(config('services.sentry.dsn'))->toBeNull()
        ->and(config('services.sentry.environment'))->toBe(config('app.env'))
        ->and(config('services.sentry.traces_sample_rate'))->toBeFloat()
        ->and(config('services.sentry.traces_sample_rate'))->toBe(0.0)
        ->and(config('horizon.use'))->toBe('redis')
        ->and(config('horizon.defaults.supervisor-1.queue'))->toBe(['default', 'realtime'])
        ->and(config('horizon.environments.production.supervisor-1.maxProcesses'))->toBe(10);
});
