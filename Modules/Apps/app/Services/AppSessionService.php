<?php

namespace Modules\Apps\app\Services;

use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Retention\RetentionPruner;
use Carbon\CarbonImmutable;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;

class AppSessionService
{
    public function __construct(
        protected RealtimeSubscriptionManager $subscriptionManager,
        protected InstallationService $installationService,
    ) {}

    /**
     * List sessions for an app.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = 50, int $skip = 0, bool $activeOnly = true): array
    {
        $query = AppSession::query()
            ->where('app_id', $app->id)
            ->with('appUser:id,name,email');  // shaped per viewer in the Resource (AUTH-04)

        if ($activeOnly) {
            $query->where(function ($q): void {
                $q->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
        }

        $total = $query->count();

        $items = (clone $query)
            ->latest('last_active_at')
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Create a new session for an app user.
     *
     * @param  array{device_info?: array<string, mixed>, ip_address?: string, expires_at?: string}  $data
     */
    public function create(App $app, AppUser $appUser, array $data = [], ?string $rawToken = null): AppSession
    {
        $rawToken ??= 'mz_session_'.bin2hex(random_bytes(32));

        return AppSession::query()->create([
            'app_id' => $app->id,
            'app_user_id' => $appUser->id,
            'token_hash' => AppSession::hashToken($rawToken),
            'device_info' => $data['device_info'] ?? null,
            'ip_address' => $data['ip_address'] ?? null,
            'last_active_at' => now(),
            'expires_at' => $data['expires_at'] ?? now()->addDays(30),
        ]);
    }

    /**
     * Revoke (delete) a session.
     */
    public function revoke(AppSession $session): bool
    {
        $sessionId = $session->id;
        $appId = (int) $session->app_id;

        // Phase B §2: a single-session revoke (current-device logout) detaches ONLY the device(s)
        // that session registered — the user's other devices keep receiving their notifications.
        // Done before the session row is deleted so the link is still present.
        $this->installationService->detachSessionDevices($appId, (int) $sessionId);

        $revoked = $session->delete();

        if ($revoked) {
            $this->subscriptionManager->removeByCredential(
                new RealtimeCredentialReference(RealtimeCredentialReference::APP_SESSION, $sessionId),
            );
        }

        return $revoked;
    }

    /**
     * Revoke all sessions for an app user on an app.
     */
    public function revokeAllForAppUser(App $app, AppUser $appUser): int
    {
        $sessionIds = AppSession::query()
            ->where('app_id', $app->id)
            ->where('app_user_id', $appUser->id)
            ->pluck('id');

        $revoked = AppSession::query()->whereKey($sessionIds)->delete();

        // Phase B §2: "sign out everywhere" detaches ALL of the user's devices (global). This is
        // the correct place for detachAppUserDevices — the whole-account sign-out, not a single
        // session revoke.
        $this->installationService->detachAppUserDevices($app, (int) $appUser->id);

        foreach ($sessionIds as $sessionId) {
            $this->subscriptionManager->removeByCredential(
                new RealtimeCredentialReference(RealtimeCredentialReference::APP_SESSION, (int) $sessionId),
            );
        }

        return $revoked;
    }

    /**
     * Find a session by ID for a given app.
     */
    public function findForApp(App $app, int $sessionId): ?AppSession
    {
        return AppSession::query()
            ->where('app_id', $app->id)
            ->where('id', $sessionId)
            ->first();
    }

    /**
     * Validate a raw session token and return the session if active.
     */
    public function validateToken(string $rawToken): ?AppSession
    {
        $hash = AppSession::hashToken($rawToken);

        $session = AppSession::query()
            ->where('token_hash', $hash)
            ->with(['app', 'appUser'])
            ->first();

        if (! $session || ! $session->isActive()) {
            return null;
        }

        $session->touchLastActive();

        return $session;
    }

    /**
     * Clean up expired sessions for an app.
     *
     * REL-07B: in bounded batches through the retention pruner, rather than one unbounded
     * DELETE. `php artisan mozia:prune` is the scheduled path.
     */
    public function cleanExpired(App $app): int
    {
        return app(RetentionPruner::class)
            ->prune('app_sessions', $app->id, CarbonImmutable::now(), 1000, PHP_INT_MAX)['deleted'];
    }
}
