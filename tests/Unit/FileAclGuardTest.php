<?php

use Modules\Files\app\Models\File;
use Tests\TestCase;

uses(TestCase::class);

/**
 * A file ACL whose `read` or `write` is not an object denies instead of throwing. Before,
 * File::appUserIds() took an array, so a stored scalar raised a TypeError and the
 * single-file read or write answered 500. No database: the ACL is set as stored JSON text.
 */
function fileWithStoredAcl(?string $json, ?int $uploader = null): File
{
    $file = new File;
    $file->setRawAttributes(['acl' => $json, 'app_user_id' => $uploader]);

    return $file;
}

test('a scalar read or write value names nobody and does not throw', function (string $json): void {
    $file = fileWithStoredAcl($json);

    expect($file->canAppUserRead(7))->toBeFalse()
        ->and($file->canAppUserWrite(7))->toBeFalse();
})->with([
    'read string' => ['{"read": "x", "write": "x"}'],
    'read number' => ['{"read": 7, "write": 7}'],
    'read true' => ['{"read": true, "write": true}'],
    'read null' => ['{"read": null, "write": null}'],
    'acl scalar' => ['"legacy"'],
    'acl list' => ['[7]'],
]);

test('the uploader and real grants still read and write', function (): void {
    expect(fileWithStoredAcl('{"read": "x", "write": "x"}', uploader: 7)->canAppUserRead(7))->toBeTrue()
        ->and(fileWithStoredAcl('{"read": "x", "write": "x"}', uploader: 7)->canAppUserWrite(7))->toBeTrue()
        ->and(fileWithStoredAcl('{"read": {"public": true}}')->canAppUserRead(7))->toBeTrue()
        ->and(fileWithStoredAcl('{"read": {"app_users": [7]}, "write": {"users": [7]}}')->canAppUserRead(7))->toBeTrue()
        ->and(fileWithStoredAcl('{"read": {"app_users": [7]}, "write": {"users": [7]}}')->canAppUserWrite(7))->toBeTrue()
        ->and(fileWithStoredAcl('{"read": {"app_users": [7.0]}}')->canAppUserRead(7))->toBeFalse();
});
