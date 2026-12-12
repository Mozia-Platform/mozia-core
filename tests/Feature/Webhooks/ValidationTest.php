<?php

/*
 * Webhooks §17 FormRequest validation: non-https URLs, unknown event types, a blocked destination,
 * and a collection_id from another app are all rejected with 422. WRITTEN under static-checks-only;
 * verified php -l.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Collections\app\Models\Collection;
use Tests\Feature\Webhooks\Support\WebhookTestSupport as S;

uses(RefreshDatabase::class);

beforeEach(fn () => S::bindFakeTransport());

it('rejects a non-https (http) url', function () {
    [$owner, $app] = S::ownedApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => 'http://example.com/hook',
            'events' => ['record.created'],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['url']);
});

it('rejects an unknown event type', function () {
    [$owner, $app] = S::ownedApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => 'https://example.com/hook',
            'events' => ['record.exploded'],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['events.0']);
});

it('rejects an empty events array', function () {
    [$owner, $app] = S::ownedApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => 'https://example.com/hook',
            'events' => [],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['events']);
});

it('rejects a destination the SSRF transport refuses', function () {
    [$owner, $app] = S::ownedApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => S::BLOCKED_HOST,
            'events' => ['record.created'],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['url']);
});

it('rejects a collection_id that belongs to another app', function () {
    [$owner, $app] = S::ownedApp();
    [, $other] = S::ownedApp();
    $foreignCollection = Collection::factory()->create(['app_id' => $other->id]);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => 'https://example.com/hook',
            'events' => ['record.created'],
            'collection_id' => $foreignCollection->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['collection_id']);
});

it('accepts a collection_id that belongs to this app', function () {
    [$owner, $app] = S::ownedApp();
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/webhooks", [
            'url' => 'https://example.com/hook',
            'events' => ['record.created'],
            'collection_id' => $collection->id,
        ])
        ->assertCreated();
});
