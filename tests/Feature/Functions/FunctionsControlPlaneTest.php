<?php

use App\Enums\AppKeyType;
use App\Models\FunctionRevision;
use App\Models\MoziaFunction;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Tests\TestCase;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(TestCase::class, Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * Core 1.6.0 OSS Functions Runtime — control-plane qualification (no sandbox execution, so it runs on
 * every engine without Deno). Covers CRUD, immutable digest revisions, FAIL-CLOSED activation and
 * invocation (default config has no hardened isolation), capability + per-function authz, cross-app
 * isolation, and write-only secrets.
 */
function fnServerKey(App $app): string
{
    $raw = 'mz_fn_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $app->id,
        'key_value' => $raw,
        'key_hash' => AppKey::hashKeyValue($raw),
        'key_type' => AppKeyType::MasterKey,
        'is_revoked' => false,
    ]);

    return $raw;
}

function fnPublicKey(App $app): string
{
    $raw = 'mz_pub_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $app->id,
        'key_value' => $raw,
        'key_hash' => AppKey::hashKeyValue($raw),
        'key_type' => AppKeyType::ClientKey,
        'is_revoked' => false,
    ]);

    return $raw;
}

beforeEach(function (): void {
    [$this->owner, $this->app] = (function () {
        $owner = \App\Models\User::factory()->create();
        $app = App::factory()->create(['owner_id' => $owner->id]);
        $app->users()->attach($owner->id, ['role' => 'admin']);

        return [$owner, $app];
    })();
    $this->key = fnServerKey($this->app);
    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.require_hardened_isolation', true); // fail-closed default
});

function hdr(string $key): array
{
    return ['X-Mozia-Api-Key' => $key];
}

it('creates, reads, updates and lists a function via a server key', function (): void {
    $create = postJson("/api/apps/{$this->app->id}/functions", [
        'name' => 'greeter', 'timeout_ms' => 3000, 'memory_mb' => 64, 'invoke_auth' => ['server'],
    ], hdr($this->key));
    $create->assertStatus(201)->assertJsonPath('data.name', 'greeter')->assertJsonPath('data.active', false);

    $id = $create->json('data.id');
    getJson("/api/apps/{$this->app->id}/functions/{$id}", hdr($this->key))->assertOk()->assertJsonPath('data.name', 'greeter');
    patchJson("/api/apps/{$this->app->id}/functions/{$id}", ['timeout_ms' => 9000], hdr($this->key))
        ->assertOk()->assertJsonPath('data.timeout_ms', 9000);
    getJson("/api/apps/{$this->app->id}/functions", hdr($this->key))->assertOk()->assertJsonCount(1, 'data');
});

it('rejects a duplicate function name', function (): void {
    postJson("/api/apps/{$this->app->id}/functions", ['name' => 'dup'], hdr($this->key))->assertStatus(201);
    postJson("/api/apps/{$this->app->id}/functions", ['name' => 'dup'], hdr($this->key))
        ->assertStatus(409)->assertJsonPath('error.code', 'FUNCTION_EXISTS');
});

it('stores immutable revisions keyed by sha256 digest and dedupes identical bytes', function (): void {
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'rev'], hdr($this->key))->json('data.id');
    $src = 'export default (i) => ({ ok: true });';

    $r1 = postJson("/api/apps/{$this->app->id}/functions/{$id}/revisions", ['source' => $src], hdr($this->key));
    $r1->assertStatus(201)->assertJsonPath('data.revision', 1)->assertJsonPath('data.digest', hash('sha256', $src));

    // Identical bytes → same revision (idempotent), no new row.
    $r2 = postJson("/api/apps/{$this->app->id}/functions/{$id}/revisions", ['source' => $src], hdr($this->key));
    $r2->assertStatus(201)->assertJsonPath('data.revision', 1);

    // Different bytes → revision 2.
    $r3 = postJson("/api/apps/{$this->app->id}/functions/{$id}/revisions", ['source' => $src.'//x'], hdr($this->key));
    $r3->assertStatus(201)->assertJsonPath('data.revision', 2);

    expect(FunctionRevision::query()->where('function_id', $id)->count())->toBe(2);
});

