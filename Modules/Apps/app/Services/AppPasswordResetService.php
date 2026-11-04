<?php

namespace Modules\Apps\app\Services;

use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppPasswordReset;
use Modules\Apps\app\Models\AppUser;

class AppPasswordResetService
{
    /**
     * Create a password reset token for an app user.
     *
     * @return array{raw_token: string, expires_at: \Illuminate\Support\Carbon}|null
     */
    public function createToken(App $app, string $email): ?array
    {
        $appUser = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $email)
            ->first();

        if (! $appUser) {
            return null;
        }

        // Delete any existing reset tokens for this user
        AppPasswordReset::query()
            ->where('app_user_id', $appUser->id)
            ->delete();

        $rawToken = bin2hex(random_bytes(32));
        $expiresAt = now()->addMinutes(60);

        AppPasswordReset::query()->create([
            'app_user_id' => $appUser->id,
            'token_hash' => AppPasswordReset::hashToken($rawToken),
            'expires_at' => $expiresAt,
        ]);

        return [
            'raw_token' => $rawToken,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Verify a reset token and update the password.
     */
    public function resetPassword(App $app, string $email, string $rawToken, string $newPassword): bool
    {
        $appUser = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $email)
            ->first();

        if (! $appUser) {
            return false;
        }

        $tokenHash = AppPasswordReset::hashToken($rawToken);

        $resetRecord = AppPasswordReset::query()
            ->where('app_user_id', $appUser->id)
            ->where('token_hash', $tokenHash)
            ->first();

        if (! $resetRecord || $resetRecord->isExpired()) {
            return false;
        }

        $appUser->update(['password' => $newPassword]);

        // Clean up the token
        AppPasswordReset::query()
            ->where('app_user_id', $appUser->id)
            ->delete();

        return true;
    }

    /**
     * Clean up expired tokens.
     */
    public function cleanExpired(): int
    {
        return AppPasswordReset::query()
            ->where('expires_at', '<', now())
            ->delete();
    }
}
