<?php

use App\Models\User;
use App\Support\Plugins\PluginManager;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

test('plugin manager discovers enabled plugins', function () {
    $manager = app(PluginManager::class);

    expect($manager->isLoaded('search'))->toBeTrue();
    expect($manager->get('search')->name())->toBe('Full-Text Search');
    expect($manager->get('search')->version())->toBe('1.0.0');
});

test('plugin manager lists all loaded plugins', function () {
    $manager = app(PluginManager::class);
    $plugins = $manager->all();

    expect($plugins)->toHaveKey('search');
    expect($plugins)->toHaveKey('rate-limit');
    expect($plugins)->toHaveKey('analytics');
    // REL-06: Payments is opt-in (MOZIA_PAYMENTS_ENABLED) and not loaded by default.
    expect($plugins)->not->toHaveKey('payments');
});

test('search plugin endpoint returns results', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Laravel Tutorial', 'body' => 'Learn Laravel today'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Vue.js Guide', 'body' => 'Frontend framework'],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/search?q=Laravel");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
});

test('search plugin requires q parameter', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $rawKey = 'mz_test_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $app->id,
        'key_value' => $rawKey,
        'key_hash' => AppKey::hashKeyValue($rawKey),
        'key_type' => \App\Enums\AppKeyType::MasterKey,
        'is_revoked' => false,
    ]);

    $response = $this->withHeaders([
        'X-Mozia-App-Key' => $rawKey,
        'Accept' => 'application/json',
    ])->getJson("/api/apps/{$app->id}/search");

    $response->assertUnprocessable();
});

test('search plugin can filter by collection_id', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $col1 = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);
    $col2 = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $col1->id,
        'data' => ['title' => 'Searchable item'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $col2->id,
        'data' => ['title' => 'Searchable other item'],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/search?q=Searchable&collection_id={$col1->id}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
});

test('non-existent plugin is not loaded', function () {
    $manager = app(PluginManager::class);

    expect($manager->isLoaded('non-existent-plugin'))->toBeFalse();
    expect($manager->get('non-existent-plugin'))->toBeNull();
});
