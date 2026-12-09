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
 * Validates a partial update of a webhook subscription. Only the fields present are validated and
 * applied; the signing secret is never changed here (that is rotate-secret). Authorization is the
 * controller's responsibility (principal-from-attribute + App policy).
 */
class UpdateWebhookSubscriptionRequest extends FormRequest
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
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'url' => ['sometimes', 'required', 'string', 'max:2048', 'url', 'starts_with:https://', $this->destinationRule()],
            'events' => ['sometimes', 'required', 'array', 'min:1'],
            'events.*' => ['string', Rule::in(WebhookEventType::values())],
            'collection_id' => ['sometimes', 'nullable', 'integer', $this->collectionRule()],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    protected function destinationRule(): ValidationRule
    {
        return new class implements ValidationRule
        {
            public function validate(string $attribute, mixed $value, \Closure $fail): void
            {
                if (! is_string($value) || $value === '') {
                    return;
                }

                try {
                    app(WebhookTransport::class)->assertDestinationAllowed($value);
                } catch (WebhookDestinationException $e) {
                    $fail('The webhook URL is not an allowed destination.');
                }
            }
        };
    }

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
