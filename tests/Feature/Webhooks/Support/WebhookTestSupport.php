<?php

namespace Tests\Feature\Webhooks\Support;

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEvent;
use App\Models\WebhookSubscription;
use App\Services\Webhooks\Transport\WebhookDestinationException;
use App\Services\Webhooks\Transport\WebhookTransport;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;

/**
 * Shared scaffolding for the webhook feature tests. A FakeWebhookTransport stands in for the
 * SSRF-safe transport so no real network traffic is ever made; it accepts any https URL except a
 * sentinel host, which lets the destination-rule validation path be exercised deterministically.
 */
final class WebhookTestSupport
{
    /** A host the fake transport always rejects, to exercise the config-time destination check. */
    public const BLOCKED_HOST = 'https://blocked.invalid/hook';

    /** @return array{0: User, 1: App} */
    public static function ownedApp(): array
    {
        $owner = User::factory()->create();
        $app = App::factory()->create(['owner_id' => $owner->id]);
        $app->users()->attach($owner->id, ['role' => 'admin']);

        return [$owner, $app];
    }

    /**
     * A dashboard member of $app whose custom role grants exactly $permissions.
     *
     * @param  array<int, Permission>  $permissions
     */
    public static function member(App $app, array $permissions): User
    {
        $member = User::factory()->create();
        AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'webhook-role'], [
            'name' => 'Webhook role',
            'is_system' => false,
            'permissions' => array_fill_keys(
                array_map(fn (Permission $p): string => $p->value, $permissions),
                true,
            ),
        ]);
        $app->users()->attach($member->id, ['role' => 'webhook-role']);

        return $member;
    }

    /**
     * Mint an app key of a given type and return its raw value for the X-Mozia-Api-Key header.
     *
     * @param  array<int, string>|null  $scopes
     */
    public static function apiKey(App $app, AppKeyType $type, ?array $scopes = null): string
    {
        $raw = 'mz_test_'.bin2hex(random_bytes(16));
        AppKey::factory()->create([
            'app_id' => $app->id,
            'key_value' => $raw,
            'key_hash' => AppKey::hashKeyValue($raw),
            'key_type' => $type,
            'scopes' => $scopes,
            'is_revoked' => false,
        ]);

        return $raw;
    }

    /**
     * Persist a subscription directly with a known plaintext secret (stored encrypted), bypassing
     * the API so redaction/rotation tests have a stable fixture.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function subscription(App $app, array $overrides = [], string $secret = 'a1b2c3'): WebhookSubscription
    {
        return WebhookSubscription::create(array_merge([
            'app_id' => $app->id,
            'name' => 'Test hook',
            'url' => 'https://example.com/hook',
            'events' => ['record.created', 'record.updated'],
            'collection_id' => null,
            'enabled' => true,
            'signing_secret' => ['secret' => $secret],
            'secret_version' => 1,
        ], $overrides));
    }

    /**
     * A delivery row in a chosen status for retry-eligibility tests.
     */
    public static function delivery(App $app, WebhookSubscription $sub, WebhookDeliveryStatus $status): WebhookDelivery
    {
        $eventId = (string) Str::ulid();

        $event = WebhookEvent::create([
            'event_id' => $eventId,
            'app_id' => $app->id,
            'type' => 'record.created',
            'schema_version' => 1,
            'resource_type' => 'record',
            'resource_id' => '1',
            'collection_id' => null,
            'occurred_at' => Carbon::now(),
            'payload' => [],
            'dispatched_at' => Carbon::now(),
        ]);

        return WebhookDelivery::create([
            'webhook_event_id' => $event->id,
            'subscription_id' => $sub->id,
            'app_id' => $app->id,
            'event_id' => $eventId,
            'status' => $status,
            'attempts' => 1,
            'last_status_code' => $status === WebhookDeliveryStatus::Failed ? 500 : 200,
            'response_summary' => 'upstream error summary',
        ]);
    }

    /** Bind the fake transport so nothing hits the network and destination checks are controlled. */
    public static function bindFakeTransport(): void
    {
        app()->instance(WebhookTransport::class, new FakeWebhookTransport);
    }
}

/**
 * A no-network transport. Accepts any https URL except the sentinel BLOCKED_HOST, which it rejects
 * the way the real SSRF guard would.
 */
final class FakeWebhookTransport implements WebhookTransport
{
    public function send(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse {
        return new WebhookTransportResponse(
            statusCode: 200,
            bodySnippet: 'ok',
            connectionError: false,
            errorReason: null,
            retryAfterSeconds: null,
        );
    }

    public function exchange(
        string $url,
        string $rawBody,
        array $headers,
        int $connectTimeout,
        int $timeout,
        int $maxResponseBytes,
    ): WebhookTransportResponse {
        return $this->send($url, $rawBody, $headers, $connectTimeout, $timeout, $maxResponseBytes);
    }

    public function assertDestinationAllowed(string $url): void
    {
        if (str_contains($url, 'blocked.invalid')) {
            throw new WebhookDestinationException('blocked_host', 'Destination is not allowed.');
        }
    }
}
