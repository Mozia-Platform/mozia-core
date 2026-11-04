<?php

namespace Modules\APIKeys\app\Services;

use Illuminate\Support\Str;
use Modules\APIKeys\app\Models\ApiKey;
use Modules\Apps\app\Models\App;

class ApiKeyService
{
    /**
     * List paginated API keys for an app.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = 20, int $offset = 0): array
    {
        $query = ApiKey::query()
            ->where('app_id', $app->id);

        $total = $query->count();

        $items = (clone $query)
            ->latest()
            ->skip($offset)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Generate a new API key for an app.
     *
     * @param  array{type?: string, scopes?: array<string>, expires_at?: string}  $data
     */
    public function generate(App $app, array $data = []): ApiKey
    {
        return ApiKey::query()->create([
            'app_id' => $app->id,
            'key' => Str::random(64),
            'type' => $data['type'] ?? 'read',
            'scopes' => $data['scopes'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
        ]);
    }

    /**
     * Revoke (delete) an API key.
     */
    public function revoke(ApiKey $apiKey): bool
    {
        return $apiKey->delete();
    }

    /**
     * Validate an API key string and return the matching key.
     */
    public function validate(string $key): ?ApiKey
    {
        $apiKey = ApiKey::query()->where('key', $key)->first();

        if (! $apiKey || $apiKey->isExpired()) {
            return null;
        }

        return $apiKey;
    }
}
