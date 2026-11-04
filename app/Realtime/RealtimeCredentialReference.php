<?php

namespace App\Realtime;

use App\Support\AppContext;
use App\Support\PrincipalDTO;
use Illuminate\Http\Request;
use InvalidArgumentException;

class RealtimeCredentialReference
{
    public const APP_KEY = 'app_key';

    public const APP_SESSION = 'app_session';

    public const DASHBOARD_USER = 'dashboard_user';

    public function __construct(
        public readonly string $type,
        public readonly int $id,
    ) {
        if (! in_array($type, [self::APP_KEY, self::APP_SESSION, self::DASHBOARD_USER], true) || $id <= 0) {
            throw new InvalidArgumentException('Invalid realtime credential reference.');
        }
    }

    public static function fromRequest(Request $request, PrincipalDTO $principal): self
    {
        if ($principal->isKey()) {
            $key = AppContext::fromRequest($request)?->appKey
                ?? $request->attributes->get('mozia_app_key')
                ?? $request->attributes->get('mozia_api_key')
                ?? $principal->appKey;

            if ($key === null) {
                throw new InvalidArgumentException('Authenticated app key reference is missing.');
            }

            return new self(self::APP_KEY, (int) $key->id);
        }

        if ($principal->isAppUser()) {
            $session = $request->attributes->get('mozia_session');
            if ($session === null) {
                throw new InvalidArgumentException('Authenticated app session reference is missing.');
            }

            return new self(self::APP_SESSION, (int) $session->id);
        }

        if ($principal->isDashboardUser() && $principal->dashboardUserId !== null) {
            return new self(self::DASHBOARD_USER, $principal->dashboardUserId);
        }

        throw new InvalidArgumentException('Unsupported realtime principal.');
    }

    public function equals(self $other): bool
    {
        return $this->type === $other->type && $this->id === $other->id;
    }

    public function cacheKey(): string
    {
        return $this->type.':'.$this->id;
    }
}
