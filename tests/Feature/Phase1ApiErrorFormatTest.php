<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/*
|--------------------------------------------------------------------------
| Phase 1.4 — API Error Format Standardization
|--------------------------------------------------------------------------
|
| All API error responses use format: { success, message, code, errors? }
|
*/

test('401 unauthenticated response includes code', function () {
    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertStatus(401)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Unauthenticated.')
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

test('403 forbidden response includes code', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(); // app owned by another user, $user is not a member
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'FORBIDDEN');
});

test('404 not found response includes code', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $this->actingAs($user);

    $response = $this->getJson("/api/apps/{$app->id}/collections/99999/records");

    $response->assertStatus(404)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'NOT_FOUND');
});

test('422 validation response includes code and errors', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $this->actingAs($user);

    $response = $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", []);

    $response->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['errors']);
});
