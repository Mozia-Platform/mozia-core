<?php

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\ForcedWriteFailure;

/*
 * A mozia-cli token minted before 2FA was confirmed was issued on the password alone.
 * Confirming 2FA (Fortify's POST /user/confirmed-two-factor-authentication) deletes the
 * user's mozia-cli tokens, and nothing else, in the confirmation's own transaction.
 */

const CONFIRM_EMAIL = 'confirm-2fa@example.com';
const CONFIRM_PASSWORD = 'confirm-password-1';

/** A user with a password-only CLI token, an integration token, and a neighbour's CLI token. */
function confirmationFixture($test): array
{
    $user = User::factory()->create(['email' => CONFIRM_EMAIL, 'password' => CONFIRM_PASSWORD]);
    $other = User::factory()->create();

    $cli = $test->postJson('/api/cli/token', ['email' => CONFIRM_EMAIL, 'password' => CONFIRM_PASSWORD])
        ->assertOk()->json('data.token');
    app('auth')->forgetGuards();

    $integration = $user->createToken('some-integration')->plainTextToken;
    $otherCli = $other->createToken('mozia-cli', ['*'], now()->addDay())->plainTextToken;

    return [$user, $cli, $integration, $otherCli];
}

/** Signed in with a recently confirmed password, as Fortify's 2FA routes require. */
function asConfirmingUser($test, User $user)
{
    return $test->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
}

function enableTwoFactor($test, User $user): string
{
    asConfirmingUser($test, $user)->postJson(route('two-factor.enable'))->assertOk();

    return decrypt($user->fresh()->two_factor_secret);
}

