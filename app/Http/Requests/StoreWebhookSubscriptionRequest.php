<?php

namespace App\Http\Requests;

use App\Enums\WebhookEventType;
use App\Services\Webhooks\Transport\WebhookDestinationException;
use App\Services\Webhooks\Transport\WebhookTransport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * Validates creation of a webhook subscription. Authorization is handled by the controller
 * (principal-from-attribute + App policy); this request only shapes and validates input.
 *
 * The destination URL must be https and must pass the same SSRF parse/resolve/deny policy the
 * transport enforces at connect time, so an obviously-bad endpoint is rejected with 422 at
 * configuration time rather than silently accepted and then failing every delivery.
 */
class StoreWebhookSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'url' => ['required', 'string', 'max:2048', 'url', 'starts_with:https://', $this->destinationRule()],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(WebhookEventType::values())],
            'collection_id' => ['nullable', 'integer', $this->collectionRule()],
        ];
    }

    /**
     * A rule that rejects a destination the SSRF-safe transport would refuse (bad scheme/port,
     * embedded credentials, or a host that resolves to a blocked address). The authoritative check
     * still runs at connect time.
     */
    protected function destinationRule(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                if (! is_string($value) || $value === '') {
                    return; // other rules report the missing/!string case.
                }

                try {
                    app(WebhookTransport::class)->assertDestinationAllowed($value);
                } catch (WebhookDestinationException $e) {
                    $fail('The webhook URL is not an allowed destination.');
                }
            }
        };
    }

    /**
     * A rule that confirms the optional collection scope belongs to the same app as the route.
     */
    protected function collectionRule(): ValidationRule
    {
        $app = $this->route('app');
        $appId = $app instanceof App ? $app->id : (is_numeric($app) ? (int) $app : null);

        return new class($appId) implements ValidationRule
        {
            public function __construct(private readonly ?int $appId) {}

            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                if ($value === null || $value === '') {
                    return;
                }

                $belongs = $this->appId !== null
                    && Collection::query()->whereKey($value)->where('app_id', $this->appId)->exists();

                if (! $belongs) {
                    $fail('The selected collection does not belong to this application.');
                }
            }
        };
    }
}
