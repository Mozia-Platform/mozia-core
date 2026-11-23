<?php

use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\RecoveryCode;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;

/*
 * POST /api/cli/token for a Dashboard account with confirmed Fortify 2FA.
 *
 * A CLI token carries the account's full API power, so it must not be obtainable with
 * the password alone when the Dashboard itself asks for a second factor.
 */

const CLI_2FA_EMAIL = 'cli-2fa@example.com';
const CLI_2FA_PASSWORD = 'secret-password-1';

function cliTwoFactorUser(array $recoveryCodes = []): array
{
    $secret = app(Google2FA::class)->generateSecretKey();
    $codes = $recoveryCodes ?: [RecoveryCode::generate(), RecoveryCode::generate()];

    $user = User::factory()->create(['email' => CLI_2FA_EMAIL, 'password' => CLI_2FA_PASSWORD]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode($codes)),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user, $secret, $codes];
}

function currentTotp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/** A six-digit code that is not valid for the secret in any accepted window. */
function wrongTotp(string $secret): string
{
    $engine = app(Google2FA::class);

    do {
        $candidate = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    } while ($engine->verifyKey($secret, $candidate, 4));

    return $candidate;
}

/** No token was written and no web guard / session login happened. */
function assertNothingIssued($test, int $tokensBefore = 0): void
{
    $guard = app('auth')->guard('web');

    expect(PersonalAccessToken::count())->toBe($tokensBefore)
        ->and($guard->check())->toBeFalse()
        ->and(session()->has($guard->getName()))->toBeFalse();
}

function cliLogin($test, array $extra = [], array $server = []): TestResponse
{
    return $test->withServerVariables($server)->postJson('/api/cli/token', [
        'email' => CLI_2FA_EMAIL,
        'password' => CLI_2FA_PASSWORD,
        ...$extra,
    ]);
}

test('the password alone does not mint a cli token for an account with confirmed 2FA', function () {
    cliTwoFactorUser();

    cliLogin($this)
        ->assertUnauthorized()
        ->assertExactJson([
            'success' => false,
            'code' => 'TWO_FACTOR_REQUIRED',
            'message' => 'Two-factor authentication code required.',
        ]);

    assertNothingIssued($this);
});

