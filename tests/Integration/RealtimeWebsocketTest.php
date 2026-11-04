<?php

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Integration\IntegrationFixture;
use Tests\Integration\IntegrationTestCase;

/**
 * A real WebSocket connection to a real server.
 *
 * Reverb speaks the Pusher protocol, which is what the Mozia SDKs speak, so the probe
 * uses `pusher-js` -- the same client the dashboard ships. Events reach it the long way
 * round: an HTTP write produces a domain event, a queued job on real Redis decides per
 * subscription whether the record is visible, and only then does anything go onto the
 * socket. Nothing here is a fake broadcaster.
 */
uses(IntegrationTestCase::class);

beforeEach(function (): void {
    $this->fixture = IntegrationFixture::create('live-notes');
});

afterEach(function (): void {
    $this->fixture->destroy();
});

function integrationSubscribe(object $test, string $connectionId): array
{
    $response = IntegrationFixture::http()
        ->withHeaders($test->fixture->masterHeaders() + ['X-Connection-Id' => $connectionId])
        ->post($test->apiUrl("apps/{$test->fixture->app->id}/realtime/subscribe"), [
            'collection' => $test->fixture->collection->name,
        ]);

    expect($response->status())->toBe(201, 'subscribe failed: '.$response->body());

    return [$response->json('data.channel'), $response->json('data.subscription_id')];
}

function integrationWsProbe(object $test, array $options): array
{
    $args = [];
    foreach ($options as $key => $value) {
        $args[] = "--{$key}={$value}";
    }

    $process = new Process(
        ['node', base_path('tests/Integration/ws-probe.mjs'), ...$args],
        base_path(),
        null,
        null,
        // Hard ceiling above the probe's own timeout, so a wedged probe still ends.
        (int) ($options['timeout'] ?? 20000) / 1000 + 20,
    );
    $process->run();

    $out = trim($process->getOutput());

    if ($out === '') {
        throw new RuntimeException('ws-probe produced no output. stderr: '.$process->getErrorOutput());
    }

    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
}

function integrationProbeOptions(object $test, string $channel, string $connectionId, string $appKey): array
{
    return [
        'key' => config('broadcasting.connections.reverb.key'),
        'host' => config('broadcasting.connections.reverb.options.host'),
        'port' => config('broadcasting.connections.reverb.options.port'),
        'channel' => $channel,
        'authEndpoint' => $test->apiUrl("apps/{$test->fixture->app->id}/broadcasting/auth"),
        'appKey' => $appKey,
        'connectionId' => $connectionId,
    ];
}

it('connects, authenticates a private subscription and receives an authorized event', function (): void {
    $connectionId = (string) Str::uuid();
    [$channel] = integrationSubscribe($this, $connectionId);

    // Start the probe first: the event must be delivered to a live socket, not replayed.
    $options = integrationProbeOptions($this, $channel, $connectionId, $this->fixture->masterKey) + ['timeout' => 20000];

    $args = [];
    foreach ($options as $key => $value) {
        $args[] = "--{$key}={$value}";
    }

    $process = new Process(['node', base_path('tests/Integration/ws-probe.mjs'), ...$args], base_path(), null, null, 60);
    $process->start();

    // Give the socket time to connect and authorize before writing.
    usleep(4_000_000);

    $created = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())
        ->post(
            $this->apiUrl("apps/{$this->fixture->app->id}/collections/{$this->fixture->collection->id}/records"),
            ['data' => ['title' => 'live-event', 'body' => 'delivered over a websocket']],
        );
    expect($created->status())->toBe(201);

    $process->wait();
    $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);

    expect($result['connected'])->toBeTrue()
        ->and($result['subscriptionError'])->toBeNull()
        ->and($result['subscribed'])->toBeTrue();

    expect($result['events'])->not->toBeEmpty();

    $payload = collect($result['events'])->firstWhere('event', 'record.created');
    expect($payload)->not->toBeNull()
        ->and($payload['data']['record']['data']['title'] ?? $payload['data']['data']['title'] ?? null)
        ->toBe('live-event');
});

it('refuses a private subscription presented by the wrong connection', function (): void {
    $owningConnection = (string) Str::uuid();
    [$channel] = integrationSubscribe($this, $owningConnection);

    // Same credential, different connection id: the channel is not this connection's.
    $options = integrationProbeOptions($this, $channel, (string) Str::uuid(), $this->fixture->masterKey)
        + ['timeout' => 8000];

    $result = integrationWsProbe($this, $options);

    expect($result['connected'])->toBeTrue()
        ->and($result['subscribed'])->toBeFalse()
        ->and($result['subscriptionError'])->not->toBeNull()
        ->and($result['events'])->toBeEmpty();
});

it('delivers nothing to a channel another app issued', function (): void {
    $other = IntegrationFixture::create('live-notes');

    try {
        $connectionId = (string) Str::uuid();

        // A subscription that belongs to the OTHER app.
        $response = IntegrationFixture::http()
            ->withHeaders($other->masterHeaders() + ['X-Connection-Id' => $connectionId])
            ->post($this->apiUrl("apps/{$other->app->id}/realtime/subscribe"), [
                'collection' => $other->collection->name,
            ]);
        expect($response->status())->toBe(201, 'subscribe failed: '.$response->body());
        $foreignChannel = $response->json('data.channel');

        // Presented to THIS app's auth endpoint with this app's key.
        $options = integrationProbeOptions($this, $foreignChannel, $connectionId, $this->fixture->masterKey)
            + ['timeout' => 8000];

        $result = integrationWsProbe($this, $options);

        expect($result['subscribed'])->toBeFalse()
            ->and($result['events'])->toBeEmpty();
    } finally {
        $other->destroy();
    }
});
