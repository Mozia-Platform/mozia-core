<?php

namespace App\Http\Controllers\Auth;

use App\Support\Security\RecoveryCodes;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController as FortifyTwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's Dashboard two-factor challenge, with recovery codes spent atomically.
 *
 * Bound in place of Fortify's controller (FortifyServiceProvider::register), so Fortify's
 * own routes, names, middleware (guest, the 'two-factor' limiter), challenge view,
 * request, responses and events are unchanged. Only store() differs, and only in how a
 * recovery code is checked and spent: through App\Support\Security\RecoveryCodes, the
 * same row-locked consumption CLI login uses, instead of Fortify's unlocked
 * validRecoveryCode() + replaceRecoveryCode() on the user loaded at the start of the
 * request. Everything else is Fortify 1.41's store() line for line: a recovery code is
 * tried first, then the TOTP code (Fortify's provider, window and replay cache);
 * failure fires TwoFactorAuthenticationFailed and returns FailedTwoFactorLoginResponse
 * (redirect to the challenge with the error, login.id kept); success clears login.id,
 * fires ValidTwoFactorAuthenticationCodeProvided, logs in with the remember choice made
 * at the password step, regenerates the session and returns TwoFactorLoginResponse.
 */
class TwoFactorAuthenticatedSessionController extends FortifyTwoFactorAuthenticatedSessionController
{
    /**
     * Attempt to authenticate a new session using the two factor authentication code.
     *
     * @return mixed
     */
    public function store(TwoFactorLoginRequest $request)
    {
        $user = $request->challengedUser();

        if ($request->recovery_code && RecoveryCodes::consume($user, (string) $request->recovery_code)) {
            $request->session()->forget('login.id');
        } elseif (! $request->hasValidCode()) {
            event(new TwoFactorAuthenticationFailed($user));

            return app(FailedTwoFactorLoginResponse::class)->toResponse($request);
        }

        event(new ValidTwoFactorAuthenticationCodeProvided($user));

        $this->guard->login($user, $request->remember());

        $request->session()->regenerate();

        return app(TwoFactorLoginResponse::class);
    }
}
