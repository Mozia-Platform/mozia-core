<?php

use Illuminate\Support\Facades\DB;
use Laravel\Fortify\RecoveryCode;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TwoFactorRace;

/*
 * A recovery code is spent exactly once across BOTH ways of presenting it: the
 * Dashboard's two-factor challenge (Fortify, POST /two-factor-challenge) and CLI login
 * (POST /api/cli/token). Every request is a real process with its own PostgreSQL
 * connection, and the interleaving is forced (Tests\Support\TwoFactorRace): if the two
 * paths can both read the codes before either commits, they do.
 */

beforeEach(function () {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Row-lock concurrency is qualified on PostgreSQL.');
    }

    $this->race = new TwoFactorRace;
    $this->codes = [RecoveryCode::generate(), RecoveryCode::generate(), RecoveryCode::generate()];
    $this->userId = $this->race->createUser([
        'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt(json_encode($this->codes)),
        'two_factor_confirmed_at' => now(),
    ]);
});

afterEach(function () {
    if (isset($this->race)) {
        $this->race->cleanUp();
    }
});

/** The input for one contender presenting `$code` on path `$mode` ('cli' or 'web'). */
function recoveryAttempt(TwoFactorRace $race, int $userId, string $mode, string $code): array
{
    return $mode === 'cli'
        ? ['body' => ['email' => $race->email($userId), 'password' => TwoFactorRace::PASSWORD, 'recovery_code' => $code]]
        : ['user_id' => $userId, 'body' => ['recovery_code' => $code]];
}

/** Whether the contender got in, asserting the exact shape of a win or a loss. */
function recoveryAccepted(string $mode, array $result): bool
{
    if ($mode === 'cli') {
        if ($result['status'] === 200) {
            expect($result['body']['data']['token'] ?? null)->toBeString();

            return true;
        }

        // A losing CLI login: 422 on the recovery code, no token, no session.
        expect($result['status'])->toBe(422)
            ->and($result['body']['errors'])->toHaveKey('recovery_code')
            ->and($result['authenticated'])->toBeFalse();

        return false;
    }

    if ($result['authenticated']) {
        // Fortify's success: signed in, the challenge state gone, sent to the dashboard.
        expect($result['status'])->toBe(302)
            ->and($result['location'])->toEndWith('/dashboard')
            ->and($result['session_logged_in'])->toBeTrue()
            ->and($result['session_login_id'])->toBeFalse();

        return true;
    }

    // Fortify's failure: back to the challenge with the recovery_code error, not signed
    // in; only the pre-auth challenge state (login.id) remains.
    expect($result['status'])->toBe(302)
        ->and($result['location'])->toEndWith('/two-factor-challenge')
        ->and($result['error_keys'])->toBe(['recovery_code'])
        ->and($result['session_logged_in'])->toBeFalse()
        ->and($result['session_login_id'])->toBeTrue();

    return false;
}

test('one recovery code presented on two paths at once is accepted exactly once', function (string $first, string $second, bool $together) {
    $race = $this->race;
    $code = $this->codes[0];

    $race->start('a', $first, recoveryAttempt($race, $this->userId, $first, $code));
    $race->start('b', $second, recoveryAttempt($race, $this->userId, $second, $code), startWith: $together ? 'a' : null);

    $race->release('a');

    if (! $together) {
        // The first contender has read and matched the code and is about to write it.
        $race->waitFor(['a'], ['rendezvous'], 'the first contender to reach its write');
        $race->release('b');
    }

    $parked = $race->settleAndContinue();

    $a = recoveryAccepted($first, $race->result('a'));
    $b = recoveryAccepted($second, $race->result('b'));

    expect([$a, $b])->toContain(true)->not->toBe([true, true], 'the same recovery code was accepted twice');

    // Both contenders had read as far as they could. Correct locking left exactly one
    // about to write and the other queued on the account row, unable to read the codes.
    $together
        ? expect(array_values($parked))->toEqualCanonicalizing(['rendezvous', 'row'])
        : expect($parked)->toBe(['a' => 'rendezvous', 'b' => 'row'])
            ->and($a)->toBeTrue('the contender that read the codes first wins');

    // Exactly the presented code was replaced; the others are untouched.
    $stored = $race->recoveryCodes($this->userId);
    expect($stored)->toHaveCount(3)
        ->not->toContain($code)
        ->toContain($this->codes[1])
        ->toContain($this->codes[2]);

    // A token exists only if the CLI contender won.
    $cliWon = ($first === 'cli' && $a) || ($second === 'cli' && $b);
    expect($race->cliTokenCount($this->userId))->toBe($cliWon ? 1 : 0);

    // The spent code is refused afterwards on both paths.
    expect(recoveryAccepted('cli', $race->run('cli', recoveryAttempt($race, $this->userId, 'cli', $code))))->toBeFalse()
        ->and(recoveryAccepted('web', $race->run('web', recoveryAttempt($race, $this->userId, 'web', $code))))->toBeFalse();
})->with([
    'cli + cli, together' => ['cli', 'cli', true],
    'web + web, together' => ['web', 'web', true],
    'web + cli, together' => ['web', 'cli', true],
    'web first, then cli' => ['web', 'cli', false],
    'cli first, then web' => ['cli', 'web', false],
]);

test('two different recovery codes on the two paths at once are both accepted and both spent', function () {
    $race = $this->race;

    $race->start('web', 'web', recoveryAttempt($race, $this->userId, 'web', $this->codes[0]));
    $race->start('cli', 'cli', recoveryAttempt($race, $this->userId, 'cli', $this->codes[1]), startWith: 'web');
    $race->release('web');
    $parked = $race->settleAndContinue();

    expect(recoveryAccepted('web', $race->result('web')))->toBeTrue()
        ->and(recoveryAccepted('cli', $race->result('cli')))->toBeTrue();

    // Neither write may resurrect the code the other one spent.
    $stored = $race->recoveryCodes($this->userId);
    expect($stored)->toHaveCount(3)
        ->not->toContain($this->codes[0])
        ->not->toContain($this->codes[1])
        ->toContain($this->codes[2])
        ->and($race->cliTokenCount($this->userId))->toBe(1)
        ->and(array_values($parked))->toEqualCanonicalizing(['rendezvous', 'row']);
});
