<?php

use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppPasswordResetService;
use Modules\Apps\app\Services\AppSessionService;

/*
|--------------------------------------------------------------------------
| Per-App Authentication Tests
|--------------------------------------------------------------------------
|
| Comprehensive tests for per-app signup, login, logout, reset-password,
| /me endpoint, session tracking, multi-app isolation, and validation.
|
*/

// ═══════════════════════════════════════════════════════════
// Signup
// ═══════════════════════════════════════════════════════════

test('new user can sign up for an app', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Jane Doe',
        'email' => 'jane@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Account created successfully.')
        ->assertJsonStructure([
            'success',
            'data' => ['user' => ['id', 'name', 'email'], 'session_token', 'session' => ['id', 'expires_at']],
            'message',
        ]);

    $this->assertDatabaseHas('app_users', [
        'app_id' => $app->id,
        'email' => 'jane@example.com',
    ]);

    $appUser = AppUser::query()
        ->where('app_id', $app->id)
        ->where('email', 'jane@example.com')
        ->first();

    $this->assertDatabaseHas('app_sessions', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
});

test('user cannot sign up for an app they already belong to', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'existing@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Existing User',
        'email' => 'existing@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('same email can sign up for different apps', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $this->postJson("/api/apps/{$appA->id}/auth/signup", [
        'name' => 'Test User',
        'email' => 'shared@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $this->postJson("/api/apps/{$appB->id}/auth/signup", [
        'name' => 'Test User',
        'email' => 'shared@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    expect(AppUser::where('email', 'shared@example.com')->count())->toBe(2);
});

test('signup requires name, email, and password', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'password']);
});

test('signup requires valid email', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Test User',
        'email' => 'not-an-email',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('signup requires password confirmation', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
});

test('signup requires minimum password length', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'short',
        'password_confirmation' => 'short',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
});

test('signup returns 404 for non-existent app', function () {
    $response = $this->postJson('/api/apps/99999/auth/signup', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertNotFound();
});

test('signup creates a usable session token', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Token User',
        'email' => 'token@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertCreated();

    $sessionToken = $response->json('data.session_token');
    expect($sessionToken)->toBeString()->not->toBeEmpty()->toStartWith('mz_session_');

    $meResponse = $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);

    $meResponse->assertOk()
        ->assertJsonPath('data.user.email', 'token@example.com');
});

// ═══════════════════════════════════════════════════════════
// Login
// ═══════════════════════════════════════════════════════════

test('user can log in to an app they belong to', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'login@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'login@example.com',
        'password' => 'password',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Logged in successfully.')
        ->assertJsonPath('data.user.email', 'login@example.com')
        ->assertJsonStructure([
            'success',
            'data' => ['user' => ['id', 'name', 'email'], 'session_token', 'session' => ['id', 'expires_at']],
            'message',
        ]);

    $appUser = AppUser::query()
        ->where('app_id', $app->id)
        ->where('email', 'login@example.com')
        ->first();

    $this->assertDatabaseHas('app_sessions', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
});

test('login with invalid password returns error', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'wrongpass@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'wrongpass@example.com',
        'password' => 'wrong-password',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('login with non-existent email returns error', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'nonexistent@example.com',
        'password' => 'password',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('user cannot log in to an app they do not belong to', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    AppUser::factory()->create([
        'app_id' => $appA->id,
        'email' => 'onlyA@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$appB->id}/auth/login", [
        'email' => 'onlyA@example.com',
        'password' => 'password',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('login requires email and password', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password']);
});

test('login returns a valid session token', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'session@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'session@example.com',
        'password' => 'password',
    ]);

    $sessionToken = $response->json('data.session_token');
    expect($sessionToken)->toBeString()->not->toBeEmpty()->toStartWith('mz_session_');

    $meResponse = $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);

    $meResponse->assertOk()
        ->assertJsonPath('data.user.email', 'session@example.com');
});

test('login with device info stores device data in session', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'device@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'device@example.com',
        'password' => 'password',
        'device_info' => [
            'device_name' => 'iPhone 15 Pro',
            'os' => 'iOS 17',
            'browser' => 'Safari',
        ],
    ]);

    $response->assertOk();

    $session = AppSession::query()
        ->where('app_id', $app->id)
        ->where('app_user_id', $appUser->id)
        ->latest()
        ->first();

    expect($session->device_info)->toBeArray()
        ->and($session->device_info['device_name'])->toBe('iPhone 15 Pro');
});

