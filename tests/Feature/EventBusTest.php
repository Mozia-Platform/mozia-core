<?php

use App\Events\AppCreated;
use App\Events\AppUserLoggedIn;
use App\Events\AppUserRegistered;
use App\Events\CollectionCreated;
use App\Events\CollectionDeleted;
use App\Events\FileUploaded;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

test('RecordCreated event is dispatched on record creation', function () {
    Event::fake([RecordCreated::class]);

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'Test'],
        ]);

    Event::assertDispatched(RecordCreated::class, function (RecordCreated $event) use ($app) {
        return $event->app->id === $app->id && $event->record->data['title'] === 'Test';
    });
});

test('RecordUpdated event is dispatched on record update', function () {
    Event::fake([RecordUpdated::class]);

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'Updated'],
        ]);

    Event::assertDispatched(RecordUpdated::class);
});

test('RecordDeleted event is dispatched on record deletion', function () {
    Event::fake([RecordDeleted::class]);

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}");

    Event::assertDispatched(RecordDeleted::class);
});

test('CollectionCreated event is dispatched', function () {
    Event::fake([CollectionCreated::class]);

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", [
            'name' => 'test_collection',
        ]);

    Event::assertDispatched(CollectionCreated::class);
});

test('CollectionDeleted event is dispatched', function () {
    Event::fake([CollectionDeleted::class]);

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}");

    Event::assertDispatched(CollectionDeleted::class);
});

test('FileUploaded event is dispatched', function () {
    Event::fake([FileUploaded::class]);

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $file = \Illuminate\Http\UploadedFile::fake()->create('test.pdf', 100);

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", [
            'file' => $file,
        ]);

    Event::assertDispatched(FileUploaded::class);
});

test('AppCreated event is dispatched', function () {
    Event::fake([AppCreated::class]);

    $user = User::factory()->create();

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/apps', [
            'name' => 'New App',
        ]);

    Event::assertDispatched(AppCreated::class);
});

test('AppUserRegistered event is dispatched on signup', function () {
    Event::fake([AppUserRegistered::class]);

    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Test User',
        'email' => 'eventsignup@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertCreated();

    Event::assertDispatched(AppUserRegistered::class);
});

test('AppUserLoggedIn event is dispatched on login', function () {
    Event::fake([AppUserLoggedIn::class]);

    $app = App::factory()->create();

    \Modules\Apps\app\Models\AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'login@example.com',
        'password' => bcrypt('password123'),
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'login@example.com',
        'password' => 'password123',
    ]);

    $response->assertOk();

    Event::assertDispatched(AppUserLoggedIn::class);
});

test('MoziaEvent base class carries app reference', function () {
    $app = App::factory()->create();
    $event = new AppCreated($app);

    expect($event->app->id)->toBe($app->id);
});
