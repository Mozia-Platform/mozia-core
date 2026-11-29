<?php

use App\Contracts\QuotaUsageTrackerInterface;
use App\Events\RecordCreated;
use App\Events\RecordDeleted;
use App\Events\RecordUpdated;
use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use App\Models\RecordVersion;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;

/**
 * FIX-01 / RISK-1. Cloud Code execution is disabled platform-wide. A collection with an
 * *active* hook therefore cannot have that hook run, and the operation must fail before
 * anything is persisted, broadcast or metered — not after. These tests assert the absence
 * of each externally visible side effect, not just the exception.
 */
function hookIntegrityContext(string $collectionName = 'orders'): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => $collectionName,
        'schema' => null,
    ]);

    return [$user, $app, $collection];
}

function activateHook(App $app, Collection $collection, string $eventType, bool $active = true): CloudHook
{
    $functionName = 'fn_'.$eventType.'_'.$collection->id;

    CloudFunction::query()->firstOrCreate(
        ['app_id' => $app->id, 'name' => $functionName],
        ['code' => 'return $params;'],
    );

    return CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => $eventType,
        'function_name' => $functionName,
        'active' => $active,
    ]);
}

// --- create: no persisted record, no event, no usage increment ---

test('create with an active afterSave hook persists nothing, emits nothing and meters nothing', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();
    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    $this->mock(QuotaUsageTrackerInterface::class)
        ->shouldNotReceive('incrementRecordWriteCount');

    expect(fn () => app(RecordService::class)->create($app, $collection, ['data' => ['title' => 'Order 1']]))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);

    expect(Record::query()->where('app_id', $app->id)->count())->toBe(0);
    Event::assertNotDispatched(RecordCreated::class);
});

test('create with an active beforeSave hook persists nothing, emits nothing and meters nothing', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();
    activateHook($app, $collection, CloudHook::EVENT_BEFORE_SAVE);

    $this->mock(QuotaUsageTrackerInterface::class)
        ->shouldNotReceive('incrementRecordWriteCount');

    expect(fn () => app(RecordService::class)->create($app, $collection, ['data' => ['title' => 'Order 1']]))
        ->toThrow(CloudCodeDisabledException::class);

    expect(Record::query()->where('app_id', $app->id)->count())->toBe(0);
    Event::assertNotDispatched(RecordCreated::class);
});

// --- update: record left byte-identical, no event ---

test('update with an active afterSave hook leaves the stored record unchanged', function (): void {
    Event::fake();
    [$user, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'original', 'status' => 'open'],
    ]);

    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    expect(fn () => app(RecordService::class)->update(
        $record, ['data' => ['title' => 'mutated']], $user, $app, $collection,
    ))->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);

    expect($record->fresh()->data)->toBe(['title' => 'original', 'status' => 'open']);
    Event::assertNotDispatched(RecordUpdated::class);
});

test('update with an active beforeSave hook leaves the stored record unchanged', function (): void {
    Event::fake();
    [$user, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'original'],
    ]);

    activateHook($app, $collection, CloudHook::EVENT_BEFORE_SAVE);

    expect(fn () => app(RecordService::class)->update(
        $record, ['data' => ['title' => 'mutated']], $user, $app, $collection,
    ))->toThrow(CloudCodeDisabledException::class);

    expect($record->fresh()->data)->toBe(['title' => 'original']);
    Event::assertNotDispatched(RecordUpdated::class);
});

test('update resolves the app and collection from the record when they are not passed', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'original'],
    ]);

    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    expect(fn () => app(RecordService::class)->update($record, ['data' => ['title' => 'mutated']]))
        ->toThrow(CloudCodeDisabledException::class);

    expect($record->fresh()->data)->toBe(['title' => 'original']);
});

// --- delete: record survives, no event ---

test('delete with an active afterDelete hook leaves the record in place and emits nothing', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    activateHook($app, $collection, CloudHook::EVENT_AFTER_DELETE);

    expect(fn () => app(RecordService::class)->delete($record))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
    Event::assertNotDispatched(RecordDeleted::class);
});

test('delete with an active beforeDelete hook leaves the record in place and emits nothing', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    activateHook($app, $collection, CloudHook::EVENT_BEFORE_DELETE);

    expect(fn () => app(RecordService::class)->delete($record))
        ->toThrow(CloudCodeDisabledException::class);

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
    Event::assertNotDispatched(RecordDeleted::class);
});

