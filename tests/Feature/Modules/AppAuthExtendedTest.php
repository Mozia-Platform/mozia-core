<?php

use App\Enums\AppKeyType;
use App\Models\User;
use App\Services\ACLService;
use Illuminate\Support\Facades\Mail;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;
use Modules\Apps\app\Services\AppEmailVerificationService;
use Modules\Apps\app\Services\AppSessionService;

/*
|--------------------------------------------------------------------------
| Extended App Auth Tests
|--------------------------------------------------------------------------
|
| Tests for forgot-password, email verification, installation auto-creation
| on login, ACLService, and session token authentication.
|
*/

// ═══════════════════════════════════════════════════════════
// Forgot Password
// ═══════════════════════════════════════════════════════════

test('forgot password returns success for valid user', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'forgot@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", [
        'email' => 'forgot@example.com',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'If an account with that email exists, a password reset link has been sent.');
});

test('forgot password returns success even for non-existent user (prevents enumeration)', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", [
        'email' => 'nonexistent@example.com',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true);
});

test('forgot password validates email is required', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", []);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('forgot password validates email format', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", [
        'email' => 'not-an-email',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

// ═══════════════════════════════════════════════════════════
// Email Verification
// ═══════════════════════════════════════════════════════════

test('verify email succeeds with valid token', function () {
    Mail::fake();

    $app = App::factory()->create();
    $appUser = AppUser::factory()->unverified()->create([
        'app_id' => $app->id,
        'email' => 'verify@example.com',
    ]);

    $service = app(AppEmailVerificationService::class);
    $result = $service->createAndSend($app, $appUser);

    $rawToken = $result['raw_token'];

    $response = $this->postJson("/api/apps/{$app->id}/auth/verify-email", [
        'email' => 'verify@example.com',
        'token' => $rawToken,
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Email verified successfully.');

    expect($appUser->fresh()->email_verified_at)->not->toBeNull();
});

test('verify email fails with invalid token', function () {
    $app = App::factory()->create();
    AppUser::factory()->unverified()->create([
        'app_id' => $app->id,
        'email' => 'verify-fail@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/verify-email", [
        'email' => 'verify-fail@example.com',
        'token' => 'invalid-token',
    ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});

test('resend verification returns success for unverified user', function () {
    Mail::fake();

    $app = App::factory()->create();
    AppUser::factory()->unverified()->create([
        'app_id' => $app->id,
        'email' => 'resend@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/resend-verification", [
        'email' => 'resend@example.com',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'If an unverified account with that email exists, a verification link has been sent.');
});

test('resend verification answers a verified user like any other address', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'already-verified@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/resend-verification", [
        'email' => 'already-verified@example.com',
    ]);

    $response->assertOk()
        ->assertJsonPath('message', 'If an unverified account with that email exists, a verification link has been sent.');
});

// ═══════════════════════════════════════════════════════════
// Installation Auto-Creation on Login/Signup
// ═══════════════════════════════════════════════════════════

test('login with device info creates an installation', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'device-install@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => $appUser->email,
        'password' => 'password',
        'device_info' => [
            'device_name' => 'iPhone 15 Pro',
            'os' => 'iOS 17',
            'browser' => 'Safari',
        ],
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'data' => ['installation' => ['id', 'device_type']],
        ]);

    $this->assertDatabaseHas('installations', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
});

test('login with device info detects ios device type', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'ios@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'ios@example.com',
        'password' => 'password',
        'device_info' => [
            'device_name' => 'iPhone 15',
            'os' => 'iOS 17.2',
            'browser' => 'Safari',
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.installation.device_type', 'ios');
});

test('login with device info detects android device type', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'android@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'android@example.com',
        'password' => 'password',
        'device_info' => [
            'device_name' => 'Samsung Galaxy S24',
            'os' => 'Android 14',
            'browser' => 'Chrome',
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.installation.device_type', 'android');
});

test('login with device info detects web device type', function () {
    $app = App::factory()->create();
    AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'web@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'web@example.com',
        'password' => 'password',
        'device_info' => [
            'device_name' => 'Desktop',
            'os' => 'Windows 11',
            'browser' => 'Chrome',
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.installation.device_type', 'web');
});

test('login without device info does not create installation', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'nodevice@example.com',
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => $appUser->email,
        'password' => 'password',
    ]);

    $response->assertOk();

    expect(Installation::where('app_id', $app->id)->where('app_user_id', $appUser->id)->count())->toBe(0);
});

test('signup with device info creates an installation', function () {
    $app = App::factory()->create();

    $response = $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'Install User',
        'email' => 'install@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
        'device_info' => [
            'device_name' => 'Pixel 8',
            'os' => 'Android 14',
            'browser' => 'Chrome',
        ],
    ]);

    $response->assertCreated()
        ->assertJsonStructure([
            'data' => ['installation' => ['id', 'device_type']],
        ]);

    $appUser = AppUser::where('app_id', $app->id)->where('email', 'install@example.com')->first();

    $this->assertDatabaseHas('installations', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
});

