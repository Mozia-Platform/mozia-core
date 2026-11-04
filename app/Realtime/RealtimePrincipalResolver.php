<?php

namespace App\Realtime;

use App\Enums\Permission;
use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;

class RealtimePrincipalResolver
{
    /** @var array<string, PrincipalDTO|null> */
    protected array $resolved = [];

    public function __construct(
        protected AppKeyCapabilityRegistry $capabilities,
    ) {}

    public function resolve(RealtimeSubscription $subscription): ?PrincipalDTO
    {
        $cacheKey = $subscription->appId.':'.$subscription->credential->cacheKey();
        if (array_key_exists($cacheKey, $this->resolved)) {
            return $this->resolved[$cacheKey];
        }

        return $this->resolved[$cacheKey] = match ($subscription->credential->type) {
            RealtimeCredentialReference::APP_KEY => $this->resolveAppKey($subscription),
            RealtimeCredentialReference::APP_SESSION => $this->resolveAppSession($subscription),
            RealtimeCredentialReference::DASHBOARD_USER => $this->resolveDashboardUser($subscription),
            default => null,
        };
    }

    protected function resolveAppKey(RealtimeSubscription $subscription): ?PrincipalDTO
    {
        $key = AppKey::query()
            ->whereKey($subscription->credential->id)
            ->where('app_id', $subscription->appId)
            ->where('is_revoked', false)
            ->first();

        if ($key === null || ! $key->isActive() || ! $this->capabilities->allowsCapability($key, 'realtime.subscribe')) {
            return null;
        }

        return new PrincipalDTO(
            type: 'key',
            appId: $subscription->appId,
            appKey: $key,
            scopes: $key->scopes ?? [],
            isMasterKey: $key->isMasterKey(),
        );
    }

    protected function resolveAppSession(RealtimeSubscription $subscription): ?PrincipalDTO
    {
        $session = AppSession::query()
            ->with('appUser:id,app_id')
            ->whereKey($subscription->credential->id)
            ->where('app_id', $subscription->appId)
            ->first();

        if ($session === null || ! $session->isActive() || $session->appUser?->app_id !== $subscription->appId) {
            return null;
        }

        return new PrincipalDTO(
            type: 'app_user',
            appId: $subscription->appId,
            appUserId: $session->app_user_id,
        );
    }

    protected function resolveDashboardUser(RealtimeSubscription $subscription): ?PrincipalDTO
    {
        $user = User::find($subscription->credential->id);
        $app = App::find($subscription->appId);

        if ($user === null || $app === null) {
            return null;
        }

        if (! $user->isSuperAdmin() && (! $app->userBelongsToApp($user) || ! $app->userHasPermission($user, Permission::RecordsRead))) {
            return null;
        }

        return new PrincipalDTO(
            type: 'dashboard_user',
            appId: $subscription->appId,
            dashboardUserId: $user->id,
        );
    }
}