// --- retries must not accumulate partial state ---

test('repeated failed creates leave no records and succeed exactly once after the hook is deactivated', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();
    $hook = activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    $service = app(RecordService::class);

    foreach (range(1, 5) as $attempt) {
        expect(fn () => $service->create($app, $collection, ['data' => ['attempt' => $attempt]]))
            ->toThrow(CloudCodeDisabledException::class);
    }

    expect(Record::query()->where('app_id', $app->id)->count())->toBe(0);
    Event::assertNotDispatched(RecordCreated::class);

    $hook->update(['active' => false]);

    $service->create($app, $collection, ['data' => ['attempt' => 'final']]);

    expect(Record::query()->where('app_id', $app->id)->count())->toBe(1);
    Event::assertDispatched(RecordCreated::class, 1);
});

test('repeated failed deletes never remove the record', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    activateHook($app, $collection, CloudHook::EVENT_AFTER_DELETE);
    $service = app(RecordService::class);

    foreach (range(1, 3) as $ignored) {
        expect(fn () => $service->delete($record))->toThrow(CloudCodeDisabledException::class);
    }

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
    Event::assertNotDispatched(RecordDeleted::class);
});

// --- legitimate operations are preserved ---

test('records without hooks are created, updated and deleted normally', function (): void {
    Event::fake();
    [$user, $app, $collection] = hookIntegrityContext();

    $tracker = $this->mock(QuotaUsageTrackerInterface::class);
    $tracker->shouldReceive('incrementRecordWriteCount')->once();

    $service = app(RecordService::class);

    $record = $service->create($app, $collection, ['data' => ['title' => 'fine']]);
    expect($record->exists)->toBeTrue();
    Event::assertDispatched(RecordCreated::class, 1);

    $updated = $service->update($record, ['data' => ['title' => 'still fine']], $user, $app, $collection);
    expect($updated->data['title'])->toBe('still fine');
    Event::assertDispatched(RecordUpdated::class, 1);

    expect($service->delete($updated))->toBeTrue();
    expect(Record::query()->whereKey($record->id)->exists())->toBeFalse();
    Event::assertDispatched(RecordDeleted::class, 1);
});

test('inactive hooks do not block any operation', function (): void {
    Event::fake();
    [$user, $app, $collection] = hookIntegrityContext();

    activateHook($app, $collection, CloudHook::EVENT_BEFORE_SAVE, active: false);
    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE, active: false);
    activateHook($app, $collection, CloudHook::EVENT_BEFORE_DELETE, active: false);
    activateHook($app, $collection, CloudHook::EVENT_AFTER_DELETE, active: false);

    $service = app(RecordService::class);

    $record = $service->create($app, $collection, ['data' => ['title' => 'ok']]);
    $service->update($record, ['data' => ['title' => 'ok 2']], $user, $app, $collection);

    expect($service->delete($record->fresh()))->toBeTrue();
});

test('an active hook on one collection does not block writes to another', function (): void {
    Event::fake();
    [, $app, $guarded] = hookIntegrityContext('guarded');
    $open = Collection::factory()->create(['app_id' => $app->id, 'name' => 'open', 'schema' => null]);

    activateHook($app, $guarded, CloudHook::EVENT_AFTER_SAVE);

    $service = app(RecordService::class);

    $record = $service->create($app, $open, ['data' => ['title' => 'unaffected']]);
    expect($record->exists)->toBeTrue();

    expect(fn () => $service->create($app, $guarded, ['data' => ['title' => 'blocked']]))
        ->toThrow(CloudCodeDisabledException::class);

    expect(Record::query()->where('collection_id', $guarded->id)->count())->toBe(0);
});

test('a delete hook does not block creates and a save hook does not block deletes', function (): void {
    Event::fake();
    [, $app, $collection] = hookIntegrityContext();

    activateHook($app, $collection, CloudHook::EVENT_AFTER_DELETE);

    $service = app(RecordService::class);

    // afterDelete is active; create must still work.
    $record = $service->create($app, $collection, ['data' => ['title' => 'creatable']]);
    expect($record->exists)->toBeTrue();

    // Swap: only a save hook is active; delete must work.
    CloudHook::query()->where('app_id', $app->id)->delete();
    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    expect($service->delete($record))->toBeTrue();
});

