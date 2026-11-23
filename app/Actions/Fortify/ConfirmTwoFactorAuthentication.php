<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\Security\CliTokens;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;

/**
 * Fortify's 2FA confirmation, which also ends the account's password-only CLI sessions.
 *
 * Bound in place of Fortify's action (FortifyServiceProvider::register); Fortify's
 * ConfirmedTwoFactorAuthenticationController resolves it from the container, so the
 * route, middleware (auth, password.confirm), error bag and responses are Fortify's.
 *
 * A mozia-cli token minted before 2FA was confirmed was issued on the password alone.
 * Once the account requires a second factor such a token must not outlive that, so on
 * the transition to confirmed every mozia-cli token of the user is deleted, in the same
 * transaction as the confirmation and under the user's row lock. CLI login takes the
 * same lock and reads the 2FA state from the locked row, so a login running at the same
 * moment either finishes first (and its token is then deleted here) or waits and then
 * sees 2FA confirmed (and must present a code). If anything fails, the confirmation and
 * the revocation roll back together.
 *
 * Not revoked: on enabling (secret generation, still unconfirmed), on a failed
 * confirmation, or on a repeated confirmation of an account already confirmed (its CLI
 * tokens were then issued with a second factor). Other Sanctum tokens, sessions, the
 * password and the recovery codes are not touched.
 */
class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string  $code
     */
    public function __invoke($user, $code)
    {
        DB::transaction(function () use ($user, $code): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $transition = $locked->two_factor_confirmed_at === null;

            // Fortify's check and write, on the locked row: an invalid code throws its
            // ValidationException (error bag confirmTwoFactorAuthentication) and rolls back.
            parent::__invoke($locked, $code);

            if ($transition) {
                CliTokens::revokeAll($locked);
            }

            $user->forceFill(['two_factor_confirmed_at' => $locked->two_factor_confirmed_at])
                ->syncOriginalAttribute('two_factor_confirmed_at');
        });
    }
}