function confirmTotp(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

function bearerStatus($test, string $token): int
{
    app('auth')->forgetGuards();
    $test->flushSession();
    $status = $test->withToken($token)->getJson('/api/user')->status();
    app('auth')->forgetGuards();

    return $status;
}

function cliTokenIds(User $user): array
{
    return $user->tokens()->where('name', 'mozia-cli')->pluck('id')->all();
}

test('Fortify resolves the confirming action to the revoking one', function () {
    expect(app(FortifyConfirmTwoFactorAuthentication::class))->toBeInstanceOf(ConfirmTwoFactorAuthentication::class);
});

test('enabling 2FA (secret generated, not yet confirmed) keeps the cli token', function () {
    [$user, $cli] = confirmationFixture($this);

    enableTwoFactor($this, $user);

    expect($user->fresh()->two_factor_secret)->not->toBeNull()
        ->and($user->fresh()->two_factor_confirmed_at)->toBeNull()
        ->and(cliTokenIds($user))->toHaveCount(1)
        ->and(bearerStatus($this, $cli))->toBe(200);
});

test('a failed confirmation keeps the cli token and confirms nothing', function () {
    [$user, $cli] = confirmationFixture($this);
    $secret = enableTwoFactor($this, $user);

    do {
        $wrong = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    } while (app(Google2FA::class)->verifyKey($secret, $wrong, 4));

    asConfirmingUser($this, $user)->from(route('two-factor.show'))
        ->post(route('two-factor.confirm'), ['code' => $wrong])
        ->assertRedirect(route('two-factor.show'))
        ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code']);

    asConfirmingUser($this, $user)->postJson(route('two-factor.confirm'), ['code' => ''])
        ->assertUnprocessable();

    expect($user->fresh()->two_factor_confirmed_at)->toBeNull()
        ->and(cliTokenIds($user))->toHaveCount(1)
        ->and(bearerStatus($this, $cli))->toBe(200);
});

test('confirming 2FA revokes every cli token of that user and nothing else', function () {
    [$user, $cli, $integration, $otherCli] = confirmationFixture($this);
    // A second, older CLI token of the same user (e.g. from before one-token-per-user).
    $olderCli = $user->createToken('mozia-cli', ['*'], now()->addDays(5))->plainTextToken;
    $secret = enableTwoFactor($this, $user);
    $before = $user->fresh();
    Event::fake([TwoFactorAuthenticationConfirmed::class]);

    asConfirmingUser($this, $user)->from(route('two-factor.show'))
        ->post(route('two-factor.confirm'), ['code' => confirmTotp($secret)])
        ->assertRedirect(route('two-factor.show'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'two-factor-authentication-confirmed');

    Event::assertDispatchedTimes(TwoFactorAuthenticationConfirmed::class, 1);

    $after = $user->fresh();
    expect($after->two_factor_confirmed_at)->not->toBeNull()
        ->and($after->hasEnabledTwoFactorAuthentication())->toBeTrue()
        // Password, secret and recovery codes are untouched.
        ->and($after->password)->toBe($before->password)
        ->and($after->two_factor_secret)->toBe($before->two_factor_secret)
        ->and($after->two_factor_recovery_codes)->toBe($before->two_factor_recovery_codes)
        ->and(cliTokenIds($user))->toBe([])
        ->and($user->tokens()->where('name', 'some-integration')->count())->toBe(1);

    // The session that confirmed stays signed in.
    $this->assertAuthenticatedAs($user, 'web');

    expect(bearerStatus($this, $cli))->toBe(401)
        ->and(bearerStatus($this, $olderCli))->toBe(401)
        ->and(bearerStatus($this, $integration))->toBe(200)
        ->and(bearerStatus($this, $otherCli))->toBe(200);
});

test('after confirmation the password alone gets TWO_FACTOR_REQUIRED and a TOTP login works', function () {
    [$user] = confirmationFixture($this);
    $secret = enableTwoFactor($this, $user);
    asConfirmingUser($this, $user)->postJson(route('two-factor.confirm'), ['code' => confirmTotp($secret)])->assertOk();
    app('auth')->forgetGuards();
    $this->flushSession();
    Cache::flush(); // Fortify's TOTP replay cache: the confirmation used the current code.

    $this->postJson('/api/cli/token', ['email' => CONFIRM_EMAIL, 'password' => CONFIRM_PASSWORD])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'TWO_FACTOR_REQUIRED');
    expect(cliTokenIds($user))->toBe([]);

    $token = $this->postJson('/api/cli/token', [
        'email' => CONFIRM_EMAIL, 'password' => CONFIRM_PASSWORD, 'code' => confirmTotp($secret),
    ])->assertOk()->json('data.token');

    expect(bearerStatus($this, $token))->toBe(200);
});

test('confirming again on an already confirmed account is harmless and keeps its 2FA cli token', function () {
    [$user] = confirmationFixture($this);
    $secret = enableTwoFactor($this, $user);
    asConfirmingUser($this, $user)->postJson(route('two-factor.confirm'), ['code' => confirmTotp($secret)])->assertOk();
    app('auth')->forgetGuards();
    $this->flushSession();
    Cache::flush();

    // A CLI token issued with the second factor, after confirmation.
    $token = $this->postJson('/api/cli/token', [
        'email' => CONFIRM_EMAIL, 'password' => CONFIRM_PASSWORD, 'code' => confirmTotp($secret),
    ])->assertOk()->json('data.token');
    app('auth')->forgetGuards();
    Cache::flush();

    asConfirmingUser($this, $user)->postJson(route('two-factor.confirm'), ['code' => confirmTotp($secret)])->assertOk();

    expect($user->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and(cliTokenIds($user))->toHaveCount(1)
        ->and(bearerStatus($this, $token))->toBe(200);
});

test('a database failure during confirmation rolls back both the confirmation and the revocation', function () {
    [$user, $cli] = confirmationFixture($this);
    $secret = enableTwoFactor($this, $user);
    $postgres = app(DialectResolver::class)->for()->engine() === Engine::Postgres;

    // A database error at the revocation step, after confirmed_at was written: a real
    // trigger on PostgreSQL; on MySQL and MariaDB, where creating one would commit the
    // test's transaction, the same failure raised just before the delete.
    $failure = $postgres ? null : ForcedWriteFailure::on(
        DB::connection(),
        fn (string $sql): bool => str_starts_with($sql, 'delete from `personal_access_tokens`'),
        'lm04: forced failure while revoking',
    );

    if ($postgres) {
        DB::unprepared(<<<'SQL'
            create function lm04_refuse_delete() returns trigger language plpgsql as $$
            begin raise exception 'lm04: forced failure while revoking'; end $$;
            create trigger lm04_refuse_delete before delete on personal_access_tokens
            for each row execute function lm04_refuse_delete();
        SQL);
    }

    asConfirmingUser($this, $user)->postJson(route('two-factor.confirm'), ['code' => confirmTotp($secret)])
        ->assertServerError();

    expect($user->fresh()->two_factor_confirmed_at)->toBeNull()
        ->and(cliTokenIds($user))->toHaveCount(1);

    if ($postgres) {
        DB::unprepared('drop trigger lm04_refuse_delete on personal_access_tokens; drop function lm04_refuse_delete();');
    } else {
        $failure->stop();
    }
    Cache::flush();

    // Nothing was half-done: the same confirmation now succeeds and revokes.
    asConfirmingUser($this, $user)->postJson(route('two-factor.confirm'), ['code' => confirmTotp($secret)])->assertOk();

    expect($user->fresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and(cliTokenIds($user))->toBe([])
        ->and(bearerStatus($this, $cli))->toBe(401);
});
