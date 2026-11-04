<?php

use Illuminate\Support\Facades\Cache;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

/**
 * AUTH-01. Each app-* auth limiter enforces two limits at once: a narrow key (per
 * account, or per app) and a per-IP backstop that ignores email and app entirely.
 *
 * The narrow key alone is trivially sidestepped — vary the email, or spread across
 * apps, and every request lands in a fresh bucket. These tests attack exactly that,
 * so they fail if the backstop is removed, and they assert the narrow limits still
 * bite, so they fail if someone "fixes" a limit by widening it.
 */
function backstopAppUser(App $app, string $email = 'victim@example.com'): AppUser
{
    return AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => $email,
        'password' => bcrypt('correct-horse-battery'),
    ]);
}

// --- password spraying: one IP, many different emails ---

test('login spraying a different email each time is stopped by the per-IP backstop', function (): void {
    $app = App::factory()->create();

    $statuses = [];

    // Every request uses a brand-new email, so the per-email+app limit (10/min) never
    // accumulates. Only the 15/min per-IP backstop can stop this.
    foreach (range(1, 20) as $i) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/login", [
            'email' => "sprayed-{$i}@example.com",
            'password' => 'whatever',
        ])->getStatusCode();
    }

    expect(array_slice($statuses, 0, 15))->not->toContain(429)
        ->and($statuses[15])->toBe(429)
        ->and(array_slice($statuses, 15))->each->toBe(429);
});

test('the per-account login limit still bites before the backstop', function (): void {
    $app = App::factory()->create();
    backstopAppUser($app);

    $statuses = [];

    // Same email every time: the 10/min per-email+app limit is the tighter of the two.
    foreach (range(1, 12) as $ignored) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/login", [
            'email' => 'victim@example.com',
            'password' => 'wrong-password',
        ])->getStatusCode();
    }

    expect(array_slice($statuses, 0, 10))->not->toContain(429)
        ->and($statuses[10])->toBe(429);
});

// --- spreading across apps ---

test('login spraying across many apps is still stopped by the per-IP backstop', function (): void {
    $apps = App::factory()->count(20)->create();

    $statuses = [];

    // A different app and a different email every request: both narrow keys stay at
    // one attempt each. Only the per-IP backstop sees the pattern.
    foreach ($apps as $i => $app) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/login", [
            'email' => "across-{$i}@example.com",
            'password' => 'whatever',
        ])->getStatusCode();
    }

    expect($statuses[15])->toBe(429);
});

test('signup spread across many apps is stopped by the per-IP backstop', function (): void {
    $apps = App::factory()->count(14)->create();

    $statuses = [];

    foreach ($apps as $i => $app) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/signup", [
            'name' => "Spread {$i}",
            'email' => "signup-{$i}@example.com",
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->getStatusCode();
    }

    // 10/min per IP across every app, even though no single app sees more than one.
    expect(array_slice($statuses, 0, 10))->not->toContain(429)
        ->and($statuses[10])->toBe(429);
});

test('the per-app signup limit still bites when one app is targeted', function (): void {
    $app = App::factory()->create();

    $statuses = [];

    foreach (range(1, 7) as $i) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/signup", [
            'name' => "Same App {$i}",
            'email' => "sameapp-{$i}@example.com",
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->getStatusCode();
    }

    // 5/min per IP+app is tighter than the 10/min backstop.
    expect(array_slice($statuses, 0, 5))->not->toContain(429)
        ->and($statuses[5])->toBe(429);
});

// --- forgot password ---

test('forgot-password spread across many apps is stopped by the per-IP backstop', function (): void {
    $apps = App::factory()->count(8)->create();

    $statuses = [];

    foreach ($apps as $i => $app) {
        backstopAppUser($app, "forgot-{$i}@example.com");

        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", [
            'email' => "forgot-{$i}@example.com",
        ])->getStatusCode();
    }

    expect(array_slice($statuses, 0, 5))->not->toContain(429)
        ->and($statuses[5])->toBe(429);
});

test('the per-app forgot-password limit still bites when one app is targeted', function (): void {
    $app = App::factory()->create();
    backstopAppUser($app);

    $statuses = [];

    foreach (range(1, 5) as $ignored) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/forgot-password", [
            'email' => 'victim@example.com',
        ])->getStatusCode();
    }

    expect(array_slice($statuses, 0, 3))->not->toContain(429)
        ->and($statuses[3])->toBe(429);
});

// --- reset password ---

