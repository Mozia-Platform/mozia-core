<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponse;
use App\Models\User;
use App\Support\Security\CliTokens;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * CLI token authentication.
 *
 * Returns a Sanctum API token for use with mozia-cli and CI/CD, and revokes it.
 */
class CliAuthController extends Controller
{
    use ApiResponse;

    /**
     * Set on the request when a supplied second factor was wrong. The `cli-token` rate
     * limiter counts only those requests against the account (FortifyServiceProvider).
     */
    public const SECOND_FACTOR_FAILED = 'mozia.cli.second_factor_failed';

    private const CHALLENGE = 'two_factor_required';

    /**
     * Create a CLI token for a Dashboard user.
     *
     * POST /api/cli/token
     * Body: { "email": "...", "password": "...", "code"?: "123456", "recovery_code"?: "..." }
     *
     * The credentials are validated, never used to log in: no web session is started or
     * changed, whatever the outcome. An account with confirmed two-factor authentication
     * must also present a TOTP code or one unused recovery code, checked exactly as the
     * Dashboard's own challenge checks them (Fortify). On an account without 2FA a
     * supplied code is ignored. Nothing is created on any failure.
     */
    public function token(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:64', 'prohibits:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:128'],
        ]);

        try {
            $ttlDays = CliTokens::ttlDays();
        } catch (InvalidArgumentException $e) {
            Log::error('CLI login refused: '.$e->getMessage());

            return $this->errorResponse('CLI login is not available on this server: its token lifetime is misconfigured.', status: 503);
        }

        $credentials = ['email' => $validated['email'], 'password' => $validated['password']];
        $guard = Auth::guard('web');

        if (! $guard->validate($credentials)) {
            event(new Failed('web', $guard->getLastAttempted(), $credentials));

            throw ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();

        if (config('hashing.rehash_on_login', true)) {
            $guard->getProvider()->rehashPasswordIfRequired($user, $credentials);
        }

        $code = $validated['code'] ?? null;
        $recoveryCode = $validated['recovery_code'] ?? null;

        // One transaction holds the user's row lock from the second-factor check to the new
        // token. Concurrent requests for the same account queue on it: a recovery code is
        // read and replaced by exactly one of them, and a TOTP code is recorded as used
        // (Fortify's replay cache) before the next request checks it. The 2FA state is read
        // from the locked row, so a change made meanwhile is honoured.
        $issued = DB::transaction(function () use ($user, $code, $recoveryCode, $ttlDays) {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->hasEnabledTwoFactorAuthentication()) {
                if ($code === null && $recoveryCode === null) {
                    return self::CHALLENGE;
                }

                $failure = $recoveryCode !== null
                    ? $this->consumeRecoveryCode($locked, $recoveryCode)
                    : $this->verifyCode($locked, $code);

                if ($failure !== null) {
                    return $failure;
                }

                event(new ValidTwoFactorAuthenticationCodeProvided($locked));
            }

            return CliTokens::issue($locked, $ttlDays);
        });

        if ($issued === self::CHALLENGE) {
            event(new TwoFactorAuthenticationChallenged($user));

            return $this->errorResponse('Two-factor authentication code required.', status: 401, code: 'TWO_FACTOR_REQUIRED');
        }

        if (is_string($issued)) {
            $request->attributes->set(self::SECOND_FACTOR_FAILED, true);
            event(new TwoFactorAuthenticationFailed($user));

            throw ValidationException::withMessages([$issued => [
                $issued === 'recovery_code'
                    ? 'The provided two-factor recovery code was invalid.'
                    : 'The provided two-factor authentication code was invalid.',
            ]]);
        }

        return $this->successResponse([
            'token' => $issued->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $issued->accessToken->expires_at->toIso8601ZuluString(),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
        ]);
    }

    /**
     * Revoke the mozia-cli token this request authenticated with.
     *
     * DELETE /api/cli/token (Authorization: Bearer <token>)
     *
     * Only the presented token is deleted; other sessions and app keys are untouched.
     * A request authenticated any other way (a dashboard session cookie) has no CLI
     * token to revoke and is refused rather than guessing which token was meant.
     */
    public function revoke(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || $token->name !== CliTokens::NAME) {
            return $this->forbiddenResponse('Only a mozia-cli token can be revoked here; send it as the bearer token.');
        }

        $token->delete();

        return $this->deletedResponse('CLI token revoked.');
    }

    /**
     * Check a TOTP code with Fortify's provider (its window and replay cache apply).
     *
     * @return string|null the failing field, or null when the code is valid
     */
    private function verifyCode(User $user, ?string $code): ?string
    {
        $valid = $code !== null && app(TwoFactorAuthenticationProvider::class)->verify(
            Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $code
        );

        return $valid ? null : 'code';
    }

    /**
     * Use up one recovery code, as Fortify's challenge does, on the row-locked user.
     *
     * @return string|null the failing field, or null when the code was valid and is now spent
     */
    private function consumeRecoveryCode(User $user, string $recoveryCode): ?string
    {
        // No stored codes (never generated) is a wrong code, not a decryption error.
        $stored = $user->two_factor_recovery_codes === null ? [] : ($user->recoveryCodes() ?? []);

        $match = collect($stored)
            ->first(fn ($candidate) => is_string($candidate) && hash_equals($candidate, $recoveryCode));

        if ($match === null) {
            return 'recovery_code';
        }

        $user->replaceRecoveryCode($match);

        return null;
    }
}