// ═══════════════════════════════════════════════════════════
// Logout
// ═══════════════════════════════════════════════════════════

test('authenticated user can log out from an app', function () {
    $app = App::factory()->create();

    $loginResponse = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Logout User',
        'email' => 'logout@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $sessionToken = $loginResponse->json('data.session_token');

    $response = $this->postJson("/api/apps/{$app->id}/auth/logout", [], [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Logged out successfully.');
});

test('unauthenticated user cannot log out', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/logout");

    $response->assertUnauthorized();
});

test('logout revokes the session', function () {
    $app = App::factory()->create();

    $signupResponse = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Revoke User',
        'email' => 'revoke@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $sessionToken = $signupResponse->json('data.session_token');
    $sessionId = $signupResponse->json('data.session.id');

    $this->postJson("/api/apps/{$app->id}/auth/logout", [], [
        'X-Mozia-Session-Token' => $sessionToken,
    ])->assertOk();

    $this->assertDatabaseMissing('app_sessions', [
        'id' => $sessionId,
    ]);

    $meResponse = $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);
    $meResponse->assertUnauthorized();
});

test('logout via session_token body param works', function () {
    $app = App::factory()->create();

    $signupResponse = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Body Logout User',
        'email' => 'bodylogout@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $sessionToken = $signupResponse->json('data.session_token');

    $response = $this->postJson("/api/apps/{$app->id}/auth/logout", [
        'session_token' => $sessionToken,
    ], [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);

    $response->assertOk();
});

// ═══════════════════════════════════════════════════════════
// Reset Password
// ═══════════════════════════════════════════════════════════

test('user can reset password with a valid token', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'reset@example.com',
    ]);

    $tokenResult = app(AppPasswordResetService::class)->createToken($app, 'reset@example.com');

    $response = $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'reset@example.com',
        'token' => $tokenResult['raw_token'],
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Password reset successfully. All sessions have been revoked.');
});

test('reset password revokes all sessions for user on that app', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'sessions@example.com',
    ]);

    $sessionService = app(AppSessionService::class);
    $sessionService->create($app, $appUser);
    $sessionService->create($app, $appUser);
    $sessionService->create($app, $appUser);

    expect(AppSession::where('app_user_id', $appUser->id)->count())->toBe(3);

    $tokenResult = app(AppPasswordResetService::class)->createToken($app, 'sessions@example.com');

    $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'sessions@example.com',
        'token' => $tokenResult['raw_token'],
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ])->assertOk();

    expect(AppSession::where('app_user_id', $appUser->id)->count())->toBe(0);
});

test('reset password fails with invalid token', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'badtoken@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'badtoken@example.com',
        'token' => 'invalid-token-value',
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('reset password fails for user not belonging to app', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'nobody@example.com',
        'token' => 'some-token',
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('reset password validates input', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/reset-password", []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'password', 'token']);
});

test('after reset password user can login with new password', function () {
    $app = App::factory()->create();

    $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Reset Login User',
        'email' => 'resetlogin@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $tokenResult = app(AppPasswordResetService::class)->createToken($app, 'resetlogin@example.com');

    $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'resetlogin@example.com',
        'token' => $tokenResult['raw_token'],
        'password' => 'brandnewpass123',
        'password_confirmation' => 'brandnewpass123',
    ])->assertOk();

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'resetlogin@example.com',
        'password' => 'brandnewpass123',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true);
});

test('after reset password old password no longer works', function () {
    $app = App::factory()->create();

    $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Old Pass User',
        'email' => 'oldpass@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $tokenResult = app(AppPasswordResetService::class)->createToken($app, 'oldpass@example.com');

    $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
        'email' => 'oldpass@example.com',
        'token' => $tokenResult['raw_token'],
        'password' => 'brandnewpass123',
        'password_confirmation' => 'brandnewpass123',
    ])->assertOk();

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'oldpass@example.com',
        'password' => 'password123',
    ]);

    $response->assertUnprocessable();
});

