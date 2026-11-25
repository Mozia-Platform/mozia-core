<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

/*
|--------------------------------------------------------------------------
| A collection name is unique within its app: 422, not 500
|--------------------------------------------------------------------------
|
| collections has UNIQUE (app_id, name). Creating or renaming onto a taken name
| escaped as an unhandled UniqueConstraintViolationException (HTTP 500). It now
| answers the standard validation error on `name`, both from request validation
| and when a concurrent request wins the race between validation and the write.
|
| The comparison is the constraint's: exact and case-sensitive on PostgreSQL, so
| "Notes" and "notes" are two collections. That is unchanged.
*/

const DUPNAME_MESSAGE = 'A collection with this name already exists in this app.';

function dupnameApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    return [$app, ['X-Mozia-App-Key' => dupnameRawKey($key)], $owner];
}

/** The key's value as a client sends it (hash-only key storage keeps it on `rawKey`). */
function dupnameRawKey(AppKey $key): string
{
    return property_exists($key, 'rawKey') && is_string($key->rawKey) ? $key->rawKey : (string) $key->key_value;
}

function dupnameCreate(App $app, array $headers, string $name): \Illuminate\Testing\TestResponse
{
    return test()->withHeaders($headers)->postJson("/api/apps/{$app->id}/collections", ['name' => $name]);
}

function dupnameAssert422(\Illuminate\Testing\TestResponse $response): void
{
    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.name.0', DUPNAME_MESSAGE);
}

test('creating a collection with a taken name answers 422 on name', function () {
    [$app, $headers] = dupnameApp();

    dupnameCreate($app, $headers, 'notes')->assertCreated();
    dupnameAssert422(dupnameCreate($app, $headers, 'notes'));

    expect(Collection::query()->where('app_id', $app->id)->where('name', 'notes')->count())->toBe(1);
});

test('a dashboard user gets the same 422', function () {
    [$app, , $owner] = dupnameApp();
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'notes']);

    dupnameAssert422(
        $this->actingAs($owner, 'sanctum')->postJson("/api/apps/{$app->id}/collections", ['name' => 'notes'])
    );
});

test('surrounding whitespace is trimmed, so it is the same name', function () {
    [$app, $headers] = dupnameApp();

    dupnameCreate($app, $headers, 'notes')->assertCreated();
    dupnameAssert422(dupnameCreate($app, $headers, '  notes '));
});

test('the same name in another app is allowed', function () {
    [$app, $headers] = dupnameApp();
    [$otherApp, $otherHeaders] = dupnameApp();

    dupnameCreate($app, $headers, 'notes')->assertCreated();
    dupnameCreate($otherApp, $otherHeaders, 'notes')->assertCreated();
});

test('names differing only in case are distinct collections, as in the database constraint', function () {
    [$app, $headers] = dupnameApp();

    dupnameCreate($app, $headers, 'Notes')->assertCreated();
    dupnameCreate($app, $headers, 'notes')->assertCreated();

    expect(Collection::query()->where('app_id', $app->id)->count())->toBe(2);
});

test('renaming a collection onto a taken name answers 422', function () {
    [$app, $headers] = dupnameApp();
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'notes']);
    $todos = Collection::factory()->create(['app_id' => $app->id, 'name' => 'todos']);

    dupnameAssert422(
        $this->withHeaders($headers)->putJson("/api/apps/{$app->id}/collections/{$todos->id}", ['name' => 'notes'])
    );

    expect($todos->refresh()->name)->toBe('todos');
});

test('an update that keeps the collection its own name is not a duplicate', function () {
    [$app, $headers] = dupnameApp();
    $notes = Collection::factory()->create(['app_id' => $app->id, 'name' => 'notes']);

    $this->withHeaders($headers)
        ->putJson("/api/apps/{$app->id}/collections/{$notes->id}", ['name' => 'notes'])
        ->assertOk();
});

test('renaming onto a name used only in another app is allowed', function () {
    [$app, $headers] = dupnameApp();
    [$otherApp] = dupnameApp();
    Collection::factory()->create(['app_id' => $otherApp->id, 'name' => 'notes']);
    $todos = Collection::factory()->create(['app_id' => $app->id, 'name' => 'todos']);

    $this->withHeaders($headers)
        ->putJson("/api/apps/{$app->id}/collections/{$todos->id}", ['name' => 'notes'])
        ->assertOk()
        ->assertJsonPath('data.name', 'notes');
});

test('losing the race to a concurrent create answers 422, not 500', function () {
    [$app, $headers] = dupnameApp();

    // Validation has passed when Eloquent fires `creating`; the row inserted here
    // stands in for a concurrent request that committed in between.
    Event::listen('eloquent.creating: '.Collection::class, function (Collection $collection): void {
        DB::table('collections')->insert([
            'app_id' => $collection->app_id,
            'name' => $collection->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    dupnameAssert422(dupnameCreate($app, $headers, 'notes'));

    // The failed INSERT ran in a savepoint: the connection is still usable.
    expect(Collection::query()->where('app_id', $app->id)->count())->toBe(0);
});

test('losing the race to a concurrent rename answers 422, not 500', function () {
    [$app, $headers] = dupnameApp();
    $todos = Collection::factory()->create(['app_id' => $app->id, 'name' => 'todos']);

    Event::listen('eloquent.updating: '.Collection::class, function (Collection $collection): void {
        DB::table('collections')->insert([
            'app_id' => $collection->app_id,
            'name' => $collection->name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    dupnameAssert422(
        $this->withHeaders($headers)->putJson("/api/apps/{$app->id}/collections/{$todos->id}", ['name' => 'notes'])
    );

    expect($todos->refresh()->name)->toBe('todos');
});

test('a caller who may not create collections learns nothing about existing names', function () {
    [$app] = dupnameApp();
    Collection::factory()->create(['app_id' => $app->id, 'name' => 'entitlements']);

    // Anyone can sign up as an app user; listing hides server-only collections from
    // them, so "already exists" must not reveal one either.
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    $taken = dupnameCreate($app, ['X-Mozia-Session-Token' => $raw], 'entitlements');
    $free = dupnameCreate($app, ['X-Mozia-Session-Token' => $raw], 'no-such-collection');

    $taken->assertForbidden();
    $free->assertForbidden();
    expect($taken->json())->toBe($free->json());
});
