<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Give the test deployment a realtime transport.
 *
 * `phpunit.xml` sets `BROADCAST_CONNECTION=null` so no test ever performs a real
 * broadcast, and PROD-01 made a null broadcaster mean "this deployment cannot serve
 * realtime" -- `/realtime/subscribe` answers 503 instead of handing out a channel that
 * can never carry an event. Suites that exercise subscription *authorization* have to
 * say they are a deployment where realtime exists; the connection below is configured
 * but never reached, because those tests assert on the subscription registry rather
 * than on delivery.
 */
function enableRealtimeTransport(): void
{
    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', 'testing-key');
    config()->set('broadcasting.connections.reverb.secret', 'testing-secret');
    config()->set('broadcasting.connections.reverb.app_id', 'testing-app-id');

    // RealtimeRecordEvent is a ShouldBroadcastNow sent from the realtime job, and
    // QUEUE_CONNECTION is `sync` in phpunit.xml, so with a real connection named here any
    // test that triggers the broadcast pipeline without faking would make an outbound HTTP
    // request from the suite. Every test that does so today fakes already; this stops the next one that
    // forgets from reaching the network.
    Illuminate\Support\Facades\Http::preventStrayRequests();
}