// ═══════════════════════════════════════════════════════════
// /me Endpoint
// ═══════════════════════════════════════════════════════════

test('authenticated user can access /me endpoint', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'me@example.com',
        'name' => 'Me User',
    ]);

    $loginResponse = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'me@example.com',
        'password' => 'password',
    ]);

    $sessionToken = $loginResponse->json('data.session_token');

    $response = $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.user.email', 'me@example.com')
        ->assertJsonPath('data.user.name', 'Me User');
});

test('unauthenticated user cannot access /me endpoint', function () {
    $app = App::factory()->create();

    $response = $this->getJson("/api/apps/{$app->id}/auth/me");

    $response->assertUnauthorized();
});

test('session token for different app cannot access /me', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $signupResponse = $this->postJson("/api/apps/{$appA->id}/auth/signup", [
        'name' => 'Cross App',
        'email' => 'crossme@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $sessionToken = $signupResponse->json('data.session_token');

    $response = $this->getJson("/api/apps/{$appB->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);

    $response->assertUnauthorized();
});

// ═══════════════════════════════════════════════════════════
// Social Login (Google OAuth)
// ═══════════════════════════════════════════════════════════

test('social login requires access_token or id_token', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/social-login", [
        'provider' => 'google',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['access_token', 'id_token']);
});

test('social login returns 503 when Google OAuth not configured', function () {
    config(['services.google.client_id' => null]);

    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/social-login", [
        'provider' => 'google',
        'access_token' => 'fake-token',
    ]);

    $response->assertStatus(503)
        ->assertJsonPath('message', 'Google OAuth is not configured.');
});

// ═══════════════════════════════════════════════════════════
// Multi-App Isolation
// ═══════════════════════════════════════════════════════════

test('user signed up for app A cannot log in to app B', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $this->postJson("/api/apps/{$appA->id}/auth/signup", [
        'name' => 'Isolated User',
        'email' => 'isolated@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $response = $this->postJson("/api/apps/{$appB->id}/auth/login", [
        'email' => 'isolated@example.com',
        'password' => 'password123',
    ]);

    $response->assertUnprocessable();
});

test('user can be member of multiple apps independently', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $this->postJson("/api/apps/{$appA->id}/auth/signup", [
        'name' => 'Multi-App User',
        'email' => 'multi@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $this->postJson("/api/apps/{$appB->id}/auth/signup", [
        'name' => 'Multi-App User',
        'email' => 'multi@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $loginA = $this->postJson("/api/apps/{$appA->id}/auth/login", [
        'email' => 'multi@example.com',
        'password' => 'password123',
    ]);
    $loginA->assertOk();

    $loginB = $this->postJson("/api/apps/{$appB->id}/auth/login", [
        'email' => 'multi@example.com',
        'password' => 'password123',
    ]);
    $loginB->assertOk();

    $appUserA = AppUser::where('app_id', $appA->id)->where('email', 'multi@example.com')->first();
    $appUserB = AppUser::where('app_id', $appB->id)->where('email', 'multi@example.com')->first();

    expect($appUserA->id)->not->toBe($appUserB->id);

    $sessionsA = AppSession::where('app_user_id', $appUserA->id)->count();
    $sessionsB = AppSession::where('app_user_id', $appUserB->id)->count();

    expect($sessionsA)->toBeGreaterThanOrEqual(1);
    expect($sessionsB)->toBeGreaterThanOrEqual(1);
});

