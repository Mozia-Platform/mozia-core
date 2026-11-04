<?php

use App\Enums\AppKeyType;
use App\Support\PrincipalDTO;
use Modules\Apps\app\Models\AppKey;

/**
 * The "is this a public key" question is asked by the record gate, the search gate, the
 * collections listing and the realtime broadcast job. It lived in four places and three
 * of them failed OPEN on a missing key; this pins the single definition they now share.
 */
function principalWithKeyType(?AppKeyType $type, bool $isMasterKey = false): PrincipalDTO
{
    $appKey = $type === null ? null : new AppKey(['key_type' => $type]);

    return new PrincipalDTO(
        type: 'key',
        appId: 1,
        appKey: $appKey,
        isMasterKey: $isMasterKey,
    );
}

dataset('public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
    'application id' => AppKeyType::ApplicationId,
]);

dataset('secret key types', [
    'rest api key' => AppKeyType::RestApiKey,
    'webhook key' => AppKeyType::WebhookKey,
    'file key' => AppKeyType::FileKey,
    'read key' => AppKeyType::Read,
    'write key' => AppKeyType::Write,
    'admin key' => AppKeyType::Admin,
]);

test('client-shipped key types are public', function (AppKeyType $type): void {
    expect(principalWithKeyType($type)->isPublicKey())->toBeTrue();
})->with('public key types');

test('server-side key types are not public', function (AppKeyType $type): void {
    expect(principalWithKeyType($type)->isPublicKey())->toBeFalse();
})->with('secret key types');

test('a master key is not public', function (): void {
    expect(principalWithKeyType(AppKeyType::MasterKey, isMasterKey: true)->isPublicKey())->toBeFalse();
});

test('a key principal with no resolved key fails closed as public', function (): void {
    // The safe direction: an unresolvable key must not inherit secret-key reach.
    expect(principalWithKeyType(null)->isPublicKey())->toBeTrue();
});

test('app users and dashboard users are not public keys', function (): void {
    expect((new PrincipalDTO(type: 'app_user', appId: 1, appUserId: 7))->isPublicKey())->toBeFalse()
        ->and((new PrincipalDTO(type: 'dashboard_user', appId: 1, dashboardUserId: 7))->isPublicKey())->toBeFalse();
});
