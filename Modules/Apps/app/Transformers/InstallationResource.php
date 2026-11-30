<?php

namespace Modules\Apps\app\Transformers;

use App\Support\Security\AppUserVisibility;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \Modules\Apps\app\Models\Installation
 */
class InstallationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            // Push-03: the raw device token is a sensitive, send-capable identifier and is never
            // returned through a listing. Only a short, non-reversible suffix is shown, enough to
            // recognise a device in the Dashboard without exposing the token.
            'device_token_suffix' => $this->device_token ? mb_substr((string) $this->device_token, -6) : null,
            'device_type' => $this->device_type,
            'app_user_id' => $this->app_user_id,
            'app_user' => $this->whenLoaded('appUser', function () use ($request): array {
                // Name identifies which account this row belongs to, which is the point
                // of the row. The address is personal data with no part in managing it,
                // so it needs the explicit grant (AUTH-04).
                $appUser = ['id' => $this->appUser->id, 'name' => $this->appUser->name];

                if (AppUserVisibility::mayReadForRequest($request)) {
                    $appUser['email'] = $this->appUser->email;
                }

                return $appUser;
            }),
            'app_version' => $this->app_version,
            'locale' => $this->locale,
            'push_type' => $this->push_type,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
