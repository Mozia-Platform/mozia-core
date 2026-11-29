<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;

/*
|--------------------------------------------------------------------------
| O24 (Core 1.2.0) -- a NUL character in any validated text input is a 422
|--------------------------------------------------------------------------
|
| PostgreSQL refuses U+0000 in a bound text parameter (22021) and in jsonb (22P05); both
| escaped as a 500. Every string a validator has a rule for is now refused with a 422
| naming the field (NoNulCharacter, registered on every validator), and free-form JSON
| inputs carry the rule themselves. The value is never echoed.
*/

function nulMessage(string $field): string
{
    return "The {$field} field must not contain the NUL character (\\u0000).";
}

test('every validator refuses a NUL in a ruled string, naming the field', function (): void {
    $validator = Validator::make(
        ['name' => "a\0b", 'nested' => ['title' => "x\0"], 'clean' => 'ok', 'unruled' => "z\0"],
        ['name' => ['required', 'string'], 'nested.title' => ['string'], 'clean' => ['string']],
    );

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->toArray())->toBe([
            'name' => [nulMessage('name')],
            'nested.title' => [nulMessage('nested.title')],
        ]);
});

test('a field that already fails another rule keeps that error alone, and arrays are left to their own rules', function (): void {
    $validator = Validator::make(
        ['code' => "ab\0", 'list' => ["a\0"]],
        ['code' => ['string', 'size:2'], 'list' => ['array']],
    );

    expect($validator->errors()->toArray())->toBe([
        'code' => ['The code field must be 2 characters.'],
    ]);
});

test('a key with a dot or an asterisk is named as sent, once', function (): void {
    $validator = Validator::make(
        ['map' => ['a.b' => "x\0", 'c*d' => "y\0", 'plain' => 'ok']],
        ['map.*' => ['string']],
    );

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->toArray())->toBe([
            'map.a.b' => [nulMessage('map.a.b')],
            'map.c*d' => [nulMessage('map.c*d')],
        ]);
});

test('an app user cannot sign up with a NUL in their name or device details', function (array $body, array $fields): void {
    $app = App::factory()->create();

    $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Nul Test',
        'email' => 'nul-'.uniqid().'@mozia-nul.io',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        ...$body,
    ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors', collect($fields)->mapWithKeys(fn (string $field): array => [$field => [nulMessage($field)]])->all());

    expect(AppUser::query()->where('app_id', $app->id)->count())->toBe(0);
})->with([
    'name' => [['name' => "Nul\0Test"], ['name']],
    // device_info is stored as JSON, so the whole object carries the rule too.
    'device name' => [['device_info' => ['device_name' => "ph\0ne"]], ['device_info', 'device_info.device_name']],
    'unruled device detail' => [['device_info' => ['model' => "x\0y"]], ['device_info']],
]);

test('an analytics payload with a NUL in a key or a value is refused and not stored', function (array $payload): void {
    $app = App::factory()->create();
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->withScopes(['analytics.write'])->create(['app_id' => $app->id]);
    $headers = ['X-Mozia-App-Key' => $key->rawKey];

    $this->postJson("/api/apps/{$app->id}/analytics", ['event' => 'nul_event', 'payload' => $payload], $headers)
        ->assertStatus(422)
        ->assertJsonPath('errors', ['payload' => [nulMessage('payload')]]);

    expect(DB::table('analytics')->where('app_id', $app->id)->count())->toBe(0);
})->with([
    'value' => [['screen' => "ho\0me"]],
    'nested key' => [['meta' => ["k\0" => 1]]],
]);

test('a Dashboard user cannot save a NUL in their profile name', function (): void {
    $user = User::factory()->create(['name' => 'Before']);

    $this->actingAs($user)
        ->patchJson(route('profile.update'), ['name' => "Af\0ter", 'email' => $user->email])
        ->assertStatus(422)
        ->assertJsonPath('errors.name', [nulMessage('name')]);

    expect($user->fresh()->name)->toBe('Before');
});

test('a collection schema or permission map with a NUL anywhere is refused and not stored', function (array $body, string $field): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections", ['name' => 'nulled', ...$body])
        ->assertStatus(422)
        ->assertJsonPath("errors.{$field}", [nulMessage($field)]);

    expect(DB::table('collections')->where('app_id', $app->id)->where('name', 'nulled')->exists())->toBeFalse();
})->with([
    'unruled schema field key' => [['schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'description' => "ab\0c"]]]], 'schema'],
    'app-user permission key' => [['app_user_permissions' => ['read' => true, "wr\0ite" => true]], 'app_user_permissions'],
    'public-key permission value' => [['public_key_permissions' => ['read' => "tr\0ue"]], 'public_key_permissions'],
]);