test('repeated login with same device info upserts installation', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'upsert@example.com',
    ]);

    $deviceInfo = [
        'device_name' => 'TestDevice123',
        'os' => 'iOS 17',
        'browser' => 'Safari',
    ];

    $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => $appUser->email,
        'password' => 'password',
        'device_info' => $deviceInfo,
    ])->assertOk();

    $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => $appUser->email,
        'password' => 'password',
        'device_info' => $deviceInfo,
    ])->assertOk();

    $installationCount = Installation::where('app_id', $app->id)
        ->where('app_user_id', $appUser->id)
        ->where('device_token', 'TestDevice123')
        ->count();

    expect($installationCount)->toBe(1);
});

// ═══════════════════════════════════════════════════════════
// Logout with Installation Deletion
// ═══════════════════════════════════════════════════════════

test('logout can optionally delete installation', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'logout-install@example.com',
    ]);

    $loginResponse = $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => $appUser->email,
        'password' => 'password',
        'device_info' => [
            'device_name' => 'MyDevice',
            'os' => 'iOS 17',
            'browser' => 'Safari',
        ],
    ]);

    $sessionToken = $loginResponse->json('data.session_token');

    $this->assertDatabaseHas('installations', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'MyDevice',
    ]);

    $this->postJson("/api/apps/{$app->id}/auth/logout", [
        'delete_installation' => true,
    ], [
        'X-Mozia-Session-Token' => $sessionToken,
    ])->assertOk();

    $this->assertDatabaseMissing('installations', [
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'device_token' => 'MyDevice',
    ]);
});

// ═══════════════════════════════════════════════════════════
// ACLService (dashboard users — uses User model, not AppUser)
// ═══════════════════════════════════════════════════════════

test('ACLService: app owner always has permission', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $acl = app(ACLService::class);

    expect($acl->userCan($user, $app, 'anything'))->toBeTrue();
    expect($acl->isAppOwner($user, $app))->toBeTrue();
});

test('ACLService: user with permission returns true', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();
    $app->users()->attach($user->id, ['role' => 'viewer']);

    $acl = app(ACLService::class);

    expect($acl->userCan($user, $app, 'collections.read'))->toBeTrue();
});

test('ACLService: user without permission returns false', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();
    $app->users()->attach($user->id, ['role' => 'viewer']);

    $acl = app(ACLService::class);

    expect($acl->userCan($user, $app, 'collections.create'))->toBeFalse();
});

test('ACLService: user not belonging to app returns false', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();

    $acl = app(ACLService::class);

    expect($acl->userBelongsToApp($user, $app))->toBeFalse();
});

test('ACLService: super admin bypasses all checks', function () {
    $user = User::factory()->create(['is_super_admin' => true]);
    $app = App::factory()->create();

    $acl = app(ACLService::class);

    expect($acl->isSuperAdmin($user))->toBeTrue();
    expect($acl->userCan($user, $app, 'anything'))->toBeTrue();
    expect($acl->userBelongsToApp($user, $app))->toBeTrue();
});

test('ACLService: master app key can access any scope', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $masterKey = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $acl = app(ACLService::class);

    expect($acl->appKeyCan($masterKey, 'any.scope'))->toBeTrue();
    expect($acl->appKeyCan($masterKey, 'admin.only'))->toBeTrue();
});

test('ACLService: app key with specific scopes is restricted', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->create([
        'app_id' => $app->id,
        'key_type' => 'client_key',
        'scopes' => ['collections.read', 'records.read'],
    ]);

    $acl = app(ACLService::class);

    expect($acl->appKeyCan($key, 'collections.read'))->toBeTrue();
    expect($acl->appKeyCan($key, 'records.read'))->toBeTrue();
    expect($acl->appKeyCan($key, 'collections.create'))->toBeFalse();
});

test('ACLService: app key with null scopes allows all', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $key = AppKey::factory()->create([
        'app_id' => $app->id,
        'key_type' => 'client_key',
        'scopes' => null,
    ]);

    $acl = app(ACLService::class);

    expect($acl->appKeyCan($key, 'anything'))->toBeTrue();
});

// ═══════════════════════════════════════════════════════════
// Session Token Authentication
// ═══════════════════════════════════════════════════════════

test('session token is validated and activates session', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));
    $sessionService = app(AppSessionService::class);
    $session = $sessionService->create($app, $appUser, [], $rawToken);

    $validSession = $sessionService->validateToken($rawToken);

    expect($validSession)->not->toBeNull();
    expect($validSession->id)->toBe($session->id);
});

test('expired session token returns null', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));
    $sessionService = app(AppSessionService::class);
    $sessionService->create($app, $appUser, [
        'expires_at' => now()->subHour(),
    ], $rawToken);

    $result = $sessionService->validateToken($rawToken);

    expect($result)->toBeNull();
});

test('invalid session token returns null', function () {
    $sessionService = app(AppSessionService::class);
    $result = $sessionService->validateToken('mz_session_nonexistent_token');

    expect($result)->toBeNull();
});
