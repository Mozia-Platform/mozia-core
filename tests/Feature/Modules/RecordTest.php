<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

test('app owner can list records', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure(['success', 'data', 'meta' => ['total', 'limit', 'skip']]);
});

test('non-member cannot list records', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertForbidden()
        ->assertJsonPath('success', false);
});

test('app owner can create a record', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => [
                'title' => 'Hello World',
                'content' => 'This is a test record.',
            ],
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.data.title', 'Hello World');

    $this->assertDatabaseHas('records', [
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);
});

test('editor can create a record', function () {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($editor->id, ['role' => 'editor']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($editor, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Editor Post'],
        ]);

    $response->assertCreated();
});

test('viewer cannot create a record', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Viewer Post'],
        ]);

    $response->assertForbidden();
});

test('record creation requires data', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", []);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['data']);
});

test('app owner can view a record', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['success', 'data' => ['id', 'data', 'acl', 'created_at', 'updated_at']]);
});

test('app owner can update a record', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'Updated Title'],
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.data.title', 'Updated Title');
});

test('app owner can delete a record', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Record deleted successfully.');

    $this->assertSoftDeleted('records', ['id' => $record->id]);
});

test('record with ACL restricts read to allowed users', function () {
    $owner = User::factory()->create();
    $allowed = User::factory()->create();
    $denied = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($allowed->id, ['role' => 'viewer']);
    $app->users()->attach($denied->id, ['role' => 'viewer']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->withDashboardAcl(
        readUsers: [$allowed->id],
        writeUsers: [$allowed->id],
    )->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    // Allowed user can view
    $response = $this->actingAs($allowed, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");
    $response->assertOk();

    // Denied user cannot view
    $response = $this->actingAs($denied, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");
    $response->assertForbidden();
});

test('record with ACL restricts write to allowed users', function () {
    $owner = User::factory()->create();
    $allowed = User::factory()->create();
    $denied = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($allowed->id, ['role' => 'editor']);
    $app->users()->attach($denied->id, ['role' => 'editor']);

    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->withDashboardAcl(
        readUsers: [$allowed->id, $denied->id],
        writeUsers: [$allowed->id],
    )->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    // Allowed user can update
    $response = $this->actingAs($allowed, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'Updated'],
        ]);
    $response->assertOk();

    // Denied user cannot update
    $response = $this->actingAs($denied, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'Hacked'],
        ]);
    $response->assertForbidden();
});

test('app owner can always access ACL-restricted records', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->withDashboardAcl(
        readUsers: [],
        writeUsers: [],
    )->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($owner, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");
    $response->assertOk();

    $response = $this->actingAs($owner, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'Owner Updated'],
        ]);
    $response->assertOk();
});

test('record list supports pagination with limit and offset', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    Record::factory()->count(5)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=2&skip=0");

    // meta.total is the number of matching records the caller may read (contract C8.1),
    // not the size of the page. This asserted 2 -- the page size -- until REL-03 moved the
    // record ACL into the query; the owner reads all five.
    $response->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 5)
        ->assertJsonPath('meta.limit', 2)
        ->assertJsonPath('meta.skip', 0);
});

test('record list supports sorting', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $older = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_at' => now()->subDay(),
    ]);
    $newer = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_at' => now(),
    ]);

    // Sort by created_at ascending
    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?sort=created_at:asc");

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['id'])->toBe($older->id);
    expect($data[1]['id'])->toBe($newer->id);
});

test('record list can include related records for relation fields', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $customers = Collection::factory()->create([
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

    $customer = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $customers->id,
        'data' => ['name' => 'Acme Inc'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $orders->id,
        'data' => ['customer' => $customer->id],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$orders->id}/records?include=customer");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.0.included.customer.id', $customer->id)
        ->assertJsonPath('data.0.included.customer.data.name', 'Acme Inc');
});

test('record list can include related app users for relation fields', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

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

    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'name' => 'Customer Success',
        'email' => 'success@example.com',
    ]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $orders->id,
        'data' => ['assignee' => $appUser->id],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$orders->id}/records?include=assignee");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.0.included.assignee.id', $appUser->id)
        ->assertJsonPath('data.0.included.assignee.data.name', 'Customer Success')
        ->assertJsonPath('data.0.included.assignee.data.email', 'success@example.com');
});

test('record page includes relation field options for schema-driven create modal', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $customers = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'customers',
    ]);
    $orderCollection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => [
            'fields' => [
                [
                    'name' => 'customer',
                    'type' => 'relation',
                    'target_collection' => 'customers',
                    'mode' => 'one',
                ],
                [
                    'name' => 'assignee',
                    'type' => 'relation',
                    'target_collection' => 'app_users',
                    'mode' => 'one',
                ],
            ],
        ],
    ]);

    $customer = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $customers->id,
        'data' => ['name' => 'Acme Inc'],
    ]);
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'name' => 'Customer Success',
        'email' => 'success@example.com',
    ]);

    $response = $this->actingAs($user)
        ->get("/apps/{$app->id}/collections/{$orderCollection->id}/records");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/collections/records/index')
            ->where('relationFieldOptions.customer.target_collection', 'customers')
            ->where('relationFieldOptions.customer.options.0.id', $customer->id)
            ->where('relationFieldOptions.assignee.target_collection', 'app_users')
            ->where('relationFieldOptions.assignee.options.0.id', $appUser->id)
        );
});
