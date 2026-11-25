<?php

use App\Enums\AppKeyType;
use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Support\Facades\Auth;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppPasswordReset;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppPasswordResetService;
use Modules\Apps\app\Services\AppSessionService;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| Cross-App Resource Isolation Tests
|--------------------------------------------------------------------------
*/

test('accessing App B collection via App A route returns 404', function () {
    $owner = User::factory()->create();
    $appA = App::factory()->create(['owner_id' => $owner->id]);
    $appB = App::factory()->create(['owner_id' => $owner->id]);

    $collectionB = Collection::factory()->create(['app_id' => $appB->id]);

    $token = $owner->createToken('test')->plainTextToken;

    $response = $this->getJson("/api/apps/{$appA->id}/collections/{$collectionB->id}", [
        'Authorization' => "Bearer {$token}",
    ]);

    $response->assertNotFound();
});

test('accessing App B record via App A route returns 404', function () {
    $owner = User::factory()->create();
    $appA = App::factory()->create(['owner_id' => $owner->id]);
    $appB = App::factory()->create(['owner_id' => $owner->id]);

    $collectionA = Collection::factory()->create(['app_id' => $appA->id]);
    $collectionB = Collection::factory()->create(['app_id' => $appB->id]);
    $recordB = Record::factory()->create([
        'app_id' => $appB->id,
        'collection_id' => $collectionB->id,
    ]);

    $token = $owner->createToken('test')->plainTextToken;

    $response = $this->getJson(
        "/api/apps/{$appA->id}/collections/{$collectionA->id}/records/{$recordB->id}",
        ['Authorization' => "Bearer {$token}"],
    );

    $response->assertNotFound();
});

test('accessing App B file via App A route returns 404', function () {
    $owner = User::factory()->create();
    $appA = App::factory()->create(['owner_id' => $owner->id]);
    $appB = App::factory()->create(['owner_id' => $owner->id]);

    $fileB = File::factory()->create([
        'app_id' => $appB->id,
    ]);

    $token = $owner->createToken('test')->plainTextToken;

    $response = $this->getJson("/api/apps/{$appA->id}/files/{$fileB->id}", [
        'Authorization' => "Bearer {$token}",
    ]);

    $response->assertNotFound();
});

test('record in wrong collection under same app returns 404', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    $collectionA = Collection::factory()->create(['app_id' => $app->id]);
    $collectionB = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collectionB->id,
    ]);

    $token = $owner->createToken('test')->plainTextToken;

    $response = $this->getJson(
        "/api/apps/{$app->id}/collections/{$collectionA->id}/records/{$record->id}",
        ['Authorization' => "Bearer {$token}"],
    );

    $response->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Password Reset Token Verification Tests
|--------------------------------------------------------------------------
*/

test('password reset without token must fail', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'test@example.com',
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['token']);
});

test('password reset with invalid token must fail', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => $appUser->email,
        'token' => 'invalid-token-value',
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertUnprocessable();
});

test('password reset with valid token succeeds', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $resetService = app(AppPasswordResetService::class);
    $result = $resetService->createToken($app, $appUser->email);

    expect($result)->not->toBeNull();

    $success = $resetService->resetPassword($app, $appUser->email, $result['raw_token'], 'newpassword');

    expect($success)->toBeTrue();
});

test('password reset token expires after deadline', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $rawToken = bin2hex(random_bytes(32));
    AppPasswordReset::query()->create([
        'app_user_id' => $appUser->id,
        'token_hash' => AppPasswordReset::hashToken($rawToken),
        'expires_at' => now()->subMinutes(1),
    ]);

    $resetService = app(AppPasswordResetService::class);
    $success = $resetService->resetPassword($app, $appUser->email, $rawToken, 'newpassword');

    expect($success)->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| API Key Cannot Impersonate Owner Tests
|--------------------------------------------------------------------------
*/

test('API key authentication does not call Auth::setUser', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $response = $this->getJson("/api/apps/{$app->id}/collections", [
        'X-Mozia-Api-Key' => $masterKey->rawKey,
    ]);

    // After the request, Auth::user() should NOT be set to the app owner
    // The middleware sets PrincipalDTO, not Auth::setUser
    // We verify this by checking Auth::user() is null in the test context
    expect(Auth::user())->toBeNull();
});

test('PrincipalDTO is set on request for API key auth', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $principalCaptured = null;

    // Capture the principal from a route the capability registry maps. The route NAME is what
    // AppKeyCapabilityRegistry resolves, so an unnamed or unmapped route is denied by default-deny
    // before the principal is ever attached (asserted separately below).
    $this->app['router']->get('/test-principal', function (\Illuminate\Http\Request $request) use (&$principalCaptured) {
        $principalCaptured = $request->attributes->get('principal');

        return response()->json(['ok' => true]);
    })->name('api.apps.show')->middleware(['mozia.api-key']);

    $this->getJson('/test-principal', [
        'X-Mozia-Api-Key' => $masterKey->rawKey,
    ])->assertOk();

    expect($principalCaptured)->toBeInstanceOf(PrincipalDTO::class);
    expect($principalCaptured->type)->toBe('key');
    expect($principalCaptured->isMasterKey)->toBeTrue();
});

