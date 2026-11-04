<?php

use App\Models\User;
use Modules\Analytics\app\Models\Analytic;
use Modules\Apps\app\Models\App;

test('app owner can log an analytics event', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/analytics", [
            'event' => 'page_view',
            'payload' => ['page' => '/home', 'referrer' => 'google.com'],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.event', 'page_view');

    $this->assertDatabaseHas('analytics', [
        'app_id' => $app->id,
        'event' => 'page_view',
    ]);
});

test('app owner can list analytics events', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    Analytic::factory()->count(5)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/analytics");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(5, 'data')
        ->assertJsonStructure(['success', 'data', 'meta' => ['total', 'limit', 'skip']]);
});

test('non-member cannot access analytics', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/analytics");

    $response->assertForbidden()
        ->assertJsonPath('success', false);
});

test('analytics event requires an event name', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/analytics", []);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['event']);
});

test('analytics list supports event filtering', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    Analytic::factory()->count(3)->create(['app_id' => $app->id, 'event' => 'page_view']);
    Analytic::factory()->count(2)->create(['app_id' => $app->id, 'event' => 'click']);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/analytics?event=page_view");

    $response->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.total', 3);
});

test('analytics page includes events over time chart data', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    Analytic::factory()->count(3)->create([
        'app_id' => $app->id,
        'event' => 'page_view',
        'created_at' => now(),
    ]);

    $response = $this->actingAs($user)->get("/apps/{$app->id}/analytics");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/analytics/index')
            ->has('eventsOverTime')
        );
});

test('analytics list supports pagination', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    Analytic::factory()->count(5)->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/analytics?limit=2&skip=0");

    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 5)
        ->assertJsonPath('meta.limit', 2)
        ->assertJsonPath('meta.skip', 0);
});