it('fails closed on activation when hardened isolation is unavailable', function (): void {
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'fc'], hdr($this->key))->json('data.id');
    $rev = postJson("/api/apps/{$this->app->id}/functions/{$id}/revisions", ['source' => 'export default () => 1;'], hdr($this->key))->json('data.id');

    // Default config requires hardened isolation; the macOS/test host has none → refuse.
    postJson("/api/apps/{$this->app->id}/functions/{$id}/activate", ['revision_id' => $rev], hdr($this->key))
        ->assertStatus(503)->assertJsonPath('error.code', 'FUNCTIONS_ISOLATION_UNAVAILABLE');

    expect(MoziaFunction::query()->find($id)->active)->toBeFalse();
});

it('fails closed on invocation when the runtime is unavailable', function (): void {
    config()->set('mozia.functions.available', false);
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'nx'], hdr($this->key));
    // create is also gated by availability? No — definitions are manageable; invocation is the gate.
    config()->set('mozia.functions.available', true);
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'nx2'], hdr($this->key))->json('data.id');
    config()->set('mozia.functions.available', false);

    postJson("/api/apps/{$this->app->id}/functions/{$id}/invoke", ['input' => []], hdr($this->key))
        ->assertStatus(503)->assertJsonPath('error.code', 'FUNCTIONS_UNAVAILABLE');
});

it('denies a public client key from managing or invoking functions', function (): void {
    $pub = fnPublicKey($this->app);
    postJson("/api/apps/{$this->app->id}/functions", ['name' => 'x'], hdr($pub))->assertStatus(403);

    $fn = MoziaFunction::query()->create(['app_id' => $this->app->id, 'name' => 'y', 'active' => true, 'active_revision_id' => 1]);
    postJson("/api/apps/{$this->app->id}/functions/{$fn->id}/invoke", ['input' => []], hdr($pub))->assertStatus(403);
});

it('isolates functions across apps (cross-app id is not found)', function (): void {
    $otherOwner = \App\Models\User::factory()->create();
    $other = App::factory()->create(['owner_id' => $otherOwner->id]);
    $otherFn = MoziaFunction::query()->create(['app_id' => $other->id, 'name' => 'secret', 'active' => false]);

    getJson("/api/apps/{$this->app->id}/functions/{$otherFn->id}", hdr($this->key))->assertNotFound();
    patchJson("/api/apps/{$this->app->id}/functions/{$otherFn->id}", ['timeout_ms' => 1000], hdr($this->key))->assertNotFound();
});

it('stores secrets write-only and never returns the value', function (): void {
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'sec'], hdr($this->key))->json('data.id');

    $set = putJson("/api/apps/{$this->app->id}/functions/{$id}/secrets/API_TOKEN", ['value' => 'super-secret-123'], hdr($this->key));
    $set->assertOk()->assertJsonPath('data.name', 'API_TOKEN')->assertJsonPath('data.secret_version', 1);
    expect($set->json('data'))->not->toHaveKey('value');

    // The value is encrypted at rest (not plaintext in the DB).
    $row = DB::table('function_secrets')->where('function_id', $id)->where('name', 'API_TOKEN')->first();
    expect($row->value)->not->toContain('super-secret-123');

    // Rotating bumps the version.
    putJson("/api/apps/{$this->app->id}/functions/{$id}/secrets/API_TOKEN", ['value' => 'rotated-456'], hdr($this->key))
        ->assertOk()->assertJsonPath('data.secret_version', 2);

    deleteJson("/api/apps/{$this->app->id}/functions/{$id}/secrets/API_TOKEN", [], hdr($this->key))->assertOk();
    expect(DB::table('function_secrets')->where('function_id', $id)->count())->toBe(0);
});

it('rejects invalid secret names', function (): void {
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'sn'], hdr($this->key))->json('data.id');
    putJson("/api/apps/{$this->app->id}/functions/{$id}/secrets/lower-case", ['value' => 'v'], hdr($this->key))
        ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_SECRET_NAME');
});

it('enforces source size limits on deploy', function (): void {
    config()->set('mozia.functions.max_source_bytes', 64);
    $id = postJson("/api/apps/{$this->app->id}/functions", ['name' => 'big'], hdr($this->key))->json('data.id');
    postJson("/api/apps/{$this->app->id}/functions/{$id}/revisions", ['source' => str_repeat('x', 128)], hdr($this->key))
        ->assertStatus(422)->assertJsonPath('error.code', 'SOURCE_TOO_LARGE');
});
