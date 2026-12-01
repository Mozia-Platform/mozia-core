<?php

use App\Exceptions\Push\PushUnavailableException;
use App\Jobs\SendPushNotificationJob;
use App\Models\User;
use App\Services\Push\ApnsProvider;
use App\Services\Push\FcmProvider;
use App\Services\Push\PushPayload;
use App\Services\Push\PushService;
use Illuminate\Support\Facades\Queue;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;

function pushContext(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    return [$user, $app];
}

// --- Push API ---
//
// REL-06: push delivery is not part of Core 1.0. These used to assert 200 "N queued" for
// jobs no provider could deliver; they now assert the refusal, and that nothing was queued
// for the same requests.

function assertPushRefused(Illuminate\Testing\TestResponse $response): void
{
    $response->assertStatus(501)->assertExactJson([
        'success' => false,
        'message' => 'Push delivery is not available in Mozia Core 1.0. No notification was queued.',
        'code' => 'PUSH_UNAVAILABLE',
    ]);
}

test('push send for user_ids is refused and queues nothing', function () {
    Queue::fake();

    [$user, $app] = pushContext();

    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'token_abc',
        'device_type' => 'android',
        'push_type' => 'fcm',
    ]);

    assertPushRefused($this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Test Push',
            'body' => 'Hello World',
            'user_ids' => [$appUser->id],
        ]));

    Queue::assertNothingPushed();
});

test('push send to all installations is refused and queues nothing', function () {
    Queue::fake();

    [$user, $app] = pushContext();

    Installation::factory()->count(3)->create([
        'app_id' => $app->id,
        'device_token' => fn () => 'token_'.fake()->unique()->uuid(),
        'push_type' => 'fcm',
    ]);

    assertPushRefused($this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Broadcast',
            'body' => 'To everyone',
            'broadcast' => true, // B2.1: a broadcast is now explicit, never implied by a missing target
        ]));

    Queue::assertNothingPushed();
});

test('a send with no explicit target is rejected (B2.1), never an implicit broadcast', function () {
    [$user, $app] = pushContext();

    // Missing title/body and missing target both fail validation now; the point is it is NOT
    // accepted as "send to everyone".
    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'x', 'body' => 'y'])
        ->assertStatus(422);
});

test('push send with channels and custom data is refused and queues nothing', function () {
    Queue::fake();

    [$user, $app] = pushContext();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'ios_token',
        'device_type' => 'ios',
        'push_type' => 'apns',
    ]);

    assertPushRefused($this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'iOS only',
            'body' => 'Test',
            'data' => ['action' => 'open_chat', 'chat_id' => 42],
            'user_ids' => [$appUser->id],
            'channels' => ['ios'],
        ]));

    Queue::assertNothingPushed();
});

// --- Push Job ---

test('push job calls deliver on PushService', function () {
    [$user, $app] = pushContext();

    $installation = Installation::factory()->create([
        'app_id' => $app->id,
        'device_token' => 'token_job',
        'push_type' => 'fcm',
    ]);

    $pushService = Mockery::mock(PushService::class);
    $pushService->shouldReceive('deliver')
        ->once()
        ->andReturn(true);

    $job = new SendPushNotificationJob($installation->id, [
        'title' => 'Job Test',
        'body' => 'From job',
        'data' => [],
    ]);

    $job->handle($pushService);
});

test('push job handles missing installation gracefully', function () {
    $pushService = Mockery::mock(PushService::class);
    $pushService->shouldNotReceive('deliver');

    $job = new SendPushNotificationJob(99999, [
        'title' => 'Missing',
        'body' => 'Installation',
    ]);

    $job->handle($pushService);
});

// --- PushService Unit Tests ---

test('push service routes to correct provider', function () {
    $pushService = app(PushService::class);

    expect($pushService->getProvider('fcm'))->toBeInstanceOf(FcmProvider::class);
    expect($pushService->getProvider('apns'))->toBeInstanceOf(ApnsProvider::class);
    expect($pushService->getProvider('unknown'))->toBeNull();
});

test('push payload serializes correctly', function () {
    $payload = new PushPayload(
        title: 'Hello',
        body: 'World',
        data: ['key' => 'value'],
    );

    $arr = $payload->toArray();
    expect($arr['title'])->toBe('Hello');
    expect($arr['body'])->toBe('World');
    expect($arr['data']['key'])->toBe('value');
});

test('push service refuses to queue for users or for all installations', function () {
    Queue::fake();

    [$user, $app] = pushContext();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'multi_1',
        'push_type' => 'fcm',
    ]);

    $payload = new PushPayload(title: 'Multi', body: 'Test');
    $service = app(PushService::class);

    expect(fn () => $service->sendToUsers($app, $payload, [$appUser->id]))
        ->toThrow(PushUnavailableException::class)
        ->and(fn () => $service->sendToAll($app, $payload))
        ->toThrow(PushUnavailableException::class);

    Queue::assertNothingPushed();
});
