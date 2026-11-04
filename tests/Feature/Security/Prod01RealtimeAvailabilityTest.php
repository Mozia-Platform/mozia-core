<?php

use App\Enums\AppKeyType;
use App\Models\User;
use App\Support\Realtime\RealtimeAvailability;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Collections\app\Models\Collection;

/**
 * PROD-01 — a deployment that cannot deliver realtime must say so at the door.
 *
 * QA-02 measured the old behaviour on a server with no broadcaster: `/realtime/subscribe`
 * answered 201 and handed out a channel name, and the failure only surfaced one call
 * later when `/broadcasting/auth` answered 503. The client sat on a healthy-looking
 * subscription receiving silence. Refusing a channel nobody can use is the whole point.
 */
function prod01App(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
        'app_user_permissions' => ['read' => true],
    ]);

    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    return [$app, $collection, $key];
}

function prod01ConfigureTransport(): void
{
    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', 'test-key');
    config()->set('broadcasting.connections.reverb.secret', 'test-secret');
    config()->set('broadcasting.connections.reverb.app_id', 'test-app-id');
}

it('refuses a subscription before issuing a channel when there is no transport', function (): void {
    [$app, $collection, $key] = prod01App();

    config()->set('broadcasting.default', 'null');

    $response = $this->withHeaders([
        'X-Mozia-App-Key' => $key->key_value,
        'X-Connection-Id' => 'conn-prod01',
    ])->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => $collection->name]);

    $response->assertStatus(503)->assertJson(['code' => 'REALTIME_UNAVAILABLE']);

    // No channel, and nothing to hold open. The client learns now, not on the socket.
    expect($response->json('data'))->toBeNull();
});

it('refuses a subscription when the transport has no credentials', function (): void {
    [$app, $collection, $key] = prod01App();

    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', null);
    config()->set('broadcasting.connections.reverb.secret', null);

    $this->withHeaders([
        'X-Mozia-App-Key' => $key->key_value,
        'X-Connection-Id' => 'conn-prod01b',
    ])->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => $collection->name])
        ->assertStatus(503)
        ->assertJson(['code' => 'REALTIME_UNAVAILABLE']);
});

it('issues a channel when a transport is configured', function (): void {
    [$app, $collection, $key] = prod01App();

    prod01ConfigureTransport();

    $response = $this->withHeaders([
        'X-Mozia-App-Key' => $key->key_value,
        'X-Connection-Id' => 'conn-prod01c',
    ])->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => $collection->name])
        ->assertStatus(201);

    expect($response->json('data.channel'))->toStartWith('private-realtime.');
});

it('refuses a subscription when the deployment explicitly disables realtime', function (): void {
    [$app, $collection, $key] = prod01App();

    prod01ConfigureTransport();
    // A transport exists; the operator has said this install does not do realtime.
    config()->set('mozia.realtime.enabled', false);

    $this->withHeaders([
        'X-Mozia-App-Key' => $key->key_value,
        'X-Connection-Id' => 'conn-prod01d',
    ])->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => $collection->name])
        ->assertStatus(503)
        ->assertJson(['code' => 'REALTIME_UNAVAILABLE']);
});

/*
|--------------------------------------------------------------------------
| The availability check itself
|--------------------------------------------------------------------------
*/

it('reports why realtime is unavailable rather than only that it is', function (): void {
    $availability = app(RealtimeAvailability::class);

    config()->set('broadcasting.default', 'null');
    expect($availability->unavailableReason())->toContain("'null' driver");

    config()->set('broadcasting.default', 'log');
    expect($availability->unavailableReason())->toContain("'log' driver");

    config()->set('broadcasting.default', 'reverb');
    config()->set('broadcasting.connections.reverb.key', 'k');
    config()->set('broadcasting.connections.reverb.secret', '');
    expect($availability->unavailableReason())->toContain('missing its secret');

    prod01ConfigureTransport();
    expect($availability->unavailableReason())->toBeNull()
        ->and($availability->isAvailable())->toBeTrue();
});

