<?php

use App\Models\User;
use App\Providers\FortifyServiceProvider;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

/**
 * A11 — the dashboard password routes Fortify registers are throttled.
 *
 * POST /forgot-password, POST /reset-password and POST /user/confirm-password had no limit
 * at all. The first answers an unknown address differently from a registered one (an
 * operator-email oracle at any speed) and mails reset links; the second runs a bcrypt
 * token check for any registered address; the third lets anyone holding a session guess
 * the account password, which PUT settings/password already limits to 6 a minute. Each
 * now carries throttle:6,1 in its own bucket: per address for guests, per user once
 * signed in.
 */
function a11PostFrom(string $address, string $uri, array $body = [])
{
    return test()->withServerVariables(['REMOTE_ADDR' => $address])->postJson($uri, $body);
}

test('every throttled password route carries its own throttle', function (string $name): void {
    $route = Route::getRoutes()->getByName($name);

    expect($route)->not->toBeNull();

    $middleware = app('router')->gatherRouteMiddleware($route);

    expect($middleware)->toContain(ThrottleRequests::class.":6,1,{$name}");
})->with(FortifyServiceProvider::THROTTLED_PASSWORD_ROUTES);

test('forgot-password refuses the seventh request from one address within a minute', function (): void {
    foreach (range(1, 6) as $attempt) {
        expect(a11PostFrom('203.0.113.10', '/forgot-password', ['email' => "nobody{$attempt}@example.test"])->getStatusCode())
            ->not->toBe(429);
    }

    a11PostFrom('203.0.113.10', '/forgot-password', ['email' => 'nobody7@example.test'])->assertStatus(429);

    // Another address has its own budget.
    expect(a11PostFrom('203.0.113.11', '/forgot-password', ['email' => 'nobody8@example.test'])->getStatusCode())
        ->not->toBe(429);
});

test('reset-password refuses the seventh request from one address within a minute', function (): void {
    $user = User::factory()->create();
    $body = fn (int $i): array => [
        'token' => str_repeat('0', 63).$i,
        'email' => $user->email,
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ];

    foreach (range(1, 6) as $attempt) {
        expect(a11PostFrom('203.0.113.20', '/reset-password', $body($attempt))->getStatusCode())->not->toBe(429);
    }

    a11PostFrom('203.0.113.20', '/reset-password', $body(7))->assertStatus(429);
});

test('the password routes do not share one bucket', function (): void {
    foreach (range(1, 7) as $attempt) {
        a11PostFrom('203.0.113.30', '/forgot-password', ['email' => "spent{$attempt}@example.test"]);
    }

    a11PostFrom('203.0.113.30', '/forgot-password', ['email' => 'spent8@example.test'])->assertStatus(429);

    expect(a11PostFrom('203.0.113.30', '/reset-password', [
        'token' => str_repeat('0', 64),
        'email' => 'spent@example.test',
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ])->getStatusCode())->not->toBe(429);
});

test('confirm-password refuses the seventh guess for one user and leaves other users alone', function (): void {
    $victim = User::factory()->create();
    $other = User::factory()->create();

    foreach (range(1, 6) as $attempt) {
        $this->actingAs($victim)->postJson('/user/confirm-password', ['password' => "guess-{$attempt}"])
            ->assertUnprocessable();
    }

    $this->actingAs($victim)->postJson('/user/confirm-password', ['password' => 'password'])->assertStatus(429);

    // The limit is per user: someone else on the same address still confirms.
    $this->actingAs($other)->postJson('/user/confirm-password', ['password' => 'password'])
        ->assertStatus(201);
});

test('a correct password still confirms within the budget', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/user/confirm-password', ['password' => 'password'])->assertStatus(201);
});
