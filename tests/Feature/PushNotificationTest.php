<?php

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

test('push send endpoint queues notifications for user_ids', function () {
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

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Test Push',
            'body' => 'Hello World',
            'user_ids' => [$appUser->id],
        ]);

    $response->assertOk();
    expect($response->json('data.queued'))->toBe(1);

    Queue::assertPushed(SendPushNotificationJob::class);
});

test('push send endpoint queues to all installations when no user_ids', function () {
    Queue::fake();

    [$user, $app] = pushContext();

    Installation::factory()->count(3)->create([
        'app_id' => $app->id,
        'device_token' => fn () => 'token_'.fake()->unique()->uuid(),
        'push_type' => 'fcm',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Broadcast',
            'body' => 'To everyone',
        ]);

    $response->assertOk();
    expect($response->json('data.queued'))->toBe(3);

    Queue::assertPushed(SendPushNotificationJob::class, 3);
});

test('push send requires title and body', function () {
    [$user, $app] = pushContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", []);

    $response->assertUnprocessable();
});

test('push send with channels filters by device_type', function () {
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
    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'android_token',
        'device_type' => 'android',
        'push_type' => 'fcm',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'iOS only',
            'body' => 'Test',
            'user_ids' => [$appUser->id],
            'channels' => ['ios'],
        ]);

    $response->assertOk();
    expect($response->json('data.queued'))->toBe(1);
});

test('push send with custom data', function () {
    Queue::fake();

    [$user, $app] = pushContext();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'token_data',
        'push_type' => 'fcm',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Data Push',
            'body' => 'With payload',
            'data' => ['action' => 'open_chat', 'chat_id' => 42],
            'user_ids' => [$appUser->id],
        ]);

    $response->assertOk();

    Queue::assertPushed(SendPushNotificationJob::class, function ($job) {
        return $job->payloadData['data']['action'] === 'open_chat';
    });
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

test('push service queues jobs for multiple installations', function () {
    Queue::fake();

    [$user, $app] = pushContext();

    $appUser1 = AppUser::factory()->create(['app_id' => $app->id]);
    $appUser2 = AppUser::factory()->create(['app_id' => $app->id]);

    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser1->id,
        'device_token' => 'multi_1',
        'push_type' => 'fcm',
    ]);
    Installation::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser2->id,
        'device_token' => 'multi_2',
        'push_type' => 'apns',
    ]);

    $payload = new PushPayload(title: 'Multi', body: 'Test');

    $count = $pushService = app(PushService::class)->sendToUsers(
        $app, $payload, [$appUser1->id, $appUser2->id]
    );

    expect($count)->toBe(2);
    Queue::assertPushed(SendPushNotificationJob::class, 2);
});

test('push send to all only targets app installations', function () {
    Queue::fake();

    [$user, $app] = pushContext();
    [, $otherApp] = pushContext();

    Installation::factory()->create([
        'app_id' => $app->id,
        'device_token' => 'my_app_token',
        'push_type' => 'fcm',
    ]);
    Installation::factory()->create([
        'app_id' => $otherApp->id,
        'device_token' => 'other_app_token',
        'push_type' => 'fcm',
    ]);

    $payload = new PushPayload(title: 'App Only', body: 'Test');
    $count = app(PushService::class)->sendToAll($app, $payload);

    expect($count)->toBe(1);
    Queue::assertPushed(SendPushNotificationJob::class, 1);
});