it('judges the driver, not the name of the connection', function (): void {
    $availability = app(RealtimeAvailability::class);

    // A connection called anything, whose driver delivers nowhere. Testing the name
    // would have called this available and handed out a channel again.
    config()->set('broadcasting.default', 'realtime');
    config()->set('broadcasting.connections.realtime', [
        'driver' => 'null', 'key' => 'k', 'secret' => 's',
    ]);

    expect($availability->isAvailable())->toBeFalse()
        ->and($availability->unavailableReason())->toContain("'null' driver");
});

it('does not demand a secret from a driver that has none', function (): void {
    $availability = app(RealtimeAvailability::class);

    // Ably ships with a key and no secret at all. Requiring both refused every
    // subscription on a working Ably deployment.
    config()->set('broadcasting.default', 'ably');
    config()->set('broadcasting.connections.ably', ['driver' => 'ably', 'key' => 'ably-key']);

    expect($availability->unavailableReason())->toBeNull()
        ->and($availability->isAvailable())->toBeTrue();
});

it('does not tell a client why realtime is unavailable', function (): void {
    [$app, $collection, $key] = prod01App();

    config()->set('broadcasting.default', 'null');

    $response = $this->withHeaders([
        'X-Mozia-App-Key' => $key->key_value,
        'X-Connection-Id' => 'conn-prod01e',
    ])->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => $collection->name])
        ->assertStatus(503);

    // A public app key is embedded in a web page, so this body is readable by anyone who
    // views source. The reason is operator configuration and belongs in the log.
    expect($response->json('message'))->toBe('Realtime is not available on this deployment.')
        ->and($response->json('message'))->not->toContain('BROADCAST_CONNECTION')
        ->and($response->json('message'))->not->toContain('driver');
});

it('treats a claimed but undeliverable realtime as an unmet claim', function (): void {
    $availability = app(RealtimeAvailability::class);

    // Nothing claimed: an unavailable transport is a supported deployment, not a fault.
    config()->set('mozia.realtime.enabled', null);
    config()->set('broadcasting.default', 'null');
    expect($availability->unmetClaims())->toBeEmpty();

    // Claimed and undeliverable: the operator believes it works and every client gets
    // silence. That is the one the deployment check must fail on.
    config()->set('mozia.realtime.enabled', true);
    expect($availability->unmetClaims())->toHaveCount(1);

    prod01ConfigureTransport();
    expect($availability->unmetClaims())->toBeEmpty();
});

/*
|--------------------------------------------------------------------------
| The deployment check
|--------------------------------------------------------------------------
*/

it('fails the deployment check when realtime is claimed but undeliverable', function (): void {
    config()->set('mozia.realtime.enabled', true);
    config()->set('broadcasting.default', 'null');

    $this->artisan('mozia:deployment-check')->assertExitCode(1);
});

it('passes the deployment check when realtime is simply not claimed', function (): void {
    config()->set('mozia.realtime.enabled', null);
    config()->set('broadcasting.default', 'null');

    $this->artisan('mozia:deployment-check')->assertExitCode(0);
});

it('passes the deployment check when the claim is honoured', function (): void {
    config()->set('mozia.realtime.enabled', true);
    prod01ConfigureTransport();

    $this->artisan('mozia:deployment-check')->assertExitCode(0);
});

it('refuses to create a bucket in production', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('mozia:ensure-bucket')->assertExitCode(1);
});

it('reports a reverb transport without an app_id as unavailable', function (): void {
    // PROD-02: key and secret alone used to read as OK, and the Pusher client's
    // constructor is typed `string` -- so the deployment check blessed a configuration
    // that throws from the container on the first broadcast.
    prod01ConfigureTransport();
    config()->set('broadcasting.connections.reverb.app_id', null);

    expect(app(\App\Support\Realtime\RealtimeAvailability::class)->isAvailable())->toBeFalse();
});

it('reports a pusher transport without an app_id as unavailable', function (): void {
    config()->set('broadcasting.default', 'pusher');
    config()->set('broadcasting.connections.pusher.key', 'test-key');
    config()->set('broadcasting.connections.pusher.secret', 'test-secret');
    config()->set('broadcasting.connections.pusher.app_id', null);

    expect(app(\App\Support\Realtime\RealtimeAvailability::class)->isAvailable())->toBeFalse();
});
