<?php

use App\Enums\AppKeyType;
use App\Models\FunctionRevision;
use App\Models\MoziaFunction;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/**
 * Core 1.6.0 OSS Functions Runtime — control-plane qualification (no sandbox execution, so it runs on
 * every engine without Deno). Covers CRUD, immutable digest revisions, FAIL-CLOSED activation and
 * invocation (default config has no hardened isolation), capability + per-function authz, cross-app
 * isolation, and write-only encrypted secrets.
 */
beforeEach(function (): void {
    $owner = \App\Models\User::factory()->create();
    $this->fnApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->fnApp->users()->attach($owner->id, ['role' => 'admin']);

    $this->key = 'mz_fn_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $this->key,
        'key_hash' => AppKey::hashKeyValue($this->key), 'key_type' => AppKeyType::MasterKey, 'is_revoked' => false,
    ]);
    $this->pubKey = 'mz_pub_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $this->pubKey,
        'key_hash' => AppKey::hashKeyValue($this->pubKey), 'key_type' => AppKeyType::ClientKey, 'is_revoked' => false,
    ]);

    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.require_hardened_isolation', true); // fail-closed default
    $this->h = fn (?string $k = null): array => ['X-Mozia-Api-Key' => $k ?? $this->key];
});

it('creates, reads, updates and lists a function via a server key', function (): void {
    $create = $this->postJson("/api/apps/{$this->fnApp->id}/functions", [
        'name' => 'greeter', 'timeout_ms' => 3000, 'memory_mb' => 64, 'invoke_auth' => ['server'],
    ], ($this->h)());
    $create->assertStatus(201)->assertJsonPath('data.name', 'greeter')->assertJsonPath('data.active', false);

    $id = $create->json('data.id');
    $this->getJson("/api/apps/{$this->fnApp->id}/functions/{$id}", ($this->h)())->assertOk()->assertJsonPath('data.name', 'greeter');
    $this->patchJson("/api/apps/{$this->fnApp->id}/functions/{$id}", ['timeout_ms' => 9000], ($this->h)())
        ->assertOk()->assertJsonPath('data.timeout_ms', 9000);
    $this->getJson("/api/apps/{$this->fnApp->id}/functions", ($this->h)())->assertOk()->assertJsonCount(1, 'data');
});

it('rejects a duplicate function name', function (): void {
    $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'dup'], ($this->h)())->assertStatus(201);
    $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'dup'], ($this->h)())
        ->assertStatus(409)->assertJsonPath('error.code', 'FUNCTION_EXISTS');
});

it('stores immutable revisions keyed by sha256 digest and dedupes identical bytes', function (): void {
    $id = $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'rev'], ($this->h)())->json('data.id');
    $src = 'export default (i) => ({ ok: true });';

    $r1 = $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/revisions", ['source' => $src], ($this->h)());
    $r1->assertStatus(201)->assertJsonPath('data.revision', 1)->assertJsonPath('data.digest', hash('sha256', $src));

    $r2 = $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/revisions", ['source' => $src], ($this->h)());
    $r2->assertStatus(201)->assertJsonPath('data.revision', 1); // identical bytes → same revision

    $r3 = $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/revisions", ['source' => $src.'//x'], ($this->h)());
    $r3->assertStatus(201)->assertJsonPath('data.revision', 2);

    expect(FunctionRevision::query()->where('function_id', $id)->count())->toBe(2);
});

it('fails closed on activation when hardened isolation is unavailable', function (): void {
    $id = $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'fc'], ($this->h)())->json('data.id');
    $rev = $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/revisions", ['source' => 'export default () => 1;'], ($this->h)())->json('data.id');

    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/activate", ['revision_id' => $rev], ($this->h)())
        ->assertStatus(503)->assertJsonPath('error.code', 'FUNCTIONS_ISOLATION_UNAVAILABLE');

    expect(MoziaFunction::query()->find($id)->active)->toBeFalse();
});

it('fails closed on invocation when the runtime is unavailable', function (): void {
    $id = $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'nx'], ($this->h)())->json('data.id');
    config()->set('mozia.functions.available', false);

    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], ($this->h)())
        ->assertStatus(503)->assertJsonPath('error.code', 'FUNCTIONS_UNAVAILABLE');
});

it('denies a public client key from managing or invoking functions', function (): void {
    $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'x'], ($this->h)($this->pubKey))->assertStatus(403);

    $fn = MoziaFunction::query()->create(['app_id' => $this->fnApp->id, 'name' => 'y', 'active' => true, 'active_revision_id' => 1]);
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$fn->id}/invoke", ['input' => []], ($this->h)($this->pubKey))->assertStatus(403);
});

it('isolates functions across apps (cross-app id is not found)', function (): void {
    $otherOwner = \App\Models\User::factory()->create();
    $other = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherFn = MoziaFunction::query()->create(['app_id' => $other->id, 'name' => 'secret', 'active' => false]);

    $this->getJson("/api/apps/{$this->fnApp->id}/functions/{$otherFn->id}", ($this->h)())->assertNotFound();
    $this->patchJson("/api/apps/{$this->fnApp->id}/functions/{$otherFn->id}", ['timeout_ms' => 1000], ($this->h)())->assertNotFound();
});

it('stores secrets write-only and never returns the value', function (): void {
    $id = $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'sec'], ($this->h)())->json('data.id');

    $set = $this->putJson("/api/apps/{$this->fnApp->id}/functions/{$id}/secrets/API_TOKEN", ['value' => 'super-secret-123'], ($this->h)());
    $set->assertOk()->assertJsonPath('data.name', 'API_TOKEN')->assertJsonPath('data.secret_version', 1);
    expect($set->json('data'))->not->toHaveKey('value');

    $row = DB::table('function_secrets')->where('function_id', $id)->where('name', 'API_TOKEN')->first();
    expect($row->value)->not->toContain('super-secret-123'); // encrypted at rest

    $this->putJson("/api/apps/{$this->fnApp->id}/functions/{$id}/secrets/API_TOKEN", ['value' => 'rotated-456'], ($this->h)())
        ->assertOk()->assertJsonPath('data.secret_version', 2);

    $this->deleteJson("/api/apps/{$this->fnApp->id}/functions/{$id}/secrets/API_TOKEN", [], ($this->h)())->assertOk();
    expect(DB::table('function_secrets')->where('function_id', $id)->count())->toBe(0);
});

it('rejects invalid secret names', function (): void {
    $id = $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'sn'], ($this->h)())->json('data.id');
    $this->putJson("/api/apps/{$this->fnApp->id}/functions/{$id}/secrets/lower-case", ['value' => 'v'], ($this->h)())
        ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_SECRET_NAME');
});

it('enforces source size limits on deploy', function (): void {
    config()->set('mozia.functions.max_source_bytes', 64);
    $id = $this->postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'big'], ($this->h)())->json('data.id');
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/revisions", ['source' => str_repeat('x', 128)], ($this->h)())
        ->assertStatus(422)->assertJsonPath('error.code', 'SOURCE_TOO_LARGE');
});
