<?php

namespace App\Http\Requests;

use App\Models\LifecycleHook;
use App\Services\Webhooks\Transport\WebhookDestinationException;
use App\Services\Webhooks\Transport\WebhookTransport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * Validates a partial update of a lifecycle hook. Only the fields present are validated and applied;
 * the event is immutable and the signing secret is never changed here (that is rotate-secret).
 * transform_allowed may be enabled only when the hook's (immutable) event is a before event.
 * Authorization is the controller's responsibility (principal-from-attribute + App policy).
 */
class UpdateLifecycleHookRequest extends FormRequest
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
            'url' => ['sometimes', 'required', 'string', 'max:2048', 'url', 'starts_with:https://', $this->destinationRule()],
            'collection_id' => ['sometimes', 'nullable', 'integer', $this->collectionRule()],
            'active' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:-32768', 'max:32767'],
            'timeout_ms' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120000'],
            'transform_allowed' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->has('transform_allowed') || ! $this->boolean('transform_allowed')) {
                return;
            }

            $hook = $this->route('lifecycleHook');
            if ($hook instanceof LifecycleHook && ! $hook->eventEnum()->isBefore()) {
                $validator->errors()->add('transform_allowed', 'Only a before event may transform the write payload.');
            }
        });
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
                    $fail('The lifecycle hook URL is not an allowed destination.');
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
