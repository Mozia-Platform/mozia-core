<?php

use App\Enums\AppKeyType;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Security\SensitiveDataRedactor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Services\AppKeyService;

/*
|--------------------------------------------------------------------------
| API keys P0: provisioning, hash-only storage, one-time values, rotation
|--------------------------------------------------------------------------
*/

function p0Owner(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    return [$user, $app];
}

function p0Collection(App $app, string $key): void
{
    test()->withHeaders(['X-Mozia-App-Key' => $key, 'Accept' => 'application/json'])
        ->getJson("/api/apps/{$app->id}/collections")
        ->assertOk();
}

// ── Provisioning ─────────────────────────────────────────────

test('creating an app provisions exactly one client key and returns its value once', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/apps', ['name' => 'P0 Provisioning'])
        ->assertCreated();

    $appId = $response->json('data.id');
    $initial = $response->json('data.initial_keys');

    expect($initial)->toHaveCount(1)
        ->and($initial[0]['key']['key_type'])->toBe('client_key')
        ->and($initial[0]['key']['name'])->toBe('Default client key')
        ->and($initial[0]['raw_key'])->toStartWith('mz_client_');

    $keys = AppKey::query()->where('app_id', $appId)->get();
    expect($keys)->toHaveCount(1)
        ->and($keys[0]->key_value)->toBeNull()
        ->and($keys[0]->key_hash)->toBe(hash('sha256', $initial[0]['raw_key']))
        ->and($keys[0]->key_hint)->toBe('mz_client_…'.substr($initial[0]['raw_key'], -4));

    // the value is never returned again
    $this->actingAs($user, 'sanctum')->getJson("/api/apps/{$appId}")
        ->assertOk()->assertJsonMissingPath('data.initial_keys');
    expect(json_encode($this->actingAs($user, 'sanctum')->getJson("/api/apps/{$appId}/keys")->json()))
        ->not->toContain($initial[0]['raw_key']);

    // and it works as a public key
    p0Collection(App::query()->find($appId), $initial[0]['raw_key']);
});

test('a server key is provisioned only when asked for', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson('/api/apps', ['name' => 'P0 With Server Key', 'with_server_key' => true])
        ->assertCreated();

    $types = collect($response->json('data.initial_keys'))->pluck('key.key_type')->all();
    expect($types)->toBe(['client_key', 'rest_api_key']);
    expect(AppKey::query()->where('app_id', $response->json('data.id'))->count())->toBe(2);
});

test('no master, webhook, file, dotnet, javascript or application id key is created implicitly', function () {
    [, $app] = p0Owner();

    expect($app->appKeys()->count())->toBe(0);
});

// ── Generation, names, storage ───────────────────────────────

test('a generated key carries its name, is stored as a hash only and is returned once', function () {
    [$user, $app] = p0Owner();

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'rest_api_key', 'name' => 'Production server'])
        ->assertCreated();

    $raw = $response->json('data.raw_key');
    expect($response->json('data.key.name'))->toBe('Production server')
        ->and($response->json('data.key.key_hint'))->toBe('mz_rest_…'.substr($raw, -4))
        ->and($response->json('data.key.hash_only'))->toBeTrue();

    $row = DB::table('app_keys')->where('id', $response->json('data.key.id'))->first();
    expect($row->key_value)->toBeNull()->and($row->key_hash)->toBe(hash('sha256', $raw));

    p0Collection($app, $raw);
});

test('the key name is validated', function () {
    [$user, $app] = p0Owner();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'rest_api_key', 'name' => str_repeat('x', 101)])
        ->assertStatus(422)->assertJsonValidationErrors('name');
});

test('several keys of one type are separate, named and all valid', function () {
    [$user, $app] = p0Owner();

    $a = $this->actingAs($user, 'sanctum')->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'rest_api_key', 'name' => 'Server A'])->json('data');
    $b = $this->actingAs($user, 'sanctum')->postJson("/api/apps/{$app->id}/keys", ['key_type' => 'rest_api_key', 'name' => 'Server B'])->json('data');

    expect($a['key']['id'])->not->toBe($b['key']['id'])
        ->and($a['key']['key_hint'])->not->toBe($b['key']['key_hint']);

    p0Collection($app, $a['raw_key']);
    p0Collection($app, $b['raw_key']);

    $listed = collect($this->actingAs($user, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->json('data'))
        ->where('key_type', 'rest_api_key')->pluck('name')->sort()->values()->all();
    expect($listed)->toBe(['Server A', 'Server B']);
});

