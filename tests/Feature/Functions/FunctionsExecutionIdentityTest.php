<?php

use App\Enums\AppKeyType;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

use function Pest\Laravel\postJson;

/**
 * Core 1.6.0 — EXECUTION IDENTITY (broker). GATED (Deno + MOZIA_FUNCTIONS_E2E). Proves the central
 * security property: a caller-scoped function invoked by an app user acts AS THAT APP USER (cannot
 * implicitly elevate to a server-key identity), while service-scoped execution is an explicit,
 * manage-authorized escalation with narrow grants.
 */
beforeEach(function (): void {
    if (getenv('MOZIA_FUNCTIONS_E2E') !== 'true') {
        $this->markTestSkipped('execution-identity E2E: set MOZIA_FUNCTIONS_E2E=true (needs deno).');
    }
    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.require_hardened_isolation', false);
    config()->set('mozia.functions.allow_unsafe_provider', true);
    config()->set('mozia.functions.provider', 'deno-subprocess');

    $owner = \App\Models\User::factory()->create();
    $this->fnApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->fnApp->users()->attach($owner->id, ['role' => 'admin']);
    $this->key = 'mz_fn_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $this->key, 'key_hash' => AppKey::hashKeyValue($this->key),
        'key_type' => AppKeyType::MasterKey, 'is_revoked' => false,
    ]);
    $this->ann = AppUser::factory()->create(['app_id' => $this->fnApp->id, 'name' => 'Ann']);
    // A SERVER-ONLY collection: app users are not granted create/read on it (default-deny).
    Collection::factory()->for($this->fnApp)->create(['name' => 'audit', 'schema' => ['strict' => false, 'fields' => []]]);
});

function annSession(App $app, AppUser $user): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create(['app_id' => $app->id, 'app_user_id' => $user->id, 'token_hash' => AppSession::hashToken($raw), 'expires_at' => now()->addDay()]);

    return ['X-Mozia-Session-Token' => $raw];
}

/** @param array<string,mixed> $cfg */
function deployIdFn(App $app, string $key, string $source, array $cfg): int
{
    $id = postJson("/api/apps/{$app->id}/functions", array_merge(['name' => 'fn'.bin2hex(random_bytes(4))], $cfg), ['X-Mozia-Api-Key' => $key])->json('data.id');
    $rev = postJson("/api/apps/{$app->id}/functions/{$id}/revisions", ['source' => $source], ['X-Mozia-Api-Key' => $key])->json('data.id');
    postJson("/api/apps/{$app->id}/functions/{$id}/activate", ['revision_id' => $rev], ['X-Mozia-Api-Key' => $key])->assertOk();

    return $id;
}

const WRITE_AUDIT = <<<'JS'
export default async (input, ctx) => {
  try { const r = await ctx.mozia.records.create("audit", { event: input.event }); return { created: true, id: r.id }; }
  catch (e) { return { created: false, error: String(e.message || e) }; }
};
JS;

it('a CALLER-scoped function invoked by an app user cannot write a server-only collection', function (): void {
    $id = deployIdFn($this->fnApp, $this->key, WRITE_AUDIT, [
        'invoke_auth' => ['app_user'], 'allow_net' => true, // execution_identity defaults to caller
    ]);
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke",
        ['input' => ['event' => 'x'], 'mode' => 'sync'], annSession($this->fnApp, $this->ann));

    $res->assertOk();
    expect($res->json('data.result.created'))->toBeFalse(); // the app user's identity is refused
    expect(Record::query()->where('app_id', $this->fnApp->id)->count())->toBe(0);
    // Visibility: an app-user sync response carries the result but NOT diagnostics (logs).
    expect($res->json('data'))->not->toHaveKey('logs');
    expect($res->json('data'))->toHaveKey('result');
});

it('an explicitly SERVICE-scoped function CAN write the server-only collection (admin-granted escalation)', function (): void {
    $id = deployIdFn($this->fnApp, $this->key, WRITE_AUDIT, [
        'invoke_auth' => ['app_user'], 'allow_net' => true,
        'execution_identity' => 'service', 'service_grants' => ['records.write'],
    ]);
    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke",
        ['input' => ['event' => 'login'], 'mode' => 'sync'], annSession($this->fnApp, $this->ann));

    $res->assertOk();
    expect($res->json('data.result.created'))->toBeTrue(); // the explicit service identity is permitted
    expect(Record::query()->where('app_id', $this->fnApp->id)->count())->toBe(1);
});

it('clamps a caller-scoped key to its OWN record caps (a functions.invoke-only key gets no Core access)', function (): void {
    // A REST key scoped to functions.invoke only — no record capability at all.
    $scoped = 'mz_rest_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $scoped, 'key_hash' => AppKey::hashKeyValue($scoped),
        'key_type' => AppKeyType::RestApiKey, 'scopes' => ['functions.invoke'], 'is_revoked' => false,
    ]);
    // caller-scoped function (default) that writes a record.
    $id = deployIdFn($this->fnApp, $this->key, WRITE_AUDIT, ['invoke_auth' => ['server'], 'allow_net' => true]);

    $res = postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke",
        ['input' => ['event' => 'x'], 'mode' => 'sync'], ['X-Mozia-Api-Key' => $scoped]);

    $res->assertOk();
    // The scoped key has no record access, so the broker is withheld → the record op cannot run.
    expect($res->json('data.result.created'))->toBeFalse();
    expect(Record::query()->where('app_id', $this->fnApp->id)->count())->toBe(0);
});
