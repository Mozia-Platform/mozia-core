<?php

namespace Modules\Analytics\app\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \Modules\Analytics\app\Models\Analytic
 */
class AnalyticResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            'event' => $this->event,
            'payload' => $this->payload,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
