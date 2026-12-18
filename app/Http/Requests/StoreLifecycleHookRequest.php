<?php

namespace App\Http\Requests;

use App\Enums\LifecycleHookEvent;
use App\Services\Webhooks\Transport\WebhookDestinationException;
use App\Services\Webhooks\Transport\WebhookTransport;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * Validates creation of a lifecycle hook (Core 1.5.0). Authorization is handled by the controller
 * (principal-from-attribute + App policy); this request only shapes and validates input.
 *
 * The destination URL must be https and must pass the same SSRF parse/resolve/deny policy the
 * webhooks transport enforces at connect time, so an obviously-bad endpoint is rejected with 422 at
 * configuration time rather than silently accepted and then failing every invocation. transform_allowed
 * is a before-only capability — it is rejected on an after event (§1/§7).
 */
class StoreLifecycleHookRequest extends FormRequest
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
            // A function target (Core 1.6.0 M4) needs no URL; a URL target requires an https destination.
            'target_kind' => ['sometimes', 'string', Rule::in(['url', 'function'])],
            'target_function_id' => ['required_if:target_kind,function', 'nullable', 'integer', $this->functionRule()],
            'url' => ['required_unless:target_kind,function', 'nullable', 'string', 'max:2048', 'url', 'starts_with:https://', $this->destinationRule()],
            'event' => ['required', 'string', Rule::in(LifecycleHookEvent::values())],
            'collection_id' => ['nullable', 'integer', $this->collectionRule()],
            'priority' => ['sometimes', 'integer', 'min:-32768', 'max:32767'],
            'timeout_ms' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120000'],
            'transform_allowed' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $event = $this->input('event');
            if (! is_string($event) || ! in_array($event, LifecycleHookEvent::values(), true)) {
                return; // the event rule already reports an invalid value.
            }

            if ($this->boolean('transform_allowed') && ! LifecycleHookEvent::from($event)->isBefore()) {
                $validator->errors()->add('transform_allowed', 'Only a before event may transform the write payload.');
            }

            // A function target is after-only (sync before-hook→function is deferred in 1.6.0).
            if ($this->input('target_kind') === 'function' && LifecycleHookEvent::from($event)->isBefore()) {
                $validator->errors()->add('target_kind', 'A function target is only supported on an after event.');
            }
        });
    }

    protected function functionRule(): ValidationRule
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
                    && \App\Models\MoziaFunction::query()->whereKey($value)->where('app_id', $this->appId)->exists();
                if (! $belongs) {
                    $fail('The selected function does not belong to this application.');
                }
            }
        };
    }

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
