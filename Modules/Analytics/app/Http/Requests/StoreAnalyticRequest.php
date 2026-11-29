<?php

namespace Modules\Analytics\app\Http\Requests;

use App\Rules\NoNulCharacter;
use App\Support\PrincipalDTO;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Modules\Apps\app\Models\App;

/**
 * POST /api/apps/{app}/analytics: event ingestion.
 *
 * Who may send events (checked before the body is validated, so a refused caller learns
 * nothing from a 422):
 *  - keys holding `analytics.write`: the public client keys (javascript, client, dotnet)
 *    and the rest, write, admin and master keys. `mozia.app-auth` has already checked the
 *    key type and its scopes; Gate::before answers the ability below from the same
 *    registry. This is the client ingestion path;
 *  - dashboard members whose role holds `analytics.write` (AppPolicy::trackAnalytics);
 *  - not app users: an app-user session is refused, as it was before (the policy needs a
 *    dashboard user). A request carrying both a session token and a dashboard cookie is
 *    refused by principal, so it cannot be recorded as the dashboard user's.
 *
 * Writing grants no read: the list, summary, page and export need `analytics.read`.
 *
 * The stored event holds the route's app, the event name and the payload. The app comes
 * from the authenticated route, never from the body. No user is attributed: a `user_id`
 * or similar field in the payload is whatever the client sent, and Core never reads it
 * as an identity. Names starting with `platform.` are reserved for the events Core
 * records itself (App\Listeners\TrackEventAnalytics), whose `app_user_id` comes from
 * the server, so a client cannot forge one.
 */
class StoreAnalyticRequest extends FormRequest
{
    /** The `analytics.event` column is a 255-character string. */
    public const MAX_EVENT_LENGTH = 255;

    /** JSON-encoded size of the payload, in bytes. */
    public const MAX_PAYLOAD_BYTES = 16384;

    /** Nesting levels, counting the payload object itself as 1. */
    public const MAX_PAYLOAD_DEPTH = 5;

    /** Top-level fields of the payload. */
    public const MAX_PAYLOAD_FIELDS = 100;

    public const RESERVED_EVENT_PREFIX = 'platform.';

    public function authorize(): bool
    {
        $principal = $this->attributes->get('principal');
        $app = $this->route('app');

        if (! $principal instanceof PrincipalDTO || $principal->isAppUser() || ! $app instanceof App) {
            return false;
        }

        return Gate::allows('trackAnalytics', $app);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'event' => [
                'bail',
                'required',
                'string',
                'max:'.self::MAX_EVENT_LENGTH,
                // Printable text only: no control, format or unassigned characters.
                'regex:/^[^\p{C}]+\z/u',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (str_starts_with(strtolower((string) $value), self::RESERVED_EVENT_PREFIX)) {
                        $fail('Event names starting with "'.self::RESERVED_EVENT_PREFIX.'" are reserved for events Mozia records itself.');
                    }
                },
            ],
            'payload' => [
                'bail',
                'nullable',
                'array',
                // O24: a NUL in a key or string anywhere in the payload (stored as JSON).
                new NoNulCharacter,
                'max:'.self::MAX_PAYLOAD_FIELDS,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_array($value)) {
                        return;
                    }

                    if (self::depth($value) > self::MAX_PAYLOAD_DEPTH) {
                        $fail('The payload may be nested at most '.self::MAX_PAYLOAD_DEPTH.' levels deep.');

                        return;
                    }

                    $encoded = json_encode($value);

                    if ($encoded === false || strlen($encoded) > self::MAX_PAYLOAD_BYTES) {
                        $fail('The payload may be at most '.self::MAX_PAYLOAD_BYTES.' bytes of JSON.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'event.regex' => 'The event name may contain printable characters only.',
            'payload.max' => 'The payload may have at most '.self::MAX_PAYLOAD_FIELDS.' top-level fields.',
        ];
    }

    /**
     * Nesting depth of an array: 1 for an array of scalars (or an empty one).
     *
     * @param  array<mixed>  $value
     */
    public static function depth(array $value): int
    {
        $deepest = 0;

        foreach ($value as $item) {
            if (is_array($item)) {
                $deepest = max($deepest, self::depth($item));
            }
        }

        return 1 + $deepest;
    }
}
