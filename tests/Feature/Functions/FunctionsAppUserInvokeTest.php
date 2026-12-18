<?php

use App\Enums\AppKeyType;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;

/**
 * Core 1.6.0 OSS Functions Runtime — M3 app-user invocation authorization (no sandbox execution, so it
 * runs on every engine). A function is reachable by an authenticated APP USER only when it opts into
 * `app_user` AND the caller passes the per-function access policy and tenant isolation. Public callers
 * never reach it. Authorization is checked BEFORE availability/active, so a passed check surfaces as
 * 409 FUNCTION_INACTIVE (the function is intentionally left inactive here) and a failed check as 403.
 */
beforeEach(function (): void {
    config()->set('mozia.functions.available', true);
    config()->set('mozia.functions.require_hardened_isolation', true); // stays fail-closed; we never execute here

    $owner = \App\Models\User::factory()->create();
    $this->fnApp = App::factory()->create(['owner_id' => $owner->id]);
    $this->fnApp->users()->attach($owner->id, ['role' => 'admin']);

    $this->key = 'mz_fn_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $this->key,
        'key_hash' => AppKey::hashKeyValue($this->key), 'key_type' => AppKeyType::MasterKey, 'is_revoked' => false,
    ]);

    $this->ann = AppUser::factory()->create(['app_id' => $this->fnApp->id, 'name' => 'Ann']);
    $this->bob = AppUser::factory()->create(['app_id' => $this->fnApp->id, 'name' => 'Bob']);
});

function fnSession(App $app, AppUser $user): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id, 'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken($raw), 'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/** @param array<string,mixed> $cfg */
function makeFn(App $app, string $key, array $cfg): int
{
    return test()->postJson("/api/apps/{$app->id}/functions",
        array_merge(['name' => 'fn'.bin2hex(random_bytes(4))], $cfg),
        ['X-Mozia-Api-Key' => $key])->json('data.id');
}

it('lets an authenticated app user invoke a function that opts into app_user', function (): void {
    $id = makeFn($this->fnApp, $this->key, ['invoke_auth' => ['app_user']]);

    // Authorization passes → it falls through to the inactive check (409), never 403.
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], fnSession($this->fnApp, $this->ann))
        ->assertStatus(409)->assertJsonPath('error.code', 'FUNCTION_INACTIVE');
});

it('denies an app user when the function does not opt into app_user', function (): void {
    $id = makeFn($this->fnApp, $this->key, ['invoke_auth' => ['server']]);

    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], fnSession($this->fnApp, $this->ann))
        ->assertStatus(403);
});

it('enforces the per-function app-user allow-list', function (): void {
    $id = makeFn($this->fnApp, $this->key, [
        'invoke_auth' => ['app_user'],
        'app_user_access' => ['app_user_ids' => [$this->ann->id]],
    ]);

    // Ann is on the list → authz passes (409 inactive).
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], fnSession($this->fnApp, $this->ann))
        ->assertStatus(409);
    // Bob is not → 403.
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], fnSession($this->fnApp, $this->bob))
        ->assertStatus(403);
});

it('isolates across apps: another app\'s user cannot invoke this function', function (): void {
    $id = makeFn($this->fnApp, $this->key, ['invoke_auth' => ['app_user']]);

    $otherOwner = \App\Models\User::factory()->create();
    $otherApp = App::factory()->create(['owner_id' => $otherOwner->id]);
    $intruder = AppUser::factory()->create(['app_id' => $otherApp->id]);

    // A session bound to another app cannot authenticate on this app's route (middleware rejects).
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], fnSession($otherApp, $intruder))
        ->assertStatus(401);
});

it('still lets a server key invoke a server function and denies it an app_user-only one', function (): void {
    $server = makeFn($this->fnApp, $this->key, ['invoke_auth' => ['server']]);
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$server}/invoke", ['input' => []], ['X-Mozia-Api-Key' => $this->key])
        ->assertStatus(409); // authz passes (server allowed) → inactive

    $appUserOnly = makeFn($this->fnApp, $this->key, ['invoke_auth' => ['app_user']]);
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$appUserOnly}/invoke", ['input' => []], ['X-Mozia-Api-Key' => $this->key])
        ->assertStatus(403); // a server key may not invoke an app_user-only function
});

it('refuses a public client key (no session) from invoking a function', function (): void {
    $pub = 'mz_pub_'.bin2hex(random_bytes(16));
    AppKey::factory()->create([
        'app_id' => $this->fnApp->id, 'key_value' => $pub,
        'key_hash' => AppKey::hashKeyValue($pub), 'key_type' => AppKeyType::ClientKey, 'is_revoked' => false,
    ]);
    $id = makeFn($this->fnApp, $this->key, ['invoke_auth' => ['app_user']]);

    // A public client key lacks functions.invoke; the app-auth capability gate denies it (403).
    $this->postJson("/api/apps/{$this->fnApp->id}/functions/{$id}/invoke", ['input' => []], ['X-Mozia-App-Key' => $pub])
        ->assertStatus(403);
});

it('rejects a service_grants value outside records.read/write', function (): void {
    $this->postJson("/api/apps/{$this->fnApp->id}/functions", [
        'name' => 'svc', 'execution_identity' => 'service', 'service_grants' => ['cloud-code.manage'],
    ], ['X-Mozia-Api-Key' => $this->key])->assertStatus(422);
});
