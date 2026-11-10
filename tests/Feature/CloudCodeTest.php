<?php

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use App\Models\User;
use App\Services\CloudCode\CloudFunctionRunner;
use App\Services\CloudCode\HookExecutor;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

function cloudContext(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => null,
    ]);

    return [$user, $app, $collection];
}

// --- Cloud Function API ---

// REL-06: nothing can run a function, so creating or editing one is refused (it used to
// answer 201/200 for code that could never execute).
test('creating a cloud function is refused and stores nothing', function () {
    [$user, $app] = cloudContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions", [
            'name' => 'greet',
            'code' => 'return "Hello, " . ($params["name"] ?? "World");',
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
    expect(CloudFunction::query()->where('app_id', $app->id)->exists())->toBeFalse();
});

test('list cloud functions', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn1',
        'code' => 'return 1;',
    ]);
    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn2',
        'code' => 'return 2;',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/functions");

    $response->assertOk();
    expect(count($response->json('data')))->toBe(2);
});

test('cloud function invocation is disabled', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'add',
        'code' => 'return ($params["a"] ?? 0) + ($params["b"] ?? 0);',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions/add", [
            'params' => ['a' => 10, 'b' => 20],
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
});

test('disabled invocation does not disclose whether a function exists', function () {
    [$user, $app] = cloudContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions/nonexistent", [
            'params' => [],
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
});

test('inactive cloud function invocation is also disabled', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'disabled',
        'code' => 'return 42;',
        'active' => false,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions/disabled", [
            'params' => [],
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
});

test('updating a cloud function is refused and leaves it unchanged', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'greet',
        'code' => 'return "Hi";',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/functions/greet", [
            'code' => 'return "Hello, " . ($params["name"] ?? "World");',
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);

    $fn = CloudFunction::query()->where('app_id', $app->id)->where('name', 'greet')->first();
    expect($fn->code)->toBe('return "Hi";');
});

test('update nonexistent function returns 404', function () {
    [$user, $app] = cloudContext();

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/functions/nonexistent", [
            'code' => 'return 1;',
        ]);

    $response->assertNotFound();
});

test('creating a function with a taken name is refused the same way', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'duplicate',
        'code' => 'return 1;',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions", [
            'name' => 'duplicate',
            'code' => 'return 2;',
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
    expect(CloudFunction::query()->where('app_id', $app->id)->value('code'))->toBe('return 1;');
});

test('disabled invocation never compiles invalid stored source', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'broken',
        'code' => 'return ;;;invalid code;',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions/broken", [
            'params' => [],
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
});

test('disabled invocation never exposes function context', function () {
    [$user, $app] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'context_check',
        'code' => 'return ["app_id" => $context["app_id"], "fn" => $context["function_name"]];',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/functions/context_check", [
            'params' => [],
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE)
        ->assertJsonMissingPath('data.result');
});

// --- CloudFunctionRunner Unit Tests ---

test('runner refuses simple PHP code', function () {
    $runner = app(CloudFunctionRunner::class);

    $function = new CloudFunction;
    $function->app_id = 1;
    $function->name = 'test';
    $function->code = 'return $params["x"] * 2;';
    $function->active = true;
    $function->timeout = 5;
    $function->memory_limit = 256;

    $result = $runner->execute($function, ['x' => 21]);

    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe(CloudCodeDisabledException::ERROR_CODE);
});

test('runner returns the same disabled result for inactive functions', function () {
    $runner = app(CloudFunctionRunner::class);

    $function = new CloudFunction;
    $function->active = false;

    $result = $runner->execute($function);
    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe(CloudCodeDisabledException::ERROR_CODE);
});

test('runner does not compile stored exception source', function () {
    $runner = app(CloudFunctionRunner::class);

    $function = new CloudFunction;
    $function->app_id = 1;
    $function->name = 'failing';
    $function->code = 'throw new \RuntimeException("User error");';
    $function->active = true;
    $function->timeout = 5;
    $function->memory_limit = 256;

    $result = $runner->execute($function);

    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe(CloudCodeDisabledException::ERROR_CODE)
        ->and($result['error'])->not->toContain('User error');
});

