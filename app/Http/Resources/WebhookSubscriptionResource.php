<?php

namespace App\Http\Resources;

use App\Models\WebhookSubscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Safe public projection of a webhook subscription. Delegates to the model's safeMetadata(), which
 * never includes the signing secret — the plaintext secret is only ever returned inline by the
 * store and rotate-secret endpoints, not through this resource.
 *
 * @mixin WebhookSubscription
 */
class WebhookSubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->safeMetadata();
    }
}
