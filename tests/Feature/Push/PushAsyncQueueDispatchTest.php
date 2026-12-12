<?php

/*
 * Regression for the reserved-method collision in the push delivery job: a job method named
 * `backoff` shadows Illuminate\Queue\Queue::getJobBackoffs(), which calls `$job->backoff()` (no
 * args, from the queue's own scope) on EVERY dispatch to a non-sync queue. A private `backoff(int)`
 * made push dispatch + manual retry fatal on the database/redis queues used in production. The push
 * suite missed it because it runs QUEUE_CONNECTION=sync, which never calls getJobBackoffs(). These
 * tests exercise the async (database) dispatch path and guard the method name directly.
 */

use App\Jobs\SendPushNotificationJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('enqueues the push delivery job on an async (database) queue without the reserved backoff() fatal', function () {
    config()->set('queue.default', 'database');

    // On the buggy code this throws during createPayload -> getJobBackoffs -> $job->backoff().
    SendPushNotificationJob::dispatch(123);

    expect(DB::table('jobs')->count())->toBe(1);
});

it('does not expose a reserved backoff() method the queue would mis-call', function () {
    // `backoff` is reserved by Illuminate\Queue\Queue. The job schedules its own retries on the
    // delivery row (next_attempt_at) and must not define this name (it uses backoffSeconds()).
    expect(method_exists(SendPushNotificationJob::class, 'backoff'))->toBeFalse()
        ->and(method_exists(SendPushNotificationJob::class, 'backoffSeconds'))->toBeTrue();
});
