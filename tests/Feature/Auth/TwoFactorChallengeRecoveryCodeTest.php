<?php

use App\Http\Controllers\Auth\TwoFactorAuthenticatedSessionController;
use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController as FortifyController;
use Laravel\Fortify\RecoveryCode;
use Laravel\Sanctum\PersonalAccessToken;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\ForcedWriteFailure;

/*
 * The Dashboard's two-factor challenge (Fortify's POST /two-factor-challenge) spends a
 * recovery code through the same row-locked service as CLI login, and otherwise behaves
 * exactly as Fortify's: redirects, error bag and messages, the login.id challenge state,
 * the remember choice, events, and the TOTP path. Concurrency is covered by
 * RecoveryCodeRaceTest.
 */

const CHALLENGE_EMAIL = 'challenge-2fa@example.com';
const CHALLENGE_PASSWORD = 'challenge-password-1';

function challengeUser(): array
{
    $secret = app(Google2FA::class)->generateSecretKey();
    $codes = [RecoveryCode::generate(), RecoveryCode::generate(), RecoveryCode::generate()];

    $user = User::factory()->create(['email' => CHALLENGE_EMAIL, 'password' => CHALLENGE_PASSWORD]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode($codes)),
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$user, $secret, $codes];
}

/** The password step: Fortify stores login.id (and login.remember) and asks for the second factor. */
function passwordStep($test, bool $remember = false): void
{
    $test->post(route('login'), array_filter([
        'email' => CHALLENGE_EMAIL,
        'password' => CHALLENGE_PASSWORD,
        'remember' => $remember ? 'on' : null,
    ]))->assertRedirect(route('two-factor.login'));

    $test->assertGuest('web');
}

function storedCodes(User $user): array
{
    return $user->fresh()->recoveryCodes();
}

test('Fortify resolves its challenge controller to the one that spends codes under the lock', function () {
    expect(app(FortifyController::class))->toBeInstanceOf(TwoFactorAuthenticatedSessionController::class);
});

test('a recovery code signs in once, replacing exactly that code, with Fortify events and redirect', function () {
    [$user, , $codes] = challengeUser();
    passwordStep($this);
    Event::fake([RecoveryCodeReplaced::class, ValidTwoFactorAuthenticationCodeProvided::class, TwoFactorAuthenticationFailed::class]);

    $this->post(route('two-factor.login.store'), ['recovery_code' => $codes[1]])
        ->assertRedirect('/dashboard')
        ->assertSessionMissing('login.id')
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user, 'web');
    Event::assertDispatched(RecoveryCodeReplaced::class, fn ($event) => $event->code === $codes[1] && $event->user->is($user));
    Event::assertDispatchedTimes(RecoveryCodeReplaced::class, 1);
    Event::assertDispatchedTimes(ValidTwoFactorAuthenticationCodeProvided::class, 1);
    Event::assertNotDispatched(TwoFactorAuthenticationFailed::class);

    $stored = storedCodes($user);
    expect($stored)->toHaveCount(3)
        ->not->toContain($codes[1])
        ->toContain($codes[0])
        ->toContain($codes[2])
        ->and(PersonalAccessToken::count())->toBe(0);
});

test('the remember choice made at the password step is honoured', function (bool $remember) {
    [, , $codes] = challengeUser();
    passwordStep($this, $remember);

    $response = $this->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]])->assertRedirect('/dashboard');

    $recaller = Auth::guard('web')->getRecallerName();
    $remember ? $response->assertCookie($recaller) : $response->assertCookieMissing($recaller);
})->with(['remember' => true, 'do not remember' => false]);

test('an invalid recovery code is refused as Fortify refuses it and spends nothing', function () {
    [$user, , $codes] = challengeUser();
    passwordStep($this);
    Event::fake([RecoveryCodeReplaced::class, TwoFactorAuthenticationFailed::class]);

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'not-'.$codes[0]])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors(['recovery_code' => 'The provided two factor recovery code was invalid.'])
        ->assertSessionHas('login.id', $user->id);

    $this->assertGuest('web');
    Event::assertDispatchedTimes(TwoFactorAuthenticationFailed::class, 1);
    Event::assertNotDispatched(RecoveryCodeReplaced::class);
    expect(storedCodes($user))->toBe($codes);
});

test('a spent recovery code is refused on the next challenge', function () {
    [$user, , $codes] = challengeUser();
    passwordStep($this);
    $this->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]])->assertRedirect('/dashboard');

    $this->post(route('logout'));
    $this->assertGuest('web');
    passwordStep($this);

    $this->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors('recovery_code');

    $this->assertGuest('web');
    expect(storedCodes($user))->toHaveCount(3)->not->toContain($codes[0]);
});

