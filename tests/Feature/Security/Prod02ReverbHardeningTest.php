<?php

use Laravel\Reverb\Contracts\ApplicationProvider;

/**
 * PROD-02: the Reverb defaults Mozia ships, asserted through Reverb's own resolution.
 *
 * Asserting on `config('reverb...')` would not catch the defect these tests exist for:
 * `accept_client_events_from` read back as the null we set, while Reverb's
 * ConfigApplicationProvider coalesces null to 'all' and switches client events fully on.
 * The only honest assertion is the one made against the Application object the server
 * actually runs with.
 */
function prod02ReverbApp(): \Laravel\Reverb\Application
{
    config()->set('reverb.apps.apps.0.key', 'prod02-key');
    config()->set('reverb.apps.apps.0.secret', 'prod02-secret');
    config()->set('reverb.apps.apps.0.app_id', 'prod02-app-id');

    return app(ApplicationProvider::class)->findByKey('prod02-key');
}

it('refuses client events', function (): void {
    // Any value outside ['all', 'members'] disables them. 'all' would let any socket
    // holding the public app key whisper a forged event onto a channel it never joined,
    // and Reverb would fan it out to the real subscribers -- past the record and field
    // ACL that invariant 4 says every realtime payload passes through.
    expect(prod02ReverbApp()->acceptClientEventsFrom())->not->toBeIn(['all', 'members']);
});

it('bounds concurrent connections', function (): void {
    expect(prod02ReverbApp()->maxConnections())->toBeInt()->toBeGreaterThan(0);
});

it('rate limits with room for the subscriptions it grants', function (): void {
    $app = prod02ReverbApp();

    expect($app->usesRateLimiting())->toBeTrue();

    // The limiter counts every inbound frame and terminates the socket. A client that
    // opens the subscriptions Mozia permits sends that many pusher:subscribe frames, so
    // a ceiling merely *above* the subscription budget is not enough: the package's own
    // 60 against a budget of 50 leaves ten frames for pings, re-subscribes after a
    // reconnect and everything else in the same 60-second window. Two frames per
    // permitted subscription is the floor asserted here; the shipped default is four.
    expect((int) config('reverb.apps.apps.0.rate_limiting.max_attempts'))
        ->toBeGreaterThanOrEqual(2 * (int) config('mozia.realtime.max_subscriptions_per_connection', 50));
});

it('binds the websocket server to loopback by default', function (): void {
    // Reverb terminates no TLS and authenticates no connection of its own; it belongs
    // behind a reverse proxy. 0.0.0.0 publishes the raw port on every interface.
    expect(config('reverb.servers.reverb.host'))->toBe('127.0.0.1');
});

it('does not narrow allowed origins by default', function (): void {
    // Deliberate, and asserted so it is not "hardened" by someone who has not read why:
    // verifyOrigin parses the Origin header, a native SDK sends none, and null matches
    // no pattern -- so narrowing this refuses every mozia-ios, mozia-android and
    // mozia_flutter client. It is env-driven for browser-only deployments.
    expect(prod02ReverbApp()->allowedOrigins())->toContain('*');
});

it('keeps --json parseable when a capability is not available', function (): void {
    // The human-facing summary used to be written to standard output after the
    // document, so every consumer's json_decode() returned null -- including the CI
    // step written to assert on it, which failed for a reason that had nothing to do
    // with the deployment. The prose now goes to standard error.
    config()->set('broadcasting.default', 'null');

    $stdout = fopen('php://memory', 'w+');
    $stderr = fopen('php://memory', 'w+');

    $output = new class($stdout, $stderr) extends Symfony\Component\Console\Output\StreamOutput implements Symfony\Component\Console\Output\ConsoleOutputInterface
    {
        private Symfony\Component\Console\Output\OutputInterface $errorOutput;

        public function __construct($out, $err)
        {
            parent::__construct($out);
            $this->errorOutput = new Symfony\Component\Console\Output\StreamOutput($err);
        }

        public function getErrorOutput(): Symfony\Component\Console\Output\OutputInterface
        {
            return $this->errorOutput;
        }

        public function setErrorOutput(Symfony\Component\Console\Output\OutputInterface $error): void
        {
            $this->errorOutput = $error;
        }

        public function section(): Symfony\Component\Console\Output\ConsoleSectionOutput
        {
            throw new RuntimeException('Not used by this command.');
        }
    };

    app(Illuminate\Contracts\Console\Kernel::class)->handle(
        new Symfony\Component\Console\Input\ArrayInput(['command' => 'mozia:deployment-check', '--json' => true]),
        $output,
    );

    rewind($stdout);
    rewind($stderr);
    $out = stream_get_contents($stdout);
    $err = stream_get_contents($stderr);

    expect(json_decode($out, true))->toBeArray()
        ->and($err)->toContain('unavailable');
});