test('runner does not execute string manipulation source', function () {
    $runner = app(CloudFunctionRunner::class);

    $function = new CloudFunction;
    $function->app_id = 1;
    $function->name = 'string_fn';
    $function->code = 'return strtoupper($params["name"]);';
    $function->active = true;
    $function->timeout = 5;
    $function->memory_limit = 256;

    $result = $runner->execute($function, ['name' => 'mozia']);

    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe(CloudCodeDisabledException::ERROR_CODE);
});

test('runner does not execute array operation source', function () {
    $runner = app(CloudFunctionRunner::class);

    $function = new CloudFunction;
    $function->app_id = 1;
    $function->name = 'array_fn';
    $function->code = 'return array_map(fn($x) => $x * 2, $params["items"]);';
    $function->active = true;
    $function->timeout = 5;
    $function->memory_limit = 256;

    $result = $runner->execute($function, ['items' => [1, 2, 3]]);

    expect($result['success'])->toBeFalse()
        ->and($result['code'])->toBe(CloudCodeDisabledException::ERROR_CODE);
});

// --- Cloud Hooks ---

// REL-06: an active hook could not run; it would only block its collection's writes.
test('creating a cloud hook is refused and stores nothing', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'validateOrder',
        'code' => 'return $params["data"];',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/hooks", [
            'collection_id' => $collection->id,
            'event_type' => 'beforeSave',
            'function_name' => 'validateOrder',
        ]);

    $response->assertStatus(503)
        ->assertJsonPath('code', CloudCodeDisabledException::ERROR_CODE);
    expect(CloudHook::query()->where('app_id', $app->id)->exists())->toBeFalse();
});

test('create hook for nonexistent function returns 404', function () {
    [$user, $app, $collection] = cloudContext();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/hooks", [
            'collection_id' => $collection->id,
            'event_type' => 'beforeSave',
            'function_name' => 'nonexistent_fn',
        ]);

    $response->assertNotFound();
});

test('create hook with invalid event_type fails validation', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn1',
        'code' => 'return true;',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/hooks", [
            'collection_id' => $collection->id,
            'event_type' => 'invalidEvent',
            'function_name' => 'fn1',
        ]);

    $response->assertUnprocessable();
});

test('list hooks for app', function () {
    [$user, $app, $collection] = cloudContext();

    $fn = CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'hook_fn',
        'code' => 'return true;',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => 'afterSave',
        'function_name' => 'hook_fn',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/hooks");

    $response->assertOk();
    expect(count($response->json('data')))->toBe(1);
});

test('update an inactive cloud hook', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn1',
        'code' => 'return true;',
    ]);
    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn2',
        'code' => 'return true;',
    ]);

    // REL-06: an inactive hook may still be edited; re-pointing an ACTIVE one is refused.
    $hook = CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => 'beforeSave',
        'function_name' => 'fn1',
        'active' => false,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/hooks/{$hook->id}", [
            'event_type' => 'afterSave',
            'function_name' => 'fn2',
        ]);

    $response->assertOk();
    expect($response->json('data.event_type'))->toBe('afterSave');
    expect($response->json('data.function_name'))->toBe('fn2');

    $hook->refresh();
    expect($hook->event_type)->toBe('afterSave');
    expect($hook->function_name)->toBe('fn2');
});

test('update hook with nonexistent function returns 404', function () {
    [$user, $app, $collection] = cloudContext();

    $hook = CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => 'beforeSave',
        'function_name' => 'fn1',
    ]);
    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'fn1',
        'code' => 'return true;',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->putJson("/api/apps/{$app->id}/hooks/{$hook->id}", [
            'function_name' => 'nonexistent',
        ]);

    $response->assertNotFound();
});

test('delete a cloud hook', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'hook_fn',
        'code' => 'return true;',
    ]);

    $hook = CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => 'afterSave',
        'function_name' => 'hook_fn',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/hooks/{$hook->id}");

    $response->assertOk();
    expect($response->json('message'))->toContain('deleted');

    $this->assertDatabaseMissing('cloud_hooks', ['id' => $hook->id]);
});