test('the list never contains a key value', function () {
    [$user, $app] = p0Owner();
    $legacy = AppKey::factory()->legacyPlaintext()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $new = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    $json = json_encode($this->actingAs($user, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->json());

    expect($json)->not->toContain($legacy->rawKey)->not->toContain($new->rawKey)
        ->not->toContain('key_value')->not->toContain('key_hash');
});

// ── Legacy keys keep working ─────────────────────────────────

test('a pre-P0 key with plaintext and hash still authenticates and is marked legacy', function () {
    [$user, $app] = p0Owner();
    $legacy = AppKey::factory()->legacyPlaintext()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    p0Collection($app, $legacy->rawKey);

    $listed = collect($this->actingAs($user, 'sanctum')->getJson("/api/apps/{$app->id}/keys")->json('data'))->firstWhere('id', $legacy->id);
    expect($listed['hash_only'])->toBeFalse();
});

test('a pre-hash key with plaintext only still authenticates through the fallback', function () {
    [, $app] = p0Owner();
    $raw = AppKey::generateKeyValue(AppKeyType::JavascriptKey);
    DB::table('app_keys')->insert([
        'app_id' => $app->id, 'key_type' => 'javascript_key', 'key_value' => $raw, 'key_hash' => null,
        'is_revoked' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);

    p0Collection($app, $raw);
});

// ── Denials ──────────────────────────────────────────────────

test('a key of another app is refused', function () {
    [, $app] = p0Owner();
    [, $other] = p0Owner();
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $other->id]);

    $this->withHeaders(['X-Mozia-App-Key' => $key->rawKey, 'Accept' => 'application/json'])
        ->getJson("/api/apps/{$app->id}/collections")->assertStatus(403);
});

test('expired and revoked keys are refused', function () {
    [, $app] = p0Owner();
    $expired = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->expiresAt(now()->subMinute())->create(['app_id' => $app->id]);
    $revoked = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->revoked()->create(['app_id' => $app->id]);

    foreach ([$expired, $revoked] as $key) {
        $this->withHeaders(['X-Mozia-App-Key' => $key->rawKey, 'Accept' => 'application/json'])
            ->getJson("/api/apps/{$app->id}/collections")->assertStatus(401);
    }
});

test('the application id cannot be revoked or rotated', function () {
    [$user, $app] = p0Owner();
    $id = AppKey::factory()->ofType(AppKeyType::ApplicationId)->create(['app_id' => $app->id]);

    $this->actingAs($user, 'sanctum')->postJson("/api/apps/{$app->id}/keys/{$id->id}/revoke")->assertStatus(422);
    $this->actingAs($user, 'sanctum')->postJson("/api/apps/{$app->id}/keys/{$id->id}/regenerate")->assertStatus(422);
    expect($id->fresh()->is_revoked)->toBeFalse();
});

// ── Rotation ─────────────────────────────────────────────────

test('rotation invalidates the old key, returns the new value once and keeps the name', function () {
    [$user, $app] = p0Owner();
    $old = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id, 'name' => 'Production server']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/keys/{$old->id}/regenerate")->assertOk();

    $new = $response->json('data.raw_key');
    expect($new)->toStartWith('mz_rest_')->not->toBe($old->rawKey)
        ->and($response->json('data.key.name'))->toBe('Production server')
        ->and($old->fresh()->is_revoked)->toBeTrue();

    $this->withHeaders(['X-Mozia-App-Key' => $old->rawKey, 'Accept' => 'application/json'])
        ->getJson("/api/apps/{$app->id}/collections")->assertStatus(401);
    p0Collection($app, $new);
});

test('rotation is atomic: if the replacement cannot be created the old key stays valid', function () {
    [, $app] = p0Owner();
    $old = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $service = Mockery::mock(AppKeyService::class, [app(RealtimeSubscriptionManager::class)])
        ->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('issue')->andThrow(new RuntimeException('simulated failure'));

    expect(fn () => $service->regenerate($old))->toThrow(RuntimeException::class);

    expect($old->fresh()->is_revoked)->toBeFalse();
    expect(AppKey::query()->where('app_id', $app->id)->count())->toBe(1);
    p0Collection($app, $old->rawKey);
});

test('rotating an already rotated key is refused and creates nothing', function () {
    [$user, $app] = p0Owner();
    $old = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    $this->actingAs($user, 'sanctum')->postJson("/api/apps/{$app->id}/keys/{$old->id}/regenerate")->assertOk();
    $this->actingAs($user, 'sanctum')->postJson("/api/apps/{$app->id}/keys/{$old->id}/regenerate")->assertStatus(409);

    expect(AppKey::query()->where('app_id', $app->id)->count())->toBe(2)
        ->and(AppKey::query()->where('app_id', $app->id)->where('is_revoked', false)->count())->toBe(1);
});

