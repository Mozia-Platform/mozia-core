<?php

use App\Models\WebhookEvent;
use App\Services\Webhooks\Outbox\DatabaseWebhookOutbox;
use App\Services\Webhooks\WebhookEventEnvelope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;

uses(Tests\TestCase::class, Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function (): void {
    // The symlinked vendor roots base_path at the main 1.3.0 checkout, so RefreshDatabase migrates
    // only the base schema and loads only the base config/mozia.php (no 'webhooks' block). Apply
    // this worktree's 1.4.0 webhook migrations on top (apps/collections already exist from the base
    // migrate:fresh; rolled back with the per-test transaction) and set the webhooks config block.
    Illuminate\Support\Facades\Artisan::call('migrate', [
        '--path' => dirname(__DIR__, 3).'/database/migrations',
        '--realpath' => true,
    ]);
    config()->set('mozia.webhooks.available', true);
    config()->set('mozia.webhooks.history_retention_days', 30);
});

/*
|--------------------------------------------------------------------------
| Transactional outbox capture (Agent 1)
|--------------------------------------------------------------------------
|
| The outbox writes its row on the current connection, so it enlists in the caller's open
| transaction: it commits atomically with a sibling write and disappears with a rollback. Capture
| is idempotent on (app_id, event_id) — a doubly-recorded event leaves exactly one row.
*/

function outboxApp(): App
{
    return App::factory()->create();
}

function recordEvent(DatabaseWebhookOutbox $outbox, int $appId, string $eventId, string $type = 'record.created'): void
{
    $outbox->record(
        eventId: $eventId,
        type: $type,
        appId: $appId,
        resourceType: 'record',
        resourceId: 3,
        collectionId: null,
        occurredAt: now(),
        payload: [],
    );
}

it('commits the outbox row atomically with a sibling insert inside one transaction', function (): void {
    $app = outboxApp();
    $outbox = new DatabaseWebhookOutbox();
    $eventId = (string) Str::ulid();

    DB::transaction(function () use ($outbox, $app, $eventId): void {
        // A sibling write in the SAME transaction: both must commit together.
        WebhookEvent::query()->create([
            'event_id' => (string) Str::ulid(),
            'app_id' => $app->id,
            'type' => 'record.updated',
            'schema_version' => WebhookEventEnvelope::SCHEMA_VERSION,
            'resource_type' => 'record',
            'resource_id' => '99',
            'occurred_at' => now(),
            'payload' => [],
        ]);

        recordEvent($outbox, $app->id, $eventId);
    });

    expect(WebhookEvent::query()->where('app_id', $app->id)->count())->toBe(2);
    $row = WebhookEvent::query()->where('event_id', $eventId)->first();
    expect($row)->not->toBeNull()
        ->and($row->schema_version)->toBe(WebhookEventEnvelope::SCHEMA_VERSION)
        ->and($row->resource_id)->toBe('3');
});

it('leaves no outbox row when the surrounding transaction rolls back', function (): void {
    $app = outboxApp();
    $outbox = new DatabaseWebhookOutbox();
    $eventId = (string) Str::ulid();

    try {
        DB::transaction(function () use ($outbox, $app, $eventId): void {
            recordEvent($outbox, $app->id, $eventId);
            throw new RuntimeException('force rollback after the outbox write');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect(WebhookEvent::query()->where('event_id', $eventId)->exists())->toBeFalse();
});

it('captures exactly one row when the same event id is recorded twice', function (): void {
    $app = outboxApp();
    $outbox = new DatabaseWebhookOutbox();
    $eventId = (string) Str::ulid();

    recordEvent($outbox, $app->id, $eventId);
    recordEvent($outbox, $app->id, $eventId);

    expect(WebhookEvent::query()->where('app_id', $app->id)->where('event_id', $eventId)->count())->toBe(1);
});

it('is a no-op when webhooks are unavailable', function (): void {
    config()->set('mozia.webhooks.available', false);
    $app = outboxApp();
    $outbox = new DatabaseWebhookOutbox();

    recordEvent($outbox, $app->id, (string) Str::ulid());

    expect(WebhookEvent::query()->where('app_id', $app->id)->exists())->toBeFalse();
});
