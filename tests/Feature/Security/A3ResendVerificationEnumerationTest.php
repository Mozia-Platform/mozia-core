<?php

use Illuminate\Support\Facades\Mail;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppEmailVerification;
use Modules\Apps\app\Models\AppUser;

/**
 * A3 — resend-verification no longer says which addresses are registered.
 *
 * The route is public. It answered "If an account with that email exists..." for an
 * unknown address, "Email is already verified." for a verified account and "Verification
 * link has been sent." for an unverified one, so anyone could list an app's registered
 * addresses and tell verified from unverified. forgot-password already answers every
 * address the same way. resend-verification now does too; only an unverified account is
 * still sent a link.
 */
function a3rvPost(App $app, string $email)
{
    return test()->postJson("/api/apps/{$app->id}/auth/resend-verification", ['email' => $email]);
}

/**
 * @return array{0: App, 1: AppUser, 2: AppUser}
 */
function a3rvFixture(): array
{
    $app = App::factory()->create();

    $verified = AppUser::factory()->create([
        'app_id' => $app->id,
        'email' => 'verified@example.test',
    ]);
    $unverified = AppUser::factory()->unverified()->create([
        'app_id' => $app->id,
        'email' => 'unverified@example.test',
    ]);

    return [$app, $verified, $unverified];
}

test('an unknown, a verified and an unverified address get the same response', function (): void {
    Mail::fake();
    [$app] = a3rvFixture();

    $unknown = a3rvPost($app, 'nobody@example.test')->assertOk();
    $verified = a3rvPost($app, 'verified@example.test')->assertOk();
    $unverified = a3rvPost($app, 'unverified@example.test')->assertOk();

    expect($verified->json())->toBe($unknown->json())
        ->and($unverified->json())->toBe($unknown->json())
        ->and($unknown->json('success'))->toBeTrue();
});

test('an unverified account is still issued a verification token', function (): void {
    Mail::fake();
    [$app, , $unverified] = a3rvFixture();

    a3rvPost($app, 'unverified@example.test')->assertOk();

    expect(AppEmailVerification::query()->where('app_user_id', $unverified->id)->count())->toBe(1);
});

test('a verified account and an unknown address are issued nothing', function (): void {
    Mail::fake();
    [$app, $verified] = a3rvFixture();

    a3rvPost($app, 'verified@example.test')->assertOk();
    a3rvPost($app, 'nobody@example.test')->assertOk();

    expect(AppEmailVerification::query()->count())->toBe(0)
        ->and($verified->fresh()->email_verified_at)->not->toBeNull();
});

test('an address registered in another app answers like an unknown one', function (): void {
    Mail::fake();
    [$app] = a3rvFixture();
    $other = App::factory()->create();

    $unknown = a3rvPost($other, 'nobody@example.test')->assertOk();
    $elsewhere = a3rvPost($other, 'unverified@example.test')->assertOk();

    expect($elsewhere->json())->toBe($unknown->json())
        ->and(AppEmailVerification::query()->count())->toBe(0);
});
