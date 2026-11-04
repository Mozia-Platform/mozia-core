<?php

use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Services\RealtimeMetricsService;
use App\Support\PrincipalDTO;
use App\Support\Query\QueryDTO;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

test('getMetrics returns expected structure', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
    ]);

    $service = app(RealtimeMetricsService::class);
    $metrics = $service->getMetrics($app);

    expect($metrics)->toHaveKeys([
        'connections_count',
        'subscriptions_count',
        'subscriptions_by_collection',
        'events_per_second',
    ])
        ->and($metrics['connections_count'])->toBe(0)
        ->and($metrics['subscriptions_count'])->toBe(0)
        ->and($metrics['subscriptions_by_collection'])->toBeArray()
        ->and($metrics['events_per_second'])->toBeFloat();
});

test('getMetrics counts connections and subscriptions', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'messages',
    ]);

    $manager = app(RealtimeSubscriptionManager::class);
    $principal = new PrincipalDTO(type: 'dashboard_user', appId: $app->id, dashboardUserId: $user->id);

    $manager->subscribe(new RealtimeSubscription(
        id: 'sub_1',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_a',
        channelToken: 'metrics-channel-1-123456789012345678901234',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    ));
    $manager->subscribe(new RealtimeSubscription(
        id: 'sub_2',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_a',
        channelToken: 'metrics-channel-2-123456789012345678901234',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    ));
    $manager->subscribe(new RealtimeSubscription(
        id: 'sub_3',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'conn_b',
        channelToken: 'metrics-channel-3-123456789012345678901234',
        queryDto: new QueryDTO,
        credential: new RealtimeCredentialReference('dashboard_user', $user->id),
        createdAt: now()->toISOString(),
    ));

    $service = app(RealtimeMetricsService::class);
    $metrics = $service->getMetrics($app);

    expect($metrics['connections_count'])->toBe(2)
        ->and($metrics['subscriptions_count'])->toBe(3)
        ->and($metrics['subscriptions_by_collection'])->toHaveCount(1)
        ->and($metrics['subscriptions_by_collection'][0]['collection_name'])->toBe('messages')
        ->and($metrics['subscriptions_by_collection'][0]['count'])->toBe(3);
});

test('monitoring page loads with realtime metrics', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user)->get("/apps/{$app->id}/monitoring");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/monitoring/index')
            ->has('realtime')
            ->where('realtime.connections_count', 0)
            ->where('realtime.subscriptions_count', 0)
            ->where('realtime.events_per_second', 0)
        );
});