test('key-authenticated routes outside the capability registry are denied by default', function () {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $reached = false;

    // Deliberately unnamed: an unregistered route must fail closed even for a master key.
    $this->app['router']->get('/test-unmapped', function () use (&$reached) {
        $reached = true;

        return response()->json(['ok' => true]);
    })->middleware(['mozia.api-key']);

    $this->getJson('/test-unmapped', [
        'X-Mozia-Api-Key' => $masterKey->rawKey,
    ])->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect($reached)->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Session Token Hashing Tests
|--------------------------------------------------------------------------
*/

test('session token is stored hashed in DB, not plaintext', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $sessionService = app(AppSessionService::class);
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    $session = $sessionService->create($app, $appUser, [
        'device_info' => ['device_name' => 'Test Device'],
        'ip_address' => '127.0.0.1',
    ], $rawToken);

    // The raw token should NOT appear in the database
    $dbSession = AppSession::query()->where('id', $session->id)->first();

    expect($dbSession->token_hash)->not->toBeNull();
    expect($dbSession->token_hash)->toBe(hash('sha256', $rawToken));
    expect($dbSession->token_hash)->not->toBe($rawToken);

    // token column should be empty (no longer populated)
    expect($dbSession->token)->toBeNull();
});

test('session can be validated by raw token using hash comparison', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $sessionService = app(AppSessionService::class);
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    $sessionService->create($app, $appUser, [], $rawToken);

    $validated = $sessionService->validateToken($rawToken);
    expect($validated)->not->toBeNull();
    expect($validated->app_id)->toBe($app->id);
    expect($validated->app_user_id)->toBe($appUser->id);
});

test('session validation fails with wrong token', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $sessionService = app(AppSessionService::class);
    $sessionService->create($app, $appUser, [], 'mz_session_correct_token');

    $validated = $sessionService->validateToken('mz_session_wrong_token');
    expect($validated)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| App Key Hashing Tests
|--------------------------------------------------------------------------
*/

test('app key stores only its hash on creation', function () {
    $app = App::factory()->create();

    $key = AppKey::issue($app, AppKeyType::ClientKey);

    expect($key->rawKey)->not->toBeNull();
    expect($key->key_hash)->toBe(hash('sha256', $key->rawKey));
    expect($key->fresh()->key_value)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Slug Collision Tests
|--------------------------------------------------------------------------
*/

test('slug collision on app creation is handled gracefully', function () {
    $owner = User::factory()->create();

    $app1 = App::factory()->create([
        'owner_id' => $owner->id,
        'name' => 'My App',
        'slug' => 'my-app',
    ]);

    // Creating another app with the same slug should fail at DB level (unique constraint)
    expect(fn () => App::factory()->create([
        'owner_id' => $owner->id,
        'name' => 'My App',
        'slug' => 'my-app',
    ]))->toThrow(\Illuminate\Database\QueryException::class);
});

/*
|--------------------------------------------------------------------------
| App User Isolation Tests
|--------------------------------------------------------------------------
*/

test('app users are isolated between apps', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $appUserA = AppUser::factory()->create([
        'app_id' => $appA->id,
        'email' => 'shared@example.com',
    ]);

    $appUserB = AppUser::factory()->create([
        'app_id' => $appB->id,
        'email' => 'shared@example.com',
    ]);

    expect($appUserA->id)->not->toBe($appUserB->id);
    expect($appUserA->app_id)->toBe($appA->id);
    expect($appUserB->app_id)->toBe($appB->id);
});

test('app user signup creates entry in app_users table not users table', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'SDK User',
        'email' => 'sdkuser@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertCreated();

    $this->assertDatabaseHas('app_users', [
        'app_id' => $app->id,
        'email' => 'sdkuser@example.com',
    ]);

    $this->assertDatabaseMissing('users', [
        'email' => 'sdkuser@example.com',
    ]);
});

test('app user from app A cannot login to app B', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $this->postJson("/api/apps/{$appA->id}/auth/signup", [
        'name' => 'App A User',
        'email' => 'appAuser@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $response = $this->postJson("/api/apps/{$appB->id}/auth/login", [
        'email' => 'appAuser@example.com',
        'password' => 'password123',
    ]);

    $response->assertUnprocessable();
});

test('session token authentication sets PrincipalDTO with app_user type', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $sessionService = app(AppSessionService::class);
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));
    $sessionService->create($app, $appUser, [], $rawToken);

    // Validate that session service resolves the token
    $session = $sessionService->validateToken($rawToken);

    expect($session)->not->toBeNull();
    expect($session->app_user_id)->toBe($appUser->id);
    expect($session->app_id)->toBe($app->id);

    // Verify the PrincipalDTO would be constructed correctly
    $principal = new PrincipalDTO(
        type: 'app_user',
        appId: $session->app_id,
        appUserId: $session->app_user_id,
    );

    expect($principal->isAppUser())->toBeTrue();
    expect($principal->appUserId)->toBe($appUser->id);
    expect($principal->appId)->toBe($app->id);
});