test('resetting password on app A does not affect app B sessions', function () {
    $appA = App::factory()->create();
    $appB = App::factory()->create();

    $this->postJson("/api/apps/{$appA->id}/auth/signup", [
        'name' => 'Cross Reset',
        'email' => 'crossreset@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $this->postJson("/api/apps/{$appB->id}/auth/signup", [
        'name' => 'Cross Reset',
        'email' => 'crossreset@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertCreated();

    $this->postJson("/api/apps/{$appA->id}/auth/login", [
        'email' => 'crossreset@example.com',
        'password' => 'password123',
    ])->assertOk();

    $this->postJson("/api/apps/{$appB->id}/auth/login", [
        'email' => 'crossreset@example.com',
        'password' => 'password123',
    ])->assertOk();

    $appUserA = AppUser::where('app_id', $appA->id)->where('email', 'crossreset@example.com')->first();
    $appUserB = AppUser::where('app_id', $appB->id)->where('email', 'crossreset@example.com')->first();

    $tokenResult = app(AppPasswordResetService::class)->createToken($appA, 'crossreset@example.com');

    $this->postJson("/api/apps/{$appA->id}/auth/reset-password", [
        'email' => 'crossreset@example.com',
        'token' => $tokenResult['raw_token'],
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ])->assertOk();

    expect(AppSession::where('app_user_id', $appUserA->id)->count())->toBe(0);

    expect(AppSession::where('app_user_id', $appUserB->id)->count())->toBeGreaterThanOrEqual(1);
});

// ═══════════════════════════════════════════════════════════
// Session Tracking
// ═══════════════════════════════════════════════════════════

test('signup creates an app session record', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Session Test',
        'email' => 'sessiontest@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertCreated();

    $sessionData = $response->json('data.session');
    expect($sessionData['id'])->toBeInt();
    expect($sessionData['expires_at'])->not->toBeNull();

    $sessionToken = $response->json('data.session_token');
    expect($sessionToken)->toStartWith('mz_session_');

    $session = AppSession::find($sessionData['id']);
    expect($session->token_hash)->not->toStartWith('mz_session_');
});

test('login creates an app session record', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'loginsession@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'loginsession@example.com',
        'password' => 'password',
    ]);

    $response->assertOk();

    $sessionData = $response->json('data.session');
    expect($sessionData['id'])->toBeInt();
    expect($sessionData['expires_at'])->not->toBeNull();

    $sessionToken = $response->json('data.session_token');
    expect($sessionToken)->toStartWith('mz_session_');
});

test('session records last_active_at on creation', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'active@example.com',
    ]);

    $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'active@example.com',
        'password' => 'password',
    ]);

    $session = AppSession::query()
        ->where('app_id', $app->id)
        ->where('app_user_id', $appUser->id)
        ->latest()
        ->first();

    expect($session->last_active_at)->not->toBeNull();
});

test('session token_hash is a sha256 hash not a raw token', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Hash Test',
        'email' => 'hashtest@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $sessionId = $response->json('data.session.id');
    $sessionToken = $response->json('data.session_token');

    $session = AppSession::find($sessionId);

    expect($session->token_hash)->toBe(hash('sha256', $sessionToken));
});

// ═══════════════════════════════════════════════════════════
// Inertia Auth Pages
// ═══════════════════════════════════════════════════════════

test('app login page renders via inertia', function () {
    $this->withoutVite();
    $app = App::factory()->create();

    $response = $this->get("/apps/{$app->id}/auth/login");

    $response->assertOk();
});

test('app signup page renders via inertia', function () {
    $this->withoutVite();
    $app = App::factory()->create();

    $response = $this->get("/apps/{$app->id}/auth/signup");

    $response->assertOk();
});

// ═══════════════════════════════════════════════════════════
// Full Signup → Login → Me → Logout Flow
// ═══════════════════════════════════════════════════════════

test('full auth flow: signup → login → me → logout', function () {
    $app = App::factory()->create();

    // 1. Signup
    $signupResponse = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Flow User',
        'email' => 'flow@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);
    $signupResponse->assertCreated();

    // 2. Login
    $loginResponse = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'flow@example.com',
        'password' => 'password123',
    ]);
    $loginResponse->assertOk();
    $sessionToken = $loginResponse->json('data.session_token');
    expect($sessionToken)->not->toBeEmpty();

    // 3. Me
    $meResponse = $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);
    $meResponse->assertOk()
        ->assertJsonPath('data.user.email', 'flow@example.com');

    // 4. Logout
    $logoutResponse = $this->postJson("/api/apps/{$app->id}/auth/logout", [], [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);
    $logoutResponse->assertOk();

    // 5. Session is now invalid
    $meAfterLogout = $this->getJson("/api/apps/{$app->id}/auth/me", [
        'X-Mozia-Session-Token' => $sessionToken,
    ]);
    $meAfterLogout->assertUnauthorized();
});