// --- cross-tenant scoping ---

test('an active hook in one app does not block writes in another app', function (): void {
    Event::fake();
    [, $appA, $collectionA] = hookIntegrityContext();
    [, $appB, $collectionB] = hookIntegrityContext();

    activateHook($appA, $collectionA, CloudHook::EVENT_AFTER_SAVE);

    $service = app(RecordService::class);

    $record = $service->create($appB, $collectionB, ['data' => ['title' => 'other tenant']]);
    expect($record->exists)->toBeTrue();

    expect(fn () => $service->create($appA, $collectionA, ['data' => ['title' => 'blocked']]))
        ->toThrow(CloudCodeDisabledException::class);

    expect(Record::query()->where('app_id', $appA->id)->count())->toBe(0);
    expect(Record::query()->where('app_id', $appB->id)->count())->toBe(1);
});

test('an ACL-only update is guarded even though it carries no data key', function (): void {
    Event::fake();
    [$user, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'acl' => null,
    ]);

    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    expect(fn () => app(RecordService::class)->update(
        $record, ['acl' => ['read' => ['users' => [$user->id]]]], $user, $app, $collection,
    ))->toThrow(CloudCodeDisabledException::class);

    expect($record->fresh()->acl)->toBeNull();
});

// --- HTTP surface: every write verb, with the real listener chain live ---

test('POST returns 503 CLOUD_CODE_DISABLED and leaves no record, version or event behind', function (): void {
    [$user, $app, $collection] = hookIntegrityContext();
    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'via http'],
        ]);

    $response->assertStatus(503)
        ->assertJson(['success' => false, 'code' => CloudCodeDisabledException::ERROR_CODE]);

    // Scoped to this test's app: the table is shared, and rows committed outside a test
    // transaction elsewhere (the two-connection race tests) are not this write's versions.
    expect(Record::query()->where('app_id', $app->id)->count())->toBe(0);
    expect(RecordVersion::query()->where('app_id', $app->id)->count())->toBe(0);
});

test('PUT returns 503 CLOUD_CODE_DISABLED and leaves the record and its version history untouched', function (): void {
    [$user, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'original'],
    ]);

    $versionsBefore = RecordVersion::query()->where('app_id', $app->id)->count();
    activateHook($app, $collection, CloudHook::EVENT_AFTER_SAVE);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'mutated'],
        ]);

    $response->assertStatus(503)
        ->assertJson(['success' => false, 'code' => CloudCodeDisabledException::ERROR_CODE]);

    expect($record->fresh()->data)->toBe(['title' => 'original']);
    expect(RecordVersion::query()->where('app_id', $app->id)->count())->toBe($versionsBefore);
});

test('PATCH returns 503 CLOUD_CODE_DISABLED and leaves the record untouched', function (): void {
    [$user, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'original'],
    ]);

    activateHook($app, $collection, CloudHook::EVENT_BEFORE_SAVE);

    $this->actingAs($user, 'sanctum')
        ->patchJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}", [
            'data' => ['title' => 'mutated'],
        ])
        ->assertStatus(503)
        ->assertJson(['success' => false, 'code' => CloudCodeDisabledException::ERROR_CODE]);

    expect($record->fresh()->data)->toBe(['title' => 'original']);
});

test('DELETE returns 503 CLOUD_CODE_DISABLED and leaves the record in place', function (): void {
    [$user, $app, $collection] = hookIntegrityContext();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    activateHook($app, $collection, CloudHook::EVENT_AFTER_DELETE);

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$record->id}")
        ->assertStatus(503)
        ->assertJson(['success' => false, 'code' => CloudCodeDisabledException::ERROR_CODE]);

    expect(Record::query()->whereKey($record->id)->exists())->toBeTrue();
});

test('the whole write surface still works when no hook is active', function (): void {
    [$user, $app, $collection] = hookIntegrityContext();

    $created = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/collections/{$collection->id}/records", [
            'data' => ['title' => 'fine'],
        ])->assertCreated()->json('data.id');

    $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$created}", [
            'data' => ['title' => 'still fine'],
        ])->assertOk();

    $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/collections/{$collection->id}/records/{$created}")
        ->assertOk();

    expect(Record::query()->whereKey($created)->exists())->toBeFalse();
});
