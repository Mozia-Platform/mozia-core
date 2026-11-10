<?php

namespace Modules\Apps\app\Services;

use App\Support\Retention\RetentionPruner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppEmailVerification;
use Modules\Apps\app\Models\AppUser;

class AppEmailVerificationService
{
    /**
     * Create and send a verification token for an app user.
     *
     * @return array{raw_token: string, expires_at: \Illuminate\Support\Carbon}|null
     */
    public function createAndSend(App $app, AppUser $appUser): ?array
    {
        AppEmailVerification::query()
            ->where('app_user_id', $appUser->id)
            ->delete();

        $rawToken = bin2hex(random_bytes(32));
        $expiresAt = now()->addMinutes(60);

        AppEmailVerification::query()->create([
            'app_user_id' => $appUser->id,
            'token_hash' => AppEmailVerification::hashToken($rawToken),
            'expires_at' => $expiresAt,
        ]);

        $verifyUrl = config('app.frontend_url', config('app.url'))."/apps/{$app->id}/auth/verify-email?token={$rawToken}&email=".urlencode($appUser->email);

        Mail::raw(
            "Verify your email for {$app->name}:\n\n{$verifyUrl}\n\nThis link expires in 60 minutes.",
            fn ($message) => $message->to($appUser->email)
                ->subject("Verify your email - {$app->name}")
        );

        return [
            'raw_token' => $rawToken,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Verify the token and mark the user's email as verified.
     */
    public function verify(App $app, string $email, string $rawToken): bool
    {
        $appUser = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $email)
            ->first();

        if (! $appUser) {
            return false;
        }

        $tokenHash = AppEmailVerification::hashToken($rawToken);

        $record = AppEmailVerification::query()
            ->where('app_user_id', $appUser->id)
            ->where('token_hash', $tokenHash)
            ->first();

        if (! $record || $record->isExpired()) {
            return false;
        }

        $appUser->update(['email_verified_at' => now()]);

        AppEmailVerification::query()
            ->where('app_user_id', $appUser->id)
            ->delete();

        return true;
    }

    /**
     * Clean up expired tokens, app by app, in bounded batches (REL-07B).
     */
    public function cleanExpired(): int
    {
        $pruner = app(RetentionPruner::class);
        $cutoff = CarbonImmutable::now();
        $deleted = 0;

        foreach (DB::table('apps')->orderBy('id')->pluck('id') as $appId) {
            $deleted += $pruner->prune('app_email_verifications', (int) $appId, $cutoff, 1000, PHP_INT_MAX)['deleted'];
        }

        return $deleted;
    }
}
