<?php

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * mozia-cli tokens minted before CLI tokens expired (expires_at null): the upgrade
 * migration gives each one the configured lifetime from the upgrade, Sanctum refuses any
 * CLI token still without an expiry, and `mozia:cli-tokens:expire` shortens them all.
 */

function runLegacyCliTokenMigration(): void
{
    (require database_path('migrations/2026_11_23_000001_give_legacy_cli_tokens_an_expiry.php'))->up();
}

test('a mozia-cli token without an expiry is refused, other tokens without one are not', function () {
    $user = User::factory()->create();
    $legacy = $user->createToken('mozia-cli')->plainTextToken;
    $integration = $user->createToken('some-integration')->plainTextToken;

    $this->withToken($legacy)->getJson('/api/apps')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
    app('auth')->forgetGuards();

    $this->withToken($integration)->getJson('/api/apps')->assertOk();
});

test('the upgrade migration gives legacy cli tokens the configured lifetime from the upgrade', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $legacy = $user->createToken('mozia-cli')->plainTextToken;
    $soon = $user->createToken('mozia-cli', ['*'], now()->addDays(3));
    $integration = $user->createToken('some-integration');

    runLegacyCliTokenMigration();

    $tokens = $user->tokens()->get()->keyBy('id');
    expect($tokens[explode('|', $legacy)[0]]->expires_at->equalTo(now()->addDays(30)))->toBeTrue()
        ->and($tokens[$soon->accessToken->id]->expires_at->equalTo(now()->addDays(3)))->toBeTrue()
        ->and($tokens[$integration->accessToken->id]->expires_at)->toBeNull();

    // Still logged in on upgrade day; logged out once the grace period is over.
    $this->withToken($legacy)->getJson('/api/apps')->assertOk();
    app('auth')->forgetGuards();

    $this->travelTo(now()->addDays(30)->addSecond());
    $this->withToken($legacy)->getJson('/api/apps')->assertUnauthorized();
});

test('the upgrade migration refuses an invalid lifetime instead of guessing one', function () {
    User::factory()->create()->createToken('mozia-cli');
    config()->set('mozia.cli_token_ttl_days', 0);

    expect(fn () => runLegacyCliTokenMigration())->toThrow(InvalidArgumentException::class, 'MOZIA_CLI_TOKEN_TTL_DAYS');
    expect(PersonalAccessToken::sole()->expires_at)->toBeNull();
});

test('mozia:cli-tokens:expire shortens every cli token and leaves other tokens alone', function () {
    $this->freezeSecond();
    $user = User::factory()->create();
    $long = $user->createToken('mozia-cli', ['*'], now()->addDays(30))->plainTextToken;
    $other = User::factory()->create()->createToken('mozia-cli')->accessToken;
    $soon = $user->createToken('mozia-cli', ['*'], now()->addDay())->accessToken;
    $integration = $user->createToken('some-integration')->plainTextToken;

    expect(Artisan::call('mozia:cli-tokens:expire', ['--days' => 7]))->toBe(0)
        ->and(Artisan::output())->toContain('2 CLI token(s) now expire within 7 day(s)');
    expect($other->fresh()->expires_at->equalTo(now()->addDays(7)))->toBeTrue()
        ->and($soon->fresh()->expires_at->equalTo(now()->addDay()))->toBeTrue();

    expect(Artisan::call('mozia:cli-tokens:expire', ['--days' => 0]))->toBe(0);
    $this->travel(1)->seconds();

    $this->withToken($long)->getJson('/api/apps')->assertUnauthorized();
    app('auth')->forgetGuards();
    $this->withToken($integration)->getJson('/api/apps')->assertOk();
    expect(PersonalAccessToken::where('name', 'some-integration')->sole()->expires_at)->toBeNull();
});

test('mozia:cli-tokens:expire refuses a missing or invalid --days', function (mixed $days) {
    $token = User::factory()->create()->createToken('mozia-cli', ['*'], now()->addDays(30))->accessToken;

    expect(Artisan::call('mozia:cli-tokens:expire', $days === null ? [] : ['--days' => $days]))->toBe(1);
    expect($token->fresh()->expires_at->equalTo($token->expires_at))->toBeTrue();
})->with([null, '-1', 'abc', '1.5']);

test('the deployment check fails on an invalid cli token lifetime', function () {
    Artisan::call('mozia:deployment-check', ['--json' => true]);
    $checks = collect(json_decode(substr($raw = Artisan::output(), 0, strpos($raw, "\n]") + 2), true))->keyBy('capability');
    expect($checks['cli_tokens']['state'])->toBe('OK')
        ->and($checks['cli_tokens']['detail'])->toContain('30 day(s)');

    config()->set('mozia.cli_token_ttl_days', 'abc');

    expect(Artisan::call('mozia:deployment-check', ['--json' => true]))->toBe(1);
    $checks = collect(json_decode(substr($raw = Artisan::output(), 0, strpos($raw, "\n]") + 2), true))->keyBy('capability');
    expect($checks['cli_tokens']['state'])->toBe('FAIL')
        ->and($checks['cli_tokens']['detail'])->toContain('MOZIA_CLI_TOKEN_TTL_DAYS');
});
