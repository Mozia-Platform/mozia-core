<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Services\AppService;

/*
|--------------------------------------------------------------------------
| App slug allocation
|--------------------------------------------------------------------------
|
| `apps.slug` is unique across every app, soft-deleted ones included. A name whose
| slug a deleted app still holds used to reach the insert and answer 500 (23505).
|
*/

function slugAllocCreate(User $user, string $name): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($user, 'sanctum')->postJson('/api/apps', ['name' => $name]);
}

test('an app can reuse the name of a soft-deleted app', function () {
    $user = User::factory()->create();

    $first = slugAllocCreate($user, 'Slug Probe')->assertCreated()->assertJsonPath('data.slug', 'slug-probe');
    $firstId = $first->json('data.id');

    $this->actingAs($user, 'sanctum')->deleteJson("/api/apps/{$firstId}")->assertOk();

    $second = slugAllocCreate($user, 'Slug Probe')
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Slug Probe');

    expect($second->json('data.slug'))->toMatch('/^slug-probe-[a-z0-9]{6}$/')
        ->and($second->json('data.id'))->not->toBe($firstId);

    // The deleted app stays deleted and keeps its slug.
    $deleted = App::withTrashed()->find($firstId);
    expect($deleted->trashed())->toBeTrue()
        ->and($deleted->slug)->toBe('slug-probe');

    // A third app with the name now collides with the active one, as before.
    slugAllocCreate($user, 'Slug Probe')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('the name of an active app is still rejected with 422, not 500', function () {
    $user = User::factory()->create();

    slugAllocCreate($user, 'Twin App')->assertCreated();

    slugAllocCreate($user, 'twin-app')
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['name']);

    expect(App::query()->where('name', 'like', '%win%')->count())->toBe(1);
});

test('another user\'s app name is rejected without revealing that app', function () {
    $other = User::factory()->create();
    $otherApp = App::factory()->create([
        'owner_id' => $other->id,
        'name' => 'Shared Name',
        'slug' => 'shared-name',
        'description' => 'private-description-marker',
    ]);

    $response = slugAllocCreate(User::factory()->create(), 'Shared Name')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'An app with this name already exists.']);

    $body = $response->getContent();
    expect($body)->not->toContain('private-description-marker')
        ->and($body)->not->toContain((string) $other->email)
        ->and($body)->not->toContain('"id":'.$otherApp->id);
});

test('another user\'s deleted app name is free and its record is not touched', function () {
    $other = User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $other->id, 'name' => 'Old Name', 'slug' => 'old-name']);
    $otherApp->delete();

    $response = slugAllocCreate(User::factory()->create(), 'Old Name')->assertCreated();

    expect($response->json('data.slug'))->toMatch('/^old-name-[a-z0-9]{6}$/')
        ->and($response->getContent())->not->toContain('"id":'.$otherApp->id);

    $otherApp->refresh();
    expect($otherApp->trashed())->toBeTrue()
        ->and($otherApp->slug)->toBe('old-name')
        ->and($otherApp->owner_id)->toBe($other->id);
});

test('a legacy app holding the slug explicitly blocks the name as before', function () {
    App::factory()->create(['name' => 'Something Else', 'slug' => 'explicit-slug']);

    slugAllocCreate(User::factory()->create(), 'Explicit Slug')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

test('the service gives a fresh slug when an active app holds the base slug', function () {
    $user = User::factory()->create();
    App::factory()->create(['name' => 'Direct', 'slug' => 'direct']);

    $app = app(AppService::class)->create($user, ['name' => 'Direct']);

    expect($app->slug)->toMatch('/^direct-[a-z0-9]{6}$/');
});

test('a unique violation from a concurrent insert is retried with a new slug', function () {
    $user = User::factory()->create();
    // A slug some other request took between the free-slug check and the insert.
    App::factory()->create(['name' => 'Raced', 'slug' => 'raced-elsewhere'])->delete();

    $attempts = 0;
    App::creating(function (App $app) use (&$attempts): void {
        if ($app->name === 'Raced' && ++$attempts === 1) {
            $app->slug = 'raced-elsewhere';
        }
    });

    $response = slugAllocCreate($user, 'Raced')->assertCreated();

    // In a real race another request took the base slug, so the retry uses a suffixed one.
    expect($attempts)->toBe(2)
        ->and($response->json('data.slug'))->toMatch('/^raced-[a-z0-9]{6}$/')
        ->and($response->json('data.initial_keys'))->toHaveCount(1)
        ->and(App::query()->where('name', 'Raced')->count())->toBe(1);
});

test('exhausted slug retries answer 422 and leave nothing behind', function () {
    $user = User::factory()->create();
    App::factory()->create(['name' => 'Taken', 'slug' => 'always-taken'])->delete();

    App::creating(function (App $app): void {
        if ($app->name === 'Doomed') {
            $app->slug = 'always-taken';
        }
    });

    slugAllocCreate($user, 'Doomed')
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['name']);

    expect(App::withTrashed()->where('name', 'Doomed')->exists())->toBeFalse()
        ->and(AppKey::query()->count())->toBe(0);
});

test('renaming onto a deleted app\'s name gets a free slug', function () {
    $user = User::factory()->create();
    App::factory()->create(['name' => 'Target', 'slug' => 'target'])->delete();
    $app = App::factory()->create(['owner_id' => $user->id, 'name' => 'Source', 'slug' => 'source']);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}", ['name' => 'Target'])
        ->assertOk()
        ->assertJsonPath('data.id', $app->id)
        ->assertJsonPath('data.name', 'Target');

    expect($app->fresh()->slug)->toMatch('/^target-[a-z0-9]{6}$/')
        ->and(App::withTrashed()->where('slug', 'target')->first()->trashed())->toBeTrue();
});

test('renaming onto an active app\'s name answers 422, not 500', function () {
    $user = User::factory()->create();
    App::factory()->create(['name' => 'Busy', 'slug' => 'busy']);
    $app = App::factory()->create(['owner_id' => $user->id, 'name' => 'Mine', 'slug' => 'mine']);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}", ['name' => 'Busy'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);

    expect($app->fresh()->slug)->toBe('mine');
});

test('a rename that maps to the same slug keeps it', function () {
    $user = User::factory()->create();
    App::factory()->create(['name' => 'Keep Me', 'slug' => 'keep-me'])->delete();
    $app = App::factory()->create(['owner_id' => $user->id, 'name' => 'Keep Me', 'slug' => 'keep-me-ab12cd']);

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}", ['name' => 'keep me', 'description' => 'updated'])
        ->assertOk()
        ->assertJsonPath('data.name', 'keep me');

    expect($app->fresh()->slug)->toBe('keep-me-ab12cd');

    $plain = App::factory()->create(['owner_id' => $user->id, 'name' => 'Plain', 'slug' => 'plain']);
    $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$plain->id}", ['name' => 'PLAIN'])
        ->assertOk();

    expect($plain->fresh()->slug)->toBe('plain');
});
