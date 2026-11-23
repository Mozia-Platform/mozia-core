<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * Lifetime of mozia-cli tokens: a finite expiry from MOZIA_CLI_TOKEN_TTL_DAYS, refusal once
 * expired, no effect on other Sanctum tokens (sanctum.expiration stays null), and
 * revocation when the password changes.
 */

function mintCliToken($test, string $email = 'life@example.com', string $password = 'secret123'): string
{
    $token = $test->postJson('/api/cli/token', ['email' => $email, 'password' => $password])
        ->assertOk()
        ->json('data.token');

    app('auth')->forgetGuards();

    return $token;
}

test('a cli token expires after the configured number of days and is then refused', function () {
    $this->freezeSecond();
    config()->set('mozia.cli_token_ttl_days', '7');
    User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);

    $response = $this->postJson('/api/cli/token', ['email' => 'life@example.com', 'password' => 'secret123'])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_at', now()->addDays(7)->utc()->format('Y-m-d\TH:i:s\Z'));
    $token = $response->json('data.token');
    app('auth')->forgetGuards();

    $this->travelTo(now()->addDays(7)->subSecond());
    $this->withToken($token)->getJson('/api/apps')->assertOk();
    app('auth')->forgetGuards();

    $this->travel(2)->seconds();
    $this->withToken($token)->getJson('/api/apps')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
    app('auth')->forgetGuards();

    // An expired token cannot revoke itself either; it is already dead.
    $this->withToken($token)->deleteJson('/api/cli/token')->assertUnauthorized();
});

test('an unknown or malformed bearer token is refused with 401', function () {
    $user = User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);
    $token = mintCliToken($this);
    [$id] = explode('|', $token);

    foreach (["{$id}|".str_repeat('x', 48), '999999|'.str_repeat('a', 48), 'not-a-token', ''] as $bad) {
        $this->withToken($bad)->getJson('/api/apps')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
        app('auth')->forgetGuards();
    }

    expect($user->tokens()->count())->toBe(1);
});

test('the default lifetime is 30 days', function () {
    $this->freezeSecond();
    User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);

    mintCliToken($this);

    expect(PersonalAccessToken::sole()->expires_at->equalTo(now()->addDays(30)))->toBeTrue();
});

test('an invalid lifetime refuses cli login instead of minting a token', function (mixed $ttl) {
    config()->set('mozia.cli_token_ttl_days', $ttl);
    User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);

    $this->postJson('/api/cli/token', ['email' => 'life@example.com', 'password' => 'secret123'])
        ->assertStatus(503)
        ->assertJsonPath('code', 'SERVICE_UNAVAILABLE');

    expect(PersonalAccessToken::count())->toBe(0);
})->with([0, -5, '0', 'abc', '1.5', '']);

test('other sanctum tokens keep no expiry and stay valid', function () {
    expect(config('sanctum.expiration'))->toBeNull();

    $user = User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);
    $integration = $user->createToken('some-integration')->plainTextToken;
    mintCliToken($this);

    expect($user->tokens()->where('name', 'some-integration')->sole()->expires_at)->toBeNull();

    $this->travel(400)->days();

    $this->withToken($integration)->getJson('/api/apps')->assertOk();
    expect($user->tokens()->where('name', 'some-integration')->count())->toBe(1);
});

test('a new cli login still replaces the earlier cli token and leaves other tokens', function () {
    $user = User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);
    $user->createToken('some-integration');
    $first = mintCliToken($this);
    $second = mintCliToken($this);

    expect($user->tokens()->where('name', 'mozia-cli')->count())->toBe(1)
        ->and($user->tokens()->where('name', 'some-integration')->count())->toBe(1);

    $this->withToken($first)->getJson('/api/apps')->assertUnauthorized();
    app('auth')->forgetGuards();
    $this->withToken($second)->getJson('/api/apps')->assertOk();
});

test('changing the password in settings revokes the user cli tokens and nothing else', function () {
    $user = User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);
    $other = User::factory()->create();
    $otherCli = $other->createToken('mozia-cli', ['*'], now()->addDay());
    $integration = $user->createToken('some-integration')->plainTextToken;
    $cli = mintCliToken($this);

    $this->actingAs($user)
        ->from(route('user-password.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'secret123',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
        ->assertSessionHasNoErrors();

    expect($user->tokens()->where('name', 'mozia-cli')->count())->toBe(0)
        ->and($user->tokens()->where('name', 'some-integration')->count())->toBe(1)
        ->and(PersonalAccessToken::find($otherCli->accessToken->id))->not->toBeNull();

    app('auth')->forgetGuards();
    $this->flushSession();
    $this->withToken($cli)->getJson('/api/apps')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    app('auth')->forgetGuards();
    $this->withToken($integration)->getJson('/api/apps')->assertOk();
});

test('resetting a forgotten password revokes the user cli tokens', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);
    $user->createToken('some-integration');
    $cli = mintCliToken($this);

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();

        return true;
    });

    expect($user->tokens()->where('name', 'mozia-cli')->count())->toBe(0)
        ->and($user->tokens()->where('name', 'some-integration')->count())->toBe(1);

    app('auth')->forgetGuards();
    $this->withToken($cli)->getJson('/api/apps')->assertUnauthorized();
});

test('a failed password change or reset keeps the cli token', function () {
    $user = User::factory()->create(['email' => 'life@example.com', 'password' => 'secret123']);
    mintCliToken($this);

    $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'new-password-123',
        'password_confirmation' => 'new-password-123',
    ])->assertSessionHasErrors('email');

    $this->actingAs($user)
        ->from(route('user-password.edit'))
        ->put(route('user-password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
        ->assertSessionHasErrors('current_password');

    expect($user->tokens()->where('name', 'mozia-cli')->count())->toBe(1);
});
