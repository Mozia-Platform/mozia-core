<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

test('required field is enforced on create', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => [
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'required' => true],
                ['name' => 'price', 'type' => 'number'],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['price' => 9.99],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['data.title']);
});

test('type mismatch is rejected on create', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => [
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'required' => true],
                ['name' => 'published', 'type' => 'boolean'],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Test', 'published' => 'not-a-boolean'],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['data.published']);
});

test('strict mode rejects unknown fields', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => [
            'strict' => true,
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'required' => true],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Test', 'unknown_field' => 'value'],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['data.unknown_field']);
});

test('collections without schema allow any data', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => null,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['anything' => 'goes', 'nested' => ['data' => true]],
        ]);

    $response->assertCreated();
});

test('type validation works on update', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => [
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'required' => true],
                ['name' => 'price', 'type' => 'number'],
            ],
        ],
    ]);

    $record = \Modules\Records\app\Models\Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Original', 'price' => 10],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['price' => 'not-a-number'],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['data.price']);
});

test('valid data passes schema validation', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => [
            'fields' => [
                ['name' => 'title', 'type' => 'string', 'required' => true],
                ['name' => 'price', 'type' => 'number'],
                ['name' => 'published', 'type' => 'boolean'],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'My Post', 'price' => 19.99, 'published' => true],
        ]);

    $response->assertCreated();
});

test('relation fields require referenced records to exist in the target collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'customers',
    ]);

    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => [
            'fields' => [
                [
                    'name' => 'customer',
                    'type' => 'relation',
                    'target_collection' => 'customers',
                    'mode' => 'one',
                    'required' => true,
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$orders->id}/records", [
            'data' => ['customer' => 999999],
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['data.customer']);
});

test('many relation fields accept arrays of referenced record ids from the target collection', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $products = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'products',
    ]);
    $productA = \Modules\Records\app\Models\Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $products->id,
    ]);
    $productB = \Modules\Records\app\Models\Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $products->id,
    ]);

    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => [
            'fields' => [
                [
                    'name' => 'products',
                    'type' => 'relation',
                    'target_collection' => 'products',
                    'mode' => 'many',
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$orders->id}/records", [
            'data' => ['products' => [$productA->id, $productB->id]],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.data.products.0', $productA->id)
        ->assertJsonPath('data.data.products.1', $productB->id);
});

test('relation fields can reference app users within the same app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => [
            'fields' => [
                [
                    'name' => 'assignee',
                    'type' => 'relation',
                    'target_collection' => 'app_users',
                    'mode' => 'one',
                    'required' => true,
                ],
            ],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$orders->id}/records", [
            'data' => ['assignee' => $appUser->id],
        ]);

    $response->assertCreated()
        ->assertJsonPath('data.data.assignee', $appUser->id);
});
