<?php

use App\Models\User;
use Modules\Apps\app\Models\App;

test('plugin marketplace lists available plugins', function () {
    $response = $this->getJson('/api/plugins');
    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->toArray();
    expect($ids)->toContain('search', 'rate-limit', 'analytics')
        // REL-06: Payments is opt-in and not offered unless a deployment enables it.
        ->not->toContain('payments');
});

test('app owner can enable plugin for app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    // The per-app limit can only lower the server's (120 by default); see PluginRoutesSecurityTest.
    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/plugins", ['plugin_id' => 'rate-limit', 'config' => ['requests_per_minute' => 60]]);
    $response->assertCreated();
    $this->assertDatabaseHas('app_plugins', ['app_id' => $app->id, 'plugin_id' => 'rate-limit']);
});