test('JSON clients get Fortify JSON responses', function () {
    [, , $codes] = challengeUser();
    passwordStep($this);

    $this->postJson(route('two-factor.login.store'), ['recovery_code' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['recovery_code' => 'The provided two factor recovery code was invalid.']);

    $this->postJson(route('two-factor.login.store'), ['recovery_code' => $codes[2]])->assertNoContent();
    $this->assertAuthenticated('web');
});

test('the TOTP path is unchanged: a valid code signs in without touching recovery codes, a wrong one is refused', function () {
    [$user, $secret, $codes] = challengeUser();
    passwordStep($this);
    Event::fake([RecoveryCodeReplaced::class, TwoFactorAuthenticationFailed::class]);

    do {
        $wrong = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    } while (app(Google2FA::class)->verifyKey($secret, $wrong, 4));

    $this->post(route('two-factor.login.store'), ['code' => $wrong])
        ->assertRedirect(route('two-factor.login'))
        ->assertSessionHasErrors(['code' => 'The provided two factor authentication code was invalid.']);
    $this->assertGuest('web');

    // A wrong recovery code still falls through to the TOTP code, as in Fortify.
    $this->post(route('two-factor.login.store'), [
        'recovery_code' => 'wrong',
        'code' => app(Google2FA::class)->getCurrentOtp($secret),
    ])->assertRedirect('/dashboard')->assertSessionMissing('login.id');

    $this->assertAuthenticatedAs($user, 'web');
    Event::assertNotDispatched(RecoveryCodeReplaced::class);
    Event::assertDispatchedTimes(TwoFactorAuthenticationFailed::class, 1);
    expect(storedCodes($user))->toBe($codes);
});

test('without the challenge state the controller sends the user back to log in, as Fortify does', function () {
    challengeUser();

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'anything'])
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest('web');
});

/**
 * Make the database refuse to change the stored recovery codes: a real trigger on
 * PostgreSQL; on MySQL and MariaDB, where creating one would commit the test's
 * transaction, the same failure raised just before the write (ForcedWriteFailure).
 */
function refuseRecoveryCodeWrites(): ?ForcedWriteFailure
{
    if (app(DialectResolver::class)->for()->engine() !== Engine::Postgres) {
        return ForcedWriteFailure::on(
            DB::connection(),
            fn (string $sql): bool => str_starts_with($sql, 'update `users`') && str_contains($sql, '`two_factor_recovery_codes`'),
            'lm04: forced failure while spending a recovery code',
        );
    }

    DB::unprepared(<<<'SQL'
        create function lm04_refuse_codes() returns trigger language plpgsql as $$
        begin
            if new.two_factor_recovery_codes is distinct from old.two_factor_recovery_codes then
                raise exception 'lm04: forced failure while spending a recovery code';
            end if;
            return new;
        end $$;
        create trigger lm04_refuse_codes before update on users
        for each row execute function lm04_refuse_codes();
    SQL);

    return null;
}

function allowRecoveryCodeWrites(?ForcedWriteFailure $failure): void
{
    if ($failure !== null) {
        $failure->stop();

        return;
    }

    DB::unprepared('drop trigger lm04_refuse_codes on users; drop function lm04_refuse_codes();');
}

test('a database failure while spending a recovery code on the web leaves no partial state', function () {
    [$user, , $codes] = challengeUser();
    passwordStep($this);
    $failure = refuseRecoveryCodeWrites();

    $this->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]])->assertServerError();

    $this->assertGuest('web');
    expect(storedCodes($user))->toBe($codes)
        ->and(session()->has(Auth::guard('web')->getName()))->toBeFalse()
        ->and(session('login.id'))->toBe($user->id);

    // The code was not half-spent: once the database accepts writes it works, once.
    allowRecoveryCodeWrites($failure);
    $this->post(route('two-factor.login.store'), ['recovery_code' => $codes[0]])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user, 'web');
    expect(storedCodes($user))->not->toContain($codes[0])->toHaveCount(3);
});

test('a database failure while spending a recovery code on the CLI issues no token and no session', function () {
    [$user, , $codes] = challengeUser();
    $failure = refuseRecoveryCodeWrites();

    $this->postJson('/api/cli/token', [
        'email' => CHALLENGE_EMAIL, 'password' => CHALLENGE_PASSWORD, 'recovery_code' => $codes[0],
    ])->assertServerError();

    expect(PersonalAccessToken::count())->toBe(0)
        ->and(Auth::guard('web')->check())->toBeFalse()
        ->and(storedCodes($user))->toBe($codes);

    allowRecoveryCodeWrites($failure);
    $this->postJson('/api/cli/token', [
        'email' => CHALLENGE_EMAIL, 'password' => CHALLENGE_PASSWORD, 'recovery_code' => $codes[0],
    ])->assertOk();

    expect(PersonalAccessToken::count())->toBe(1)
        ->and(storedCodes($user))->not->toContain($codes[0])->toHaveCount(3);
});