test('rotation and revocation drop realtime subscriptions of the old key', function () {
    [, $app] = p0Owner();
    $rotated = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);
    $revoked = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    $manager = Mockery::mock(RealtimeSubscriptionManager::class);
    $manager->shouldReceive('removeByCredential')->twice()->withArgs(
        fn (RealtimeCredentialReference $ref) => in_array($ref->id, [$rotated->id, $revoked->id], true)
    );
    $service = new AppKeyService($manager);

    $service->regenerate($rotated);
    $service->revoke($revoked);
});

// ── last_used_at ─────────────────────────────────────────────

test('using a key on a data route records when it was last used, at most every few minutes', function () {
    [, $app] = p0Owner();
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    p0Collection($app, $key->rawKey);
    $first = $key->fresh()->last_used_at;
    expect($first)->not->toBeNull();

    p0Collection($app, $key->rawKey);
    expect($key->fresh()->last_used_at->equalTo($first))->toBeTrue();
});

// ── Secret leakage ───────────────────────────────────────────

test('the request-log redactor hides every key header and every key-shaped value', function () {
    $redactor = app(SensitiveDataRedactor::class);
    $out = $redactor->redact([
        'x-mozia-app-key' => ['mz_js_abc'],
        'note' => 'mz_file_'.str_repeat('a', 48),
        'raw_key' => 'whatever',
        'name' => 'Production server',
    ]);

    expect(json_encode($out))->not->toContain('mz_js_abc')->not->toContain('mz_file_')->not->toContain('whatever')
        ->and($out['name'])->toBe('Production server');
});

// ── Plaintext cleanup command (isolated test database only) ──

test('the purge command is a dry run unless forced and refuses without confirmation and a backup', function () {
    [, $app] = p0Owner();
    $legacy = AppKey::factory()->legacyPlaintext()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    $database = DB::connection()->getDatabaseName();

    $this->artisan('mozia:keys:purge-plaintext')->assertExitCode(0);
    expect($legacy->fresh()->key_value)->not->toBeNull();

    $this->artisan('mozia:keys:purge-plaintext', ['--force' => true, '--no-interaction' => true])->assertExitCode(1);
    $this->artisan('mozia:keys:purge-plaintext', ['--force' => true, '--confirm-database' => $database, '--no-interaction' => true])->assertExitCode(1);
    $this->artisan('mozia:keys:purge-plaintext', ['--force' => true, '--confirm-database' => $database, '--backup' => '/nonexistent', '--no-interaction' => true])->assertExitCode(1);

    expect($legacy->fresh()->key_value)->not->toBeNull();
});

test('the purge command clears verified plaintext, keeps mismatched rows and keys keep working', function () {
    [, $app] = p0Owner();
    $legacy = AppKey::factory()->legacyPlaintext()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);
    $broken = AppKey::factory()->legacyPlaintext()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);
    DB::table('app_keys')->where('id', $broken->id)->update(['key_hash' => str_repeat('0', 64)]);

    $backup = sys_get_temp_dir().'/mozia-p0-backup-'.uniqid();
    mkdir($backup);
    Artisan::command('mozia:backup-verify {backup}', fn () => 0); // stands in for a verified backup in this isolated test

    $this->artisan('mozia:keys:purge-plaintext', [
        '--force' => true, '--confirm-database' => DB::connection()->getDatabaseName(), '--backup' => $backup, '--no-interaction' => true,
    ])->assertExitCode(1); // 1 because one row was left for attention

    expect($legacy->fresh()->key_value)->toBeNull()
        ->and($broken->fresh()->key_value)->not->toBeNull();
    p0Collection($app, $legacy->rawKey);

    rmdir($backup);
});

// ── Who can receive an initial key ───────────────────────────

test('an unauthenticated app-creation request is refused and creates nothing', function () {
    $this->postJson('/api/apps', ['name' => 'P0 Anonymous'])->assertStatus(401);

    expect(App::query()->where('name', 'P0 Anonymous')->exists())->toBeFalse();
});

test('an app key, even a master key, cannot create apps or receive their initial keys', function () {
    [, $app] = p0Owner();
    $master = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $rest = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    foreach ([$master, $rest] as $key) {
        foreach (['X-Mozia-Api-Key', 'X-Mozia-App-Key'] as $header) {
            $response = $this->withHeaders([$header => $key->rawKey, 'Accept' => 'application/json'])
                ->postJson('/api/apps', ['name' => 'P0 Via '.$key->key_type->value.' '.$header]);

            expect($response->status())->toBeIn([401, 403])
                ->and($response->json('data.initial_keys'))->toBeNull();
        }
    }

    expect(App::query()->where('name', 'like', 'P0 Via %')->exists())->toBeFalse();
});
