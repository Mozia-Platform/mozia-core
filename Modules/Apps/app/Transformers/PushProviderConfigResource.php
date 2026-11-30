<?php

namespace Modules\Apps\app\Transformers;

use App\Models\PushProviderConfig;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Push-02: a configuration is exposed as presence + non-secret metadata ONLY. The encrypted
 * `credentials` are in the model's `$hidden`, and this resource never reads them — no code path
 * returns private key material.
 *
 * @mixin PushProviderConfig
 */
class PushProviderConfigResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->safeMetadata();
    }
}
