<?php

use App\Models\User;
use Modules\Apps\app\Models\App;

/*
|--------------------------------------------------------------------------
| Dashboard Authentication & Multi-App Access Tests
|--------------------------------------------------------------------------
|
| Tests for dashboard login/logout, multi-app access, role-based ACL,
| Inertia shared data, and app-centric navigation.
|
*/

// ═══════════════════════════════════════════════════════════
// Dashboard Login / Logout
// ═══════════════════════════════════════════════════════════

test('guest is redirected to login page', function () {
    $response = $this->get('/dashboard');

    $response->assertRedirect('/login');
});

test('authenticated user can access dashboard', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk();
});

test('authenticated user sees dashboard with Inertia component', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page->component('dashboard'));
});

// ═══════════════════════════════════════════════════════════
// Inertia Shared Data - userApps
// ═══════════════════════════════════════════════════════════

test('dashboard shares userApps in Inertia props', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('userApps', 1)
            ->where('userApps.0.id', $app->id)
            ->where('userApps.0.name', $app->name)
            ->where('userApps.0.slug', $app->slug)
        );
});

test('dashboard shares apps where user is a member', function () {
    $user = User::factory()->create();
    $ownedApp = App::factory()->create(['owner_id' => $user->id]);
    $memberApp = App::factory()->create();
    $memberApp->users()->attach($user->id, ['role' => 'editor']);

    // App the user is NOT a member of
    App::factory()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('userApps', 2)
        );
});

test('dashboard shares currentAppId when viewing an app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get("/apps/{$app->id}");

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('currentAppId', $app->id)
        );
});

test('dashboard currentAppId is null on non-app pages', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get('/dashboard');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('currentAppId', null)
        );
});

// ═══════════════════════════════════════════════════════════
// Multi-App Dashboard Access
// ═══════════════════════════════════════════════════════════

test('owner can access their app dashboard page', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get("/apps/{$app->id}");

    $response->assertOk();
});

test('member can access an app they belong to', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();
    $app->users()->attach($user->id, ['role' => 'viewer']);

    $response = $this->actingAs($user)->get("/apps/{$app->id}");

    $response->assertOk();
});

test('non-member cannot access an app', function () {
    $user = User::factory()->create();
    $app = App::factory()->create();

    $response = $this->actingAs($user)->get("/apps/{$app->id}");

    $response->assertForbidden();
});

test('super admin can access any app', function () {
    $superAdmin = User::factory()->create(['is_super_admin' => true]);
    $app = App::factory()->create();

    $response = $this->actingAs($superAdmin)->get("/apps/{$app->id}");

    $response->assertOk();
});

// ═══════════════════════════════════════════════════════════
// App Pages Access (Collections, Files, Analytics, Roles, Settings)
// ═══════════════════════════════════════════════════════════

test('owner can access app settings page', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get("/apps/{$app->id}/settings");

    $response->assertOk();
});

test('owner can access app roles page', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get("/apps/{$app->id}/roles");

    $response->assertOk();
});

test('viewer cannot access app roles page', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $response = $this->actingAs($viewer)->get("/apps/{$app->id}/roles");

    $response->assertForbidden();
});

// ═══════════════════════════════════════════════════════════
// Apps Index Page
// ═══════════════════════════════════════════════════════════

test('authenticated user can access apps index page', function () {
    $user = User::factory()->create();
    App::factory()->count(3)->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user)->get('/apps');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/index')
            ->has('apps.data', 3)
        );
});

test('apps index only shows apps the user has access to', function () {
    $user = User::factory()->create();
    App::factory()->count(2)->create(['owner_id' => $user->id]);
    App::factory()->count(3)->create(); // Other users' apps

    $response = $this->actingAs($user)->get('/apps');

    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('apps.data', 2)
        );
});

// ═══════════════════════════════════════════════════════════
// Per-App Auth Pages (Public)
// ═══════════════════════════════════════════════════════════

test('per-app login page is accessible without auth', function () {
    $app = App::factory()->create();

    $response = $this->get("/apps/{$app->id}/auth/login");

    $response->assertOk();
});

test('per-app signup page is accessible without auth', function () {
    $app = App::factory()->create();

    $response = $this->get("/apps/{$app->id}/auth/signup");

    $response->assertOk();
});

// ═══════════════════════════════════════════════════════════
// API Auth for Dashboard Users
// ═══════════════════════════════════════════════════════════

test('dashboard user can list apps via API with sanctum', function () {
    $user = User::factory()->create();
    App::factory()->count(2)->create(['owner_id' => $user->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson('/api/apps');

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data');
});

test('unauthenticated user cannot access API', function () {
    $response = $this->getJson('/api/apps');

    $response->assertUnauthorized();
});
