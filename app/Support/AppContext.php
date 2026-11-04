<?php

namespace App\Support;

use Illuminate\Http\Request;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;

/**
 * Unified request context for all app-scoped routes.
 *
 * Resolved once by middleware and consumed by controllers, services,
 * and policies — replaces scattered App $app injection + PrincipalDTO reads.
 */
class AppContext
{
    public function __construct(
        public readonly App $app,
        public readonly PrincipalDTO $principal,
        public readonly ?AppUser $appUser = null,
        public readonly ?AppKey $appKey = null,
    ) {}

    public static function fromRequest(Request $request): ?self
    {
        return $request->attributes->get('context');
    }

    public function isMasterKey(): bool
    {
        return $this->principal->isMasterKey;
    }

    public function isAppUser(): bool
    {
        return $this->principal->isAppUser();
    }

    public function isKey(): bool
    {
        return $this->principal->isKey();
    }

    public function isDashboardUser(): bool
    {
        return $this->principal->isDashboardUser();
    }

    public function appId(): int
    {
        return $this->app->id;
    }

    public function appUserId(): ?int
    {
        return $this->principal->appUserId;
    }

    /**
     * @return array<string>
     */
    public function scopes(): array
    {
        return $this->principal->scopes;
    }
}
