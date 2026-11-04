<?php

namespace App\Support;

use Modules\Apps\app\Models\AppKey;

/**
 * Represents the authenticated principal for SDK/API routes.
 *
 * Replaces Auth::setUser() -- middleware populates this DTO on request attributes,
 * and policies/controllers read from it instead of $request->user().
 */
class PrincipalDTO
{
    /**
     * @param  'app_user'|'key'|'dashboard_user'  $type
     * @param  int  $appId  The app this principal is scoped to.
     * @param  int|null  $appUserId  Set when type = app_user.
     * @param  int|null  $dashboardUserId  Set when type = dashboard_user (Sanctum).
     * @param  AppKey|null  $appKey  Set when type = key.
     * @param  array<string>  $scopes  Key scopes or derived permissions.
     * @param  bool  $isMasterKey  Whether the authenticating key is a master key.
     */
    public function __construct(
        public readonly string $type,
        public readonly int $appId,
        public readonly ?int $appUserId = null,
        public readonly ?int $dashboardUserId = null,
        public readonly ?AppKey $appKey = null,
        public readonly array $scopes = [],
        public readonly bool $isMasterKey = false,
    ) {}

    public function isAppUser(): bool
    {
        return $this->type === 'app_user';
    }

    public function isKey(): bool
    {
        return $this->type === 'key';
    }

    public function isDashboardUser(): bool
    {
        return $this->type === 'dashboard_user';
    }

    /**
     * A key that ships inside a client -- javascript_key, client_key, dotnet_key -- as
     * opposed to a server-side secret key.
     *
     * Fails closed on a missing key: a key principal whose AppKey could not be resolved
     * is treated as public, because the alternative is to hand it secret-key reach.
     * There is no path that produces one today; this is the direction the default should
     * point if one ever appears.
     */
    public function isPublicKey(): bool
    {
        if (! $this->isKey() || $this->isMasterKey) {
            return false;
        }

        return $this->appKey === null || ! $this->appKey->key_type->isSecret();
    }
}
