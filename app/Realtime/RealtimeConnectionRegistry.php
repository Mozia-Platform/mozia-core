<?php

namespace App\Realtime;

use App\Support\PrincipalDTO;
use Illuminate\Support\Facades\Cache;

/**
 * Tracks active WebSocket connections and their associated principals.
 */
class RealtimeConnectionRegistry
{
    protected const KEY_PREFIX = 'mozia:connections';

    protected const TTL_SECONDS = 86400;

    public function register(string $connectionId, PrincipalDTO $principal): void
    {
        Cache::put(
            $this->key($connectionId),
            [
                'type' => $principal->type,
                'app_id' => $principal->appId,
                'app_user_id' => $principal->appUserId,
                'is_master_key' => $principal->isMasterKey,
            ],
            self::TTL_SECONDS,
        );
    }

    public function resolve(string $connectionId): ?PrincipalDTO
    {
        $data = Cache::get($this->key($connectionId));

        if (! $data) {
            return null;
        }

        return new PrincipalDTO(
            type: $data['type'],
            appId: $data['app_id'],
            appUserId: $data['app_user_id'] ?? null,
            isMasterKey: $data['is_master_key'] ?? false,
        );
    }

    public function remove(string $connectionId): void
    {
        Cache::forget($this->key($connectionId));
    }

    protected function key(string $connectionId): string
    {
        return self::KEY_PREFIX.":{$connectionId}";
    }
}
