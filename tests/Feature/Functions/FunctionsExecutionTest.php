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

/**
 * Core 1.6.0 M2 — the scoped function→Core broker. A function with Core access (allow_net=true) reaches
 * its own app's records through context.mozia (the stdio broker — NO network), under the token caps
 * (records.read/write), honoring tenant isolation + the key record-ACL. A function without Core access
 * cannot reach records at all.
 */
it('lets a function with Core access create, read and list records via the broker', function (): void {
    \Modules\Collections\app\Models\Collection::factory()->for($this->fnApp)->create([
        'name' => 'items', 'schema' => ['strict' => false, 'fields' => []],
    ]);

    $source = <<<'JS'
export default async (input, ctx) => {
  const created = await ctx.mozia.records.create("items", { title: input.title, n: 7 });
  const got = await ctx.mozia.records.get("items", created.id);
  const list = await ctx.mozia.records.list("items", { limit: 10 });
  return { createdId: created.id, gotTitle: got.data.title, listTotal: list.total };
};
JS;
    $id = deployFn($this->fnApp, $this->key, $source, ['allow_net' => true]);

    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke",
        ['input' => ['title' => 'Hello Broker'], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);

    $res->assertOk()->assertJsonPath('data.status', 'succeeded');
    expect($res->json('data.result.createdId'))->toBeGreaterThan(0);
    expect($res->json('data.result.gotTitle'))->toBe('Hello Broker');
    expect($res->json('data.result.listTotal'))->toBe(1);

    // The record really exists in Core, scoped to THIS app.
    $rid = $res->json('data.result.createdId');
    $record = \Modules\Records\app\Models\Record::query()->find($rid);
    expect($record)->not->toBeNull();
    expect((int) $record->app_id)->toBe((int) $this->fnApp->id);
    expect($record->data['title'])->toBe('Hello Broker');
});

it('denies record access to a function without Core access (no broker)', function (): void {
    \Modules\Collections\app\Models\Collection::factory()->for($this->fnApp)->create([
        'name' => 'items', 'schema' => ['strict' => false, 'fields' => []],
    ]);
    // allow_net defaults false → context.mozia is null → the call throws inside the sandbox.
    $id = deployFn($this->fnApp, $this->key,
        'export default async (i, ctx) => { await ctx.mozia.records.list("items"); return { reached: true }; };');

    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke",
        ['input' => [], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    expect($res->json('data.status'))->toBe('failed');
    expect(\Modules\Records\app\Models\Record::query()->where('app_id', $this->fnApp->id)->count())->toBe(0);
});

it('bounds the number of broker calls per invocation (resource budget)', function (): void {
    config()->set('mozia.functions.max_broker_calls', 5);
    \Modules\Collections\app\Models\Collection::factory()->for($this->fnApp)->create([
        'name' => 'items', 'schema' => ['strict' => false, 'fields' => []],
    ]);
    $source = <<<'JS'
export default async (input, ctx) => {
  let ok = 0, denied = 0;
  for (let n = 0; n < 12; n++) {
    try { await ctx.mozia.records.list("items", { limit: 1 }); ok++; }
    catch (e) { denied++; }
  }
  return { ok, denied };
};
JS;
    $id = deployFn($this->fnApp, $this->key, $source, ['allow_net' => true]);
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke",
        ['input' => [], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $this->key]);
    $res->assertOk()->assertJsonPath('data.status', 'succeeded');
    expect($res->json('data.result.ok'))->toBe(5);      // budget honored
    expect($res->json('data.result.denied'))->toBe(7);  // the rest fail terminally
});
