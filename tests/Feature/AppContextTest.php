<?php

use App\Enums\AppKeyType;
use App\Models\User;
use App\Support\AppContext;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppSessionService;
use Modules\Collections\app\Models\Collection;

test('app context is resolved for session-authenticated user', function () {
    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $sessionService = app(AppSessionService::class);
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));
    $sessionService->create($app, $appUser, ['ip_address' => '127.0.0.1'], $rawToken);

    $response = $this->withHeaders([
        'X-Mozia-Session-Token' => $rawToken,
        'Accept' => 'application/json',
    ])->getJson("/api/apps/{$app->id}/auth/me");

    $response->assertOk();
    expect($response->json('success'))->toBeTrue();
});

test('app context is resolved for api key authentication', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $rawKey = 'mz_test_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $app->id,
        'key_value' => $rawKey,
        'key_hash' => AppKey::hashKeyValue($rawKey),
        'key_type' => AppKeyType::MasterKey,
        'is_revoked' => false,
    ]);

    $response = $this->withHeaders([
        'X-Mozia-Api-Key' => $rawKey,
        'Accept' => 'application/json',
    ])->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertOk();
});

test('app context is resolved for sanctum dashboard user', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $response->assertOk();
});

test('AppContext::fromRequest returns null without middleware', function () {
    $request = new \Illuminate\Http\Request;

    expect(AppContext::fromRequest($request))->toBeNull();
});

test('AppContext correctly identifies principal type', function () {
    $app = App::factory()->create();
    $principal = new \App\Support\PrincipalDTO(
        type: 'app_user',
        appId: $app->id,
        appUserId: 42,
    );

    $context = new AppContext(app: $app, principal: $principal);

    expect($context->isAppUser())->toBeTrue();
    expect($context->isKey())->toBeFalse();
    expect($context->isDashboardUser())->toBeFalse();
    expect($context->appUserId())->toBe(42);
    expect($context->appId())->toBe($app->id);
});

test('AppContext identifies master key', function () {
    $app = App::factory()->create();
    $appKey = AppKey::factory()->create([
        'app_id' => $app->id,
        'key_type' => AppKeyType::MasterKey,
    ]);
    $principal = new \App\Support\PrincipalDTO(
        type: 'key',
        appId: $app->id,
        appKey: $appKey,
        isMasterKey: true,
    );

    $context = new AppContext(app: $app, principal: $principal, appKey: $appKey);

    expect($context->isMasterKey())->toBeTrue();
    expect($context->isKey())->toBeTrue();
});