test('delete hook from another app returns 404', function () {
    $user = \App\Models\User::factory()->create();
    $app = \Modules\Apps\app\Models\App::factory()->create();
    $otherApp = \Modules\Apps\app\Models\App::factory()->create();
    $collection = \Modules\Collections\app\Models\Collection::factory()->create(['app_id' => $otherApp->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $hook = CloudHook::query()->create([
        'app_id' => $otherApp->id,
        'collection_id' => $collection->id,
        'event_type' => 'beforeSave',
        'function_name' => 'fn1',
    ]);
    CloudFunction::query()->create([
        'app_id' => $otherApp->id,
        'name' => 'fn1',
        'code' => 'return true;',
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/hooks/{$hook->id}");

    $response->assertNotFound();
    $this->assertDatabaseHas('cloud_hooks', ['id' => $hook->id]);
});

// --- Hook Executor ---

test('hook executor blocks active beforeSave hooks', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'addTimestamp',
        'code' => '$data = $params["data"]; $data["processed"] = true; return $data;',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => 'addTimestamp',
    ]);

    $executor = app(HookExecutor::class);
    expect(fn () => $executor->execute($app, $collection, CloudHook::EVENT_BEFORE_SAVE, ['title' => 'Test']))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);
});

test('hook executor blocks failing source before it is compiled', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'failHook',
        'code' => 'throw new \RuntimeException("Validation failed");',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => 'failHook',
    ]);

    $executor = app(HookExecutor::class);

    expect(fn () => $executor->execute($app, $collection, CloudHook::EVENT_BEFORE_SAVE, ['data' => 'test']))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);
});

test('hook executor skips inactive hooks', function () {
    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'inactiveFn',
        'code' => 'return ["modified" => true];',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => 'inactiveFn',
        'active' => false,
    ]);

    $executor = app(HookExecutor::class);
    $result = $executor->execute($app, $collection, CloudHook::EVENT_BEFORE_SAVE, ['original' => true]);

    expect($result)->toBe(['original' => true]);
});

test('hook executor returns original data when no hooks exist', function () {
    [$user, $app, $collection] = cloudContext();

    $executor = app(HookExecutor::class);
    $data = ['title' => 'Untouched'];

    $result = $executor->execute($app, $collection, CloudHook::EVENT_BEFORE_SAVE, $data);

    expect($result)->toBe($data);
});

test('hook executor hasHooks returns correct boolean', function () {
    [$user, $app, $collection] = cloudContext();

    $executor = app(HookExecutor::class);

    expect($executor->hasHooks($app->id, $collection->id, 'beforeSave'))->toBeFalse();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'checkFn',
        'code' => 'return true;',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => 'checkFn',
    ]);

    expect($executor->hasHooks($app->id, $collection->id, 'beforeSave'))->toBeTrue();
    expect($executor->hasHooks($app->id, $collection->id, 'afterDelete'))->toBeFalse();
});

// --- Hooks Integration with RecordService ---

test('record creation is blocked when an active beforeSave hook exists', function () {
    Event::fake();

    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'enrichOrder',
        'code' => '$data = $params["data"]; $data["enriched"] = true; return $data;',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => 'enrichOrder',
    ]);

    $service = app(\Modules\Records\app\Services\RecordService::class);
    expect(fn () => $service->create($app, $collection, ['data' => ['title' => 'Order 1']]))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);

    expect(Record::query()->where('app_id', $app->id)->count())->toBe(0);
});

test('record creation fails closed when an active afterSave hook exists', function () {
    Event::fake();

    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'logAfterSave',
        'code' => 'return ["logged" => true];',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_AFTER_SAVE,
        'function_name' => 'logAfterSave',
    ]);

    $service = app(\Modules\Records\app\Services\RecordService::class);
    expect(fn () => $service->create($app, $collection, ['data' => ['title' => 'Test']]))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);
});

test('record deletion is blocked when an active beforeDelete hook exists', function () {
    Event::fake();

    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'validateDelete',
        'code' => 'return true;',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_DELETE,
        'function_name' => 'validateDelete',
    ]);

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $service = app(\Modules\Records\app\Services\RecordService::class);
    expect(fn () => $service->delete($record))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);

    expect($record->fresh())->not->toBeNull();
});

test('beforeSave hook source remains stored but cannot run', function () {
    Event::fake();

    [$user, $app, $collection] = cloudContext();

    CloudFunction::query()->create([
        'app_id' => $app->id,
        'name' => 'rejectOrder',
        'code' => 'throw new \RuntimeException("Order rejected");',
    ]);

    CloudHook::query()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => 'rejectOrder',
    ]);

    $service = app(\Modules\Records\app\Services\RecordService::class);

    expect(fn () => $service->create($app, $collection, ['data' => ['title' => 'Bad']]))
        ->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);

    expect(Record::query()->where('app_id', $app->id)->count())->toBe(0);
});
