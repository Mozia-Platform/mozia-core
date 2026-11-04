<?php

namespace Modules\Apps\app\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \Modules\Apps\app\Models\AppKey
 */
class AppKeyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            'name' => $this->name,
            'key_type' => $this->key_type->value,
            'key_type_label' => $this->key_type->label(),
            'key_type_description' => $this->key_type->description(),
            'is_secret' => $this->isSecret(),
            'is_master' => $this->isMasterKey(),
            'is_dashboard_key' => $this->key_type->isDashboardKey(),
            'scopes' => $this->scopes,
            'expires_at' => $this->expires_at?->toISOString(),
            'is_expired' => $this->isExpired(),
            'is_revoked' => $this->is_revoked,
            'is_active' => $this->isActive(),
            'last_used_at' => $this->last_used_at?->toISOString(),
            'revoked_at' => $this->revoked_at?->toISOString(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