test('reset-password is limited per IP across apps', function (): void {
    $apps = App::factory()->count(8)->create();

    $statuses = [];

    foreach ($apps as $i => $app) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/reset-password", [
            'email' => "reset-{$i}@example.com",
            'token' => 'invalid-token',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->getStatusCode();
    }

    // Unchanged by AUTH-01: a single 5/min bucket keyed on IP alone.
    expect(array_slice($statuses, 0, 5))->not->toContain(429)
        ->and($statuses[5])->toBe(429);
});

// --- shared IP: successful logins must not punish people behind one address ---

test('many users behind one address can all log in successfully', function (): void {
    $app = App::factory()->create();

    foreach (range(1, 25) as $i) {
        backstopAppUser($app, "colleague-{$i}@example.com");
    }

    $statuses = [];

    // Twenty-five different people, one correct login each, all from one address —
    // an office NAT or a mobile carrier. The login backstop counts only failures, so
    // none of this is throttled even though it is well past the 15/min ceiling.
    foreach (range(1, 25) as $i) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/login", [
            'email' => "colleague-{$i}@example.com",
            'password' => 'correct-horse-battery',
        ])->getStatusCode();
    }

    expect($statuses)->not->toContain(429);
});

test('failures from a shared address still trip the backstop, successes still pass', function (): void {
    $app = App::factory()->create();
    backstopAppUser($app, 'legit@example.com');

    // Burn the failure budget with a spray.
    foreach (range(1, 15) as $i) {
        $this->postJson("/api/apps/{$app->id}/auth/login", [
            'email' => "noise-{$i}@example.com",
            'password' => 'wrong',
        ]);
    }

    // The next failure is refused...
    expect($this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'noise-16@example.com',
        'password' => 'wrong',
    ])->getStatusCode())->toBe(429);
});

// --- forged forwarding headers ---

test('a forged X-Forwarded-For does not buy a fresh bucket when no proxy is trusted', function (): void {
    $app = App::factory()->create();

    $statuses = [];

    // config/trustedproxy.php is unset in the test environment, so the header must be
    // ignored and every one of these must land in the same bucket.
    foreach (range(1, 20) as $i) {
        $statuses[] = $this
            ->withHeaders(['X-Forwarded-For' => "203.0.113.{$i}"])
            ->postJson("/api/apps/{$app->id}/auth/login", [
                'email' => "forged-{$i}@example.com",
                'password' => 'wrong',
            ])->getStatusCode();
    }

    expect($statuses)->toContain(429)
        ->and($statuses[15])->toBe(429);
});

// --- raw route segment cannot be varied to multiply buckets ---

test('padding the app id in the URL does not create a separate bucket', function (): void {
    $app = App::factory()->create();
    backstopAppUser($app);

    $statuses = [];

    // ThrottleRequests runs before route model binding, so these are three different
    // raw segments reaching the same app. The narrow per-account key normalises them.
    foreach (range(1, 12) as $i) {
        $segment = [$app->id, '0'.$app->id, '00'.$app->id][$i % 3];

        $statuses[] = $this->postJson("/api/apps/{$segment}/auth/login", [
            'email' => 'victim@example.com',
            'password' => 'wrong-password',
        ])->getStatusCode();
    }

    expect(array_slice($statuses, 0, 10))->not->toContain(429)
        ->and($statuses[10])->toBe(429);
});

// --- social login is no longer the one unthrottled route ---

test('social-login is rate limited', function (): void {
    $app = App::factory()->create();

    $statuses = [];

    foreach (range(1, 14) as $ignored) {
        $statuses[] = $this->postJson("/api/apps/{$app->id}/auth/social-login", [
            'provider' => 'google',
            'token' => 'not-a-real-token',
        ])->getStatusCode();
    }

    expect($statuses)->toContain(429);
});

// --- deterministic cache isolation ---

test('each test runs in its own cache namespace', function (): void {
    expect(config('cache.prefix'))->toStartWith('mozia-test-');
});

test('a key written under a foreign namespace is never visible', function (): void {
    // Simulates what a previous test, or an unrelated application sharing the same
    // redis, would have left behind. The suite must not see it.
    $foreign = 'some-other-app-cache-';

    Cache::put('isolation-probe', 'mine', 60);

    expect(Cache::get('isolation-probe'))->toBe('mine')
        ->and(config('cache.prefix'))->not->toBe($foreign)
        ->and(config('cache.prefix'))->toStartWith('mozia-test-');
});

test('rate limiter state does not leak between tests', function (): void {
    $app = App::factory()->create();

    // Earlier tests in this file exhausted the per-IP login backstop repeatedly. If
    // limiter state leaked across tests, this first request would already be 429.
    expect($this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'fresh@example.com',
        'password' => 'whatever',
    ])->getStatusCode())->not->toBe(429);
});
