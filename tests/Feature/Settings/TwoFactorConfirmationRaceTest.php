<?php

use Illuminate\Support\Facades\DB;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TwoFactorRace;

/*
 * A CLI login on the password alone, running at the same moment as the confirmation of
 * 2FA, must not leave a password-only CLI token valid once 2FA is confirmed. Real
 * processes with their own PostgreSQL connections; the interleaving is forced
 * (Tests\Support\TwoFactorRace).
 */

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Row-lock concurrency is qualified on PostgreSQL.');
    }

    $this->race = new TwoFactorRace;
    $this->secret = app(Google2FA::class)->generateSecretKey();
    // 2FA enabled (secret and recovery codes generated) but not yet confirmed.
    $this->userId = $this->race->createUser([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode([RecoveryCode::generate(), RecoveryCode::generate()])),
        'two_factor_confirmed_at' => null,
    ]);
    $this->login = ['body' => ['email' => $this->race->email($this->userId), 'password' => TwoFactorRace::PASSWORD]];

    // A token minted earlier on the password alone.
    $this->earlier = $this->race->run('cli', $this->login);
    expect($this->earlier['status'])->toBe(200);
});

afterEach(function () {
    if (isset($this->race)) {
        $this->race->cleanUp();
    }
});

/** After the race: 2FA confirmed, no CLI token left, and a CLI login needs the second factor. */
function assertNoPasswordOnlyCliToken(TwoFactorRace $race, int $userId, array $login, string $secret, array $tokens): void
{
    expect($race->user($userId)->two_factor_confirmed_at)->not->toBeNull()
        ->and($race->cliTokenCount($userId))->toBe(0);

    foreach ($tokens as $token) {
        $result = $race->run('api', ['token' => $token]);
        expect($result['status'])->toBe(401);
    }

    $passwordOnly = $race->run('cli', $login);
    expect($passwordOnly['status'])->toBe(401)
        ->and($passwordOnly['body']['code'])->toBe('TWO_FACTOR_REQUIRED');

    $withTotp = $race->run('cli', ['body' => $login['body'] + ['code' => app(Google2FA::class)->getCurrentOtp($secret)]]);
    expect($withTotp['status'])->toBe(200)
        ->and($race->run('api', ['token' => $withTotp['body']['data']['token']])['status'])->toBe(200);
}

test('a cli login that read the account before the confirmation loses its token to the confirmation', function () {
    $race = $this->race;

    // The CLI login has read the (unconfirmed) 2FA state and is about to insert its token.
    $race->start('cli', 'cli', $this->login, hook: 'token');
    $race->start('confirm', 'confirm', [
        'user_id' => $this->userId,
        'body' => ['code' => app(Google2FA::class)->getCurrentOtp($this->secret)],
    ], hook: 'none');
    $race->release('cli');
    $race->waitFor(['cli'], ['rendezvous'], 'the cli login to reach its token insert');
    $race->release('confirm');

    $parked = $race->settleAndContinue();

    $cli = $race->result('cli');
    $confirm = $race->result('confirm');

    expect($cli['status'])->toBe(200)
        ->and($confirm['status'])->toBe(200)
        ->and($confirm['session_logged_in'])->toBeTrue();

    assertNoPasswordOnlyCliToken($race, $this->userId, $this->login, $this->secret, [
        $this->earlier['body']['data']['token'],
        $cli['body']['data']['token'],
    ]);

    // The confirmation could not overtake it: it waited for the account row.
    expect($parked)->toBe(['cli' => 'rendezvous', 'confirm' => 'row']);
});

test('a cli login that arrives during the confirmation must present the second factor', function () {
    $race = $this->race;

    // The confirmation has checked the code and is about to write two_factor_confirmed_at.
    $race->start('confirm', 'confirm', [
        'user_id' => $this->userId,
        'body' => ['code' => app(Google2FA::class)->getCurrentOtp($this->secret)],
    ], hook: 'user');
    $race->start('cli', 'cli', $this->login, hook: 'token');
    $race->release('confirm');
    $race->waitFor(['confirm'], ['rendezvous'], 'the confirmation to reach its write');
    $race->release('cli');

    $parked = $race->settleAndContinue();

    $confirm = $race->result('confirm');
    $cli = $race->result('cli');

    expect($confirm['status'])->toBe(200)
        ->and($cli['status'])->toBe(401)
        ->and($cli['body']['code'])->toBe('TWO_FACTOR_REQUIRED')
        ->and($cli['authenticated'])->toBeFalse();

    assertNoPasswordOnlyCliToken($race, $this->userId, $this->login, $this->secret, [
        $this->earlier['body']['data']['token'],
    ]);

    // The login could not read the 2FA state until the confirmation committed.
    expect($parked)->toBe(['confirm' => 'rendezvous', 'cli' => 'row']);
});
