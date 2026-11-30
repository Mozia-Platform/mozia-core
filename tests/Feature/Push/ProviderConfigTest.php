<?php

/*
 * Push-02 encrypted provider-config tests.
 * WRITTEN, NOT EXECUTED (static-checks-only phase). Focus: encryption/redaction, write-only
 * secrets, cross-app isolation, disabled-by-default, version bump on rotation.
 */

use App\Models\PushProviderConfig;
use App\Services\Push\DatabasePushProviderConfigResolver;
use App\Services\Push\PushProviderConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Apps\app\Models\App;

uses(RefreshDatabase::class);

function apnsSecret(): array
{
    return ['p8_key' => "-----BEGIN PRIVATE KEY-----\nMHc...fake...\n-----END PRIVATE KEY-----"];
}

it('stores credentials encrypted and never exposes them (write-only)', function () {
    $app = App::factory()->create();
    $config = app(PushProviderConfigService::class)->put($app, 'apns', 'production',
        apnsSecret(), ['team_id' => 'T', 'key_id' => 'K', 'bundle_id' => 'com.x']);

    // Raw DB column is the encrypted envelope, not the plaintext secret.
    $raw = \DB::table('push_provider_configs')->where('id', $config->id)->value('credentials');
    expect($raw)->not->toContain('BEGIN PRIVATE KEY')
        ->and($raw)->toContain(\App\Casts\EncryptedPluginConfig::ENVELOPE_KEY);

    // Serialised model / resource must not carry the secret.
    $json = json_encode($config->toArray());
    expect($json)->not->toContain('p8_key')->not->toContain('BEGIN PRIVATE KEY');
    expect($config->safeMetadata())->toHaveKeys(['configured', 'metadata', 'enabled'])
        ->and($config->safeMetadata())->not->toHaveKey('credentials');
});

it('is disabled by default and resolves to null until enabled', function () {
    $app = App::factory()->create();
    $svc = app(PushProviderConfigService::class);
    $config = $svc->put($app, 'apns', 'production', apnsSecret(), ['team_id' => 'T', 'key_id' => 'K', 'bundle_id' => 'com.x']);
    $resolver = app(DatabasePushProviderConfigResolver::class);

    expect($config->enabled)->toBeFalse()
        ->and($resolver->resolve($app, 'apns'))->toBeNull();

    $svc->setEnabled($config, true);
    expect($resolver->resolve($app->fresh(), 'apns'))->not->toBeNull();
});

it('never resolves another app\'s credentials (cross-app isolation)', function () {
    $a = App::factory()->create();
    $b = App::factory()->create();
    $svc = app(PushProviderConfigService::class);
    $svc->setEnabled($svc->put($a, 'apns', 'production', apnsSecret(), ['team_id' => 'T', 'key_id' => 'K', 'bundle_id' => 'com.x']), true);

    expect(app(DatabasePushProviderConfigResolver::class)->resolve($b, 'apns'))->toBeNull();
});

it('bumps the version on rotation (invalidates token caches) and clears validated_at', function () {
    $app = App::factory()->create();
    $svc = app(PushProviderConfigService::class);
    $config = $svc->put($app, 'apns', 'production', apnsSecret(), ['team_id' => 'T', 'key_id' => 'K', 'bundle_id' => 'com.x']);
    $v0 = $config->version;
    $rotated = $svc->rotate($config, ['p8_key' => 'new']);
    expect($rotated->version)->toBe($v0 + 1)->and($rotated->validated_at)->toBeNull();
});
