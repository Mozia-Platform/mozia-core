<?php

use App\Enums\AppKeyType;
use App\Enums\FunctionInvocationStatus;
use App\Models\FunctionInvocation;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

use function Pest\Laravel\postJson;

/**
 * Core 1.6.0 OSS Functions Runtime — full-path EXECUTION qualification through the Deno sandbox
 * (controller → dispatcher → runner → provider). GATED: requires the `deno` binary and the opt-in
 * MOZIA_FUNCTIONS_E2E=true, because CI Linux runners may not have Deno installed and running tenant
 * code is an acceptance concern, not a standard unit gate. Registered in scripts/ci/assert-skips.php.
 *
 * The DenoSubprocessProvider is NOT hostile-code-safe; these tests exercise it with TRUSTED fixtures
 * under the two explicit opt-ins, proving the limit/denial/redaction behaviour the gVisor provider
 * also relies on. Hostile-code containment on gVisor is qualified separately on a Linux host.
 */
beforeEach(function (): void {
    if (getenv('MOZIA_FUNCTIONS_E2E') !== 'true') {
        $this->markTestSkipped('Functions execution E2E: set MOZIA_FUNCTIONS_E2E=true (needs the deno binary) to run.');
    }

    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.require_hardened_isolation', false);
    config()->set('mozia.functions.allow_unsafe_provider', true);
    config()->set('mozia.functions.provider', 'deno-subprocess');

    $owner = \App\Models\User::factory()->create();
    $this->fnApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->fnApp->users()->attach($owner->id, ['role' => 'admin']);
    $raw = 'mz_fn_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $raw, 'key_hash' => AppKey::hashKeyValue($raw),
        'key_type' => AppKeyType::MasterKey, 'is_revoked' => false,
    ]);
    $this->key = $raw;
});

/** Create + deploy + activate a function, returning its id. */
function deployFn(App $app, string $key, string $source, array $cfg = []): int
{
    $id = postJson("/api/apps/{$app->id}/functions", array_merge(['name' => 'fn'.bin2hex(random_bytes(4)), 'invoke_auth' => ['server']], $cfg), ['X-Mozia-Api-Key' => $key])->json('data.id');
    $rev = postJson("/api/apps/{$app->id}/functions/{$id}/revisions", ['source' => $source], ['X-Mozia-Api-Key' => $key])->json('data.id');
    postJson("/api/apps/{$app->id}/functions/{$id}/activate", ['revision_id' => $rev], ['X-Mozia-Api-Key' => $key])->assertOk();

    return $id;
}

it('executes a function synchronously and returns the result', function (): void {
    $id = deployFn($this->fnApp, $this->key, 'export default (input) => ({ sum: input.a + input.b });');

    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => ['a' => 2, 'b' => 40], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    $res->assertOk()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.result.sum', 42);
});

it('captures console output as logs', function (): void {
    $id = deployFn($this->fnApp, $this->key, 'export default (i) => { console.log("log-line", i.x); return { ok: true }; };');
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => ['x' => 9], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    $res->assertOk()->assertJsonPath('data.status', 'succeeded');
    expect($res->json('data.logs'))->toContain('log-line 9');
});

it('enforces the execution timeout', function (): void {
    $id = deployFn($this->fnApp, $this->key, 'export default () => { while (true) {} };', ['timeout_ms' => 1000]);
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => [], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    $res->assertOk()->assertJsonPath('data.status', 'timeout');
});

it('denies network access by default', function (): void {
    $id = deployFn($this->fnApp, $this->key, 'export default async () => { await fetch("https://example.com"); return { reached: true }; };');
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => [], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    // The function fails because the sandbox denied the network call.
    expect($res->json('data.status'))->toBe('failed');
});

it('denies filesystem reads', function (): void {
    $id = deployFn($this->fnApp, $this->key, 'export default async () => { const t = await Deno.readTextFile("/etc/passwd"); return { len: t.length }; };');
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => [], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    expect($res->json('data.status'))->toBe('failed');
});

it('redacts secret values that leak into logs', function (): void {
    $id = postJson("/api/apps/{$this->fnApp->id}/functions", ['name' => 'sfn', 'invoke_auth' => ['server']], ['X-Mozia-Api-Key' => $this->key])->json('data.id');
    \App\Models\FunctionSecret::query()->create(['function_id' => $id, 'app_id' => $this->fnApp->id, 'name' => 'TOKEN', 'value' => 'leak-me-abcdef']);
    $rev = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/revisions", ['source' => 'export default (i, ctx) => { console.log("the token is " + ctx.secrets.TOKEN); return { leaked: ctx.secrets.TOKEN }; };'], ['X-Mozia-Api-Key' => $this->key])->json('data.id');
    postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/activate", ['revision_id' => $rev], ['X-Mozia-Api-Key' => $this->key])->assertOk();

    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => [], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    $res->assertOk();
    // The secret IS injected and usable by the function (deliberate return value is the author's
    // responsibility), but it is REDACTED from the accidental-leak channel: captured logs.
    expect($res->json('data.result.leaked'))->toBe('leak-me-abcdef'); // injection worked
    expect($res->json('data.logs'))->not->toContain('leak-me-abcdef'); // logs redacted
    expect($res->json('data.logs'))->toContain('[REDACTED:TOKEN]');
});

it('runs an async invocation through the claim-fenced worker', function (): void {
    $id = deployFn($this->fnApp, $this->key, 'export default (i) => ({ doubled: i.n * 2 });');
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => ['n' => 21], 'mode' => 'async'], ['X-Mozia-Api-Key' => $this->key]);
    $res->assertStatus(202);
    // QUEUE_CONNECTION=sync in tests runs the job inline on dispatch (post-commit).
    $inv = FunctionInvocation::query()->where('function_id', $id)->latest('id')->first();
    expect($inv->status)->toBe(FunctionInvocationStatus::Succeeded);
    expect(json_decode($inv->result, true)['doubled'])->toBe(42);
});