test('a first-party (stateful) request is not signed into the dashboard session either', function () {
    cliTwoFactorUser();

    cliLogin($this, [], ['HTTP_REFERER' => 'http://localhost/dashboard', 'HTTP_ORIGIN' => 'http://localhost'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');

    assertNothingIssued($this);
});

test('the password and a valid TOTP code mint an expiring cli token', function () {
    $this->freezeSecond();
    [$user, $secret] = cliTwoFactorUser();

    $response = cliLogin($this, ['code' => currentTotp($secret)]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_at', now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'))
        ->assertJsonPath('data.user.email', CLI_2FA_EMAIL);

    $token = PersonalAccessToken::sole();
    expect($token->name)->toBe('mozia-cli')
        ->and($token->tokenable_id)->toBe($user->id)
        ->and($token->expires_at->equalTo(now()->addDays(30)))->toBeTrue()
        ->and($this->app['auth']->guard('web')->check())->toBeFalse();

    $this->app['auth']->forgetGuards();
    $this->withToken($response->json('data.token'))->getJson('/api/apps')->assertOk();
});

test('a wrong TOTP code is refused with errors.code and issues nothing', function () {
    [, $secret] = cliTwoFactorUser();

    cliLogin($this, ['code' => wrongTotp($secret)])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(['code'])
        ->assertJsonMissingValidationErrors(['email', 'recovery_code']);

    assertNothingIssued($this);
});

test('a TOTP code is accepted once (Fortify replay protection)', function () {
    [, $secret] = cliTwoFactorUser();
    $code = currentTotp($secret);

    cliLogin($this, ['code' => $code])->assertOk();
    $this->app['auth']->forgetGuards();

    cliLogin($this, ['code' => $code])->assertUnprocessable()->assertJsonValidationErrors(['code']);

    expect(PersonalAccessToken::count())->toBe(1);
});

test('a wrong password on a 2FA account is refused as before, without revealing 2FA', function () {
    [, $secret] = cliTwoFactorUser();

    $this->postJson('/api/cli/token', [
        'email' => CLI_2FA_EMAIL,
        'password' => 'not-the-password',
        'code' => currentTotp($secret),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email'])
        ->assertJsonMissingValidationErrors(['code']);

    assertNothingIssued($this);
});

test('a recovery code mints a token once and is then spent', function () {
    [$user, , $codes] = cliTwoFactorUser();

    cliLogin($this, ['recovery_code' => $codes[0]])
        ->assertOk()
        ->assertJsonPath('data.token_type', 'Bearer');

    $remaining = $user->fresh()->recoveryCodes();
    expect($remaining)->not->toContain($codes[0])
        ->toContain($codes[1])
        ->toHaveCount(2);

    $this->app['auth']->forgetGuards();
    $tokens = PersonalAccessToken::count();

    cliLogin($this, ['recovery_code' => $codes[0]])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(['recovery_code']);

    assertNothingIssued($this, $tokens);
    expect($user->fresh()->recoveryCodes())->toBe($remaining);
});

test('an unknown recovery code is refused with errors.recovery_code', function () {
    [$user, , $codes] = cliTwoFactorUser();

    cliLogin($this, ['recovery_code' => 'aaaaaaaaaa-bbbbbbbbbb'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['recovery_code']);

    assertNothingIssued($this);
    expect($user->fresh()->recoveryCodes())->toBe($codes);
});

test('a recovery code is refused, not an error, when the account has none stored', function () {
    [$user] = cliTwoFactorUser();
    $user->forceFill(['two_factor_recovery_codes' => null])->save();

    cliLogin($this, ['recovery_code' => 'aaaaaaaaaa-bbbbbbbbbb'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['recovery_code']);

    assertNothingIssued($this);
});

test('a code and a recovery code together are refused', function () {
    [, $secret, $codes] = cliTwoFactorUser();

    cliLogin($this, ['code' => currentTotp($secret), 'recovery_code' => $codes[0]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code']);

    assertNothingIssued($this);
});

test('an account without confirmed 2FA logs in with the password as before, a code is ignored', function () {
    User::factory()->create(['email' => 'plain@example.com', 'password' => 'secret123']);

    // Enabled but never confirmed: Fortify does not challenge it, nor does the CLI.
    User::factory()->create(['email' => 'unconfirmed@example.com', 'password' => 'secret123'])
        ->forceFill(['two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'), 'two_factor_confirmed_at' => null])->save();

    foreach (['plain@example.com', 'unconfirmed@example.com'] as $email) {
        $this->postJson('/api/cli/token', ['email' => $email, 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('data.user.email', $email);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/cli/token', ['email' => $email, 'password' => 'secret123', 'code' => '000000'])
            ->assertOk();
        $this->app['auth']->forgetGuards();
    }

    // Each login replaced that user's earlier CLI token.
    expect(PersonalAccessToken::count())->toBe(2)
        ->and($this->app['auth']->guard('web')->check())->toBeFalse();
});

test('five wrong second factors lock the account out of CLI login for a minute, from any address', function () {
    [, $secret, $codes] = cliTwoFactorUser();

    foreach (range(1, 5) as $attempt) {
        // A fresh address each time: the per-address limit alone would never trip.
        cliLogin($this, ['code' => wrongTotp($secret)], ['REMOTE_ADDR' => "203.0.113.{$attempt}"])
            ->assertUnprocessable();
    }

    $response = cliLogin($this, ['recovery_code' => $codes[0]], ['REMOTE_ADDR' => '203.0.113.99']);

    $response->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'RATE_LIMIT')
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '0');
    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

    assertNothingIssued($this);
    expect(User::where('email', CLI_2FA_EMAIL)->sole()->recoveryCodes())->toBe($codes);

    $this->travel(61)->seconds();

    cliLogin($this, ['recovery_code' => $codes[0]], ['REMOTE_ADDR' => '203.0.113.100'])->assertOk();
});

test('wrong passwords do not use up the account second-factor budget', function () {
    [, $secret] = cliTwoFactorUser();

    foreach (range(1, 8) as $attempt) {
        $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$attempt}"])
            ->postJson('/api/cli/token', ['email' => CLI_2FA_EMAIL, 'password' => 'wrong', 'code' => '123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    cliLogin($this, ['code' => currentTotp($secret)], ['REMOTE_ADDR' => '198.51.100.200'])->assertOk();
});

test('no password, code, recovery code or token reaches the logs', function () {
    config()->set('logging.default', 'stack');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });

    [, $secret, $codes] = cliTwoFactorUser();
    $wrongCode = wrongTotp($secret);
    $goodCode = currentTotp($secret);

    // Distinct addresses keep the per-address limit (5/min) out of the way.
    cliLogin($this, [], ['REMOTE_ADDR' => '192.0.2.1'])->assertUnauthorized();
    cliLogin($this, ['code' => $wrongCode], ['REMOTE_ADDR' => '192.0.2.2'])->assertUnprocessable();
    cliLogin($this, ['recovery_code' => 'zzzzzzzzzz-yyyyyyyyyy'], ['REMOTE_ADDR' => '192.0.2.3'])->assertUnprocessable();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.4'])
        ->postJson('/api/cli/token', ['email' => CLI_2FA_EMAIL, 'password' => 'wrong-'.CLI_2FA_PASSWORD])->assertUnprocessable();
    $token = cliLogin($this, ['code' => $goodCode], ['REMOTE_ADDR' => '192.0.2.5'])->assertOk()->json('data.token');
    $this->app['auth']->forgetGuards();
    $recoveryToken = cliLogin($this, ['recovery_code' => $codes[1]], ['REMOTE_ADDR' => '192.0.2.6'])->assertOk()->json('data.token');

    // The misconfiguration path is the one that does log; it must log only the setting.
    config()->set('mozia.cli_token_ttl_days', 0);
    cliLogin($this, ['code' => $goodCode], ['REMOTE_ADDR' => '192.0.2.7'])->assertStatus(503);

    expect($logged)->not->toBeEmpty();
    $haystack = implode("\n", $logged);
    $secrets = [
        'password' => CLI_2FA_PASSWORD, 'totp secret' => $secret, 'wrong code' => $wrongCode,
        'valid code' => $goodCode, 'recovery code 1' => $codes[0], 'recovery code 2' => $codes[1],
        'unknown recovery code' => 'zzzzzzzzzz-yyyyyyyyyy', 'token' => $token,
        'token secret part' => explode('|', $token)[1], 'recovery-login token' => $recoveryToken,
    ];
    foreach ($secrets as $what => $value) {
        expect(str_contains($haystack, $value))->toBeFalse("the {$what} appeared in the log");
    }
});
