<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The one place a two-factor recovery code is spent, for every way of presenting one:
 * the Dashboard's challenge (App\Http\Controllers\Auth\TwoFactorAuthenticatedSessionController)
 * and CLI login (App\Http\Controllers\Api\CliAuthController).
 *
 * Fortify's own challenge matches the code against the user it loaded earlier and then
 * rewrites the whole encrypted list, with no lock. Two requests holding the same code
 * could therefore both match it and both log in, and two requests holding different
 * codes could each write back a list that still contains the other's code. Here the
 * user's row is locked first, the codes are read from that locked row, and the matched
 * code is replaced (Fortify's replaceRecoveryCode, so the replacement code and the
 * RecoveryCodeReplaced event are Fortify's) before the lock is released. A concurrent
 * request on either path waits for the lock and then sees the code already gone.
 */
final class RecoveryCodes
{
    /**
     * Spend `$code` if it is one of the user's unused recovery codes.
     *
     * Runs in its own transaction, or as a savepoint of the caller's: a failure anywhere
     * (including a RecoveryCodeReplaced listener) rolls the replacement back and
     * rethrows, so the code is either spent and the caller may proceed, or untouched.
     * On success the caller's model is brought up to date so a later save() of it
     * cannot write the spent code back.
     *
     * @return bool true when the code matched and is now spent
     */
    public static function consume(User $user, string $code): bool
    {
        if ($code === '') {
            return false;
        }

        return DB::transaction(function () use ($user, $code): bool {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            // No stored codes (never generated, or 2FA disabled meanwhile) is a wrong code,
            // not a decryption error.
            if ($locked === null || $locked->two_factor_recovery_codes === null) {
                return false;
            }

            $match = collect($locked->recoveryCodes() ?? [])
                ->first(fn ($candidate) => is_string($candidate) && hash_equals($candidate, $code));

            if ($match === null) {
                return false;
            }

            $locked->replaceRecoveryCode($match);

            $user->forceFill(['two_factor_recovery_codes' => $locked->two_factor_recovery_codes])
                ->syncOriginalAttribute('two_factor_recovery_codes');

            return true;
        });
    }
}
