<?php

/*
 * Lifecycle Hooks §7/§9 Dashboard page: the Inertia management page is gated by the App policy for
 * dashboard (session) principals (not merely hidden in the UI), serves only safeMetadata() with its
 * per-ability `can` flags, and never puts the signing secret into a page prop or anywhere in the
 * rendered payload. Mirrors the Webhooks SecretRedactionTest page assertions.
 */

use App\Enums\Permission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\LifecycleHooks\Support\LifecycleApiSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::boot());

it('renders the page with per-ability can flags and safe hook metadata', function () {
    [$owner, $app] = S::ownedApp();
    $secret = 'deadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeefdeadbeef0';
    $hook = S::hook($app, ['url' => 'https://example.com/hook', 'event' => 'beforeCreate'], $secret);

    $this->withoutVite()->actingAs($owner)->get("/apps/{$app->id}/lifecycle-hooks")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/lifecycle-hooks/index')
            ->where('can.manage', true)
            ->where('can.read', true)
            ->has('hooks.0', fn (AssertableInertia $row) => $row
                ->where('id', $hook->id)
                ->where('event', 'beforeCreate')
                ->hasAll(['url', 'phase', 'active', 'priority', 'secret_version'])
                ->missing('signing_secret')
                ->etc()));
});

it('never puts the signing secret anywhere in the page payload', function () {
    [$owner, $app] = S::ownedApp();
    $secret = 'cafebabecafebabecafebabecafebabecafebabecafebabecafebabecafebabe';
    S::hook($app, [], $secret);

    $page = $this->withoutVite()->actingAs($owner)->get("/apps/{$app->id}/lifecycle-hooks");

    expect(str_contains($page->getContent(), $secret))->toBeFalse()
        ->and(str_contains($page->getContent(), 'signing_secret'))->toBeFalse();
});

it('forbids a dashboard member without lifecycle_hooks.read from the page', function () {
    [, $app] = S::ownedApp();
    $member = S::member($app, []); // no permissions at all

    $this->actingAs($member)->get("/apps/{$app->id}/lifecycle-hooks")->assertForbidden();
});

it('shows a read-only member the page with manage disabled', function () {
    [, $app] = S::ownedApp();
    $member = S::member($app, [Permission::LifecycleHooksRead]); // read, not manage

    $this->withoutVite()->actingAs($member)->get("/apps/{$app->id}/lifecycle-hooks")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/lifecycle-hooks/index')
            ->where('can.read', true)
            ->where('can.manage', false));
});

it('does not render another app\'s hooks (tenant isolation)', function () {
    [$owner, $app] = S::ownedApp();
    [, $other] = S::ownedApp();
    S::hook($other, ['url' => 'https://other.example.com/hook']);

    $this->withoutVite()->actingAs($owner)->get("/apps/{$app->id}/lifecycle-hooks")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('apps/lifecycle-hooks/index')
            ->where('hooks', []));
});
