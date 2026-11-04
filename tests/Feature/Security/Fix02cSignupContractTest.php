<?php

use App\Enums\AppKeyType;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;

/**
 * FIX-02C — the signup contract the SDKs now send against.
 *
 * Every SDK used to send `username`/`data` and omit `name` and `password_confirmation`,
 * so signup returned 422 from every platform. These pin the server side of the contract
 * the SDKs were aligned to, and the error bodies they have to be able to read.
 */
function fix02cApp(): array
{
    $app = App::factory()->create();
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    return [$app, ['X-Mozia-App-Key' => $key->key_value]];
}

function fix02cPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
    ], $overrides);
}

test('the documented payload creates a user and returns a usable session', function (): void {
    [$app, $headers] = fix02cApp();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload(), $headers)
        ->assertCreated();

    $response->assertJsonPath('data.user.name', 'Ada Lovelace')
        ->assertJsonPath('data.user.email', 'ada@example.test')
        ->assertJsonStructure(['data' => ['user' => ['id', 'name', 'email', 'email_verified_at'], 'session_token', 'session' => ['id', 'expires_at']]]);

    expect($response->json('data.session_token'))->toBeString()->not->toBeEmpty();

    // The session the signup returned is immediately usable.
    $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $response->json('data.session_token'),
    ])->assertOk()->assertJsonPath('data.user.email', 'ada@example.test');
});

test('device info creates an installation and is recorded on the session', function (): void {
    [$app, $headers] = fix02cApp();

    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload([
        'device_info' => ['device_name' => 'Pixel 8', 'os' => 'Android 14', 'browser' => 'Chrome'],
    ]), $headers)
        ->assertCreated()
        ->assertJsonStructure(['data' => ['installation' => ['id', 'device_type']]]);
});

/*
|--------------------------------------------------------------------------
| The rules the SDKs had to be aligned to
|--------------------------------------------------------------------------
*/

test('signup without password_confirmation is refused', function (): void {
    [$app, $headers] = fix02cApp();
    $payload = fix02cPayload();
    unset($payload['password_confirmation']);

    $this->postJson("/api/apps/{$app->id}/auth/signup", $payload, $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    expect(AppUser::query()->count())->toBe(0);
});

test('a mismatched confirmation is refused', function (): void {
    [$app, $headers] = fix02cApp();

    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload([
        'password_confirmation' => 'something-else',
    ]), $headers)->assertStatus(422)->assertJsonValidationErrors('password');

    expect(AppUser::query()->count())->toBe(0);
});

test('the payload every SDK used to send is refused on all three missing fields', function (): void {
    [$app, $headers] = fix02cApp();

    // username + password + data: no name, no email, no confirmation.
    $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'username' => 'ada',
        'password' => 'correct-horse-battery',
        'data' => ['plan' => 'free'],
    ], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email', 'password']);

    expect(AppUser::query()->count())->toBe(0);
});

test('name and email are each required on their own', function (string $field): void {
    [$app, $headers] = fix02cApp();
    $payload = fix02cPayload();
    unset($payload[$field]);

    $this->postJson("/api/apps/{$app->id}/auth/signup", $payload, $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with(['name', 'email']);

test('a password under eight characters is refused', function (): void {
    [$app, $headers] = fix02cApp();

    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload([
        'password' => 'short',
        'password_confirmation' => 'short',
    ]), $headers)->assertStatus(422)->assertJsonValidationErrors('password');
});

test('a malformed email is refused', function (): void {
    [$app, $headers] = fix02cApp();

    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload(['email' => 'not-an-email']), $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');
});

/*
|--------------------------------------------------------------------------
| The rejection has to say why
|--------------------------------------------------------------------------
*/

test('a duplicate email says so, rather than returning a bare 422', function (): void {
    [$app, $headers] = fix02cApp();

    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload(), $headers)->assertCreated();

    // This used to answer `"errors": []`: the service built a custom response, and the
    // handler rebuilt the body from an empty validator, so the reason never arrived.
    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload(), $headers)
        ->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'This email is already registered for this app.');

    expect(AppUser::query()->count())->toBe(1);
});

test('wrong login credentials say so, without revealing whether the address exists', function (): void {
    [$app, $headers] = fix02cApp();
    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload(), $headers)->assertCreated();

    $known = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'ada@example.test',
        'password' => 'wrong-password',
    ], $headers)->assertStatus(422);

    $unknown = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'nobody@example.test',
        'password' => 'wrong-password',
    ], $headers)->assertStatus(422);

    expect($known->json('errors.email.0'))->toBe('The provided credentials are incorrect.')
        ->and($unknown->json('errors.email.0'))->toBe($known->json('errors.email.0'));
});

/*
|--------------------------------------------------------------------------
| Signup, then login, then authenticated access
|--------------------------------------------------------------------------
*/

test('a user can sign up, log in again, and reach records with that session', function (): void {
    [$app, $headers] = fix02cApp();
    $collection = Modules\Collections\app\Models\Collection::factory()->create([
        'app_id' => $app->id,
        'app_user_permissions' => ['create' => true, 'read' => true],
    ]);

    $this->postJson("/api/apps/{$app->id}/auth/signup", fix02cPayload(), $headers)->assertCreated();

    $login = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'ada@example.test',
        'password' => 'correct-horse-battery',
    ], $headers)->assertOk();

    $session = ['X-Mozia-Session-Token' => $login->json('data.session_token')];

    $this->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
        'data' => ['title' => 'after signup'],
    ], $session)->assertCreated()->assertJsonPath('data.is_owner', true);

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records", $session)
        ->assertOk()
        ->assertJsonCount(1, 'data');
});
