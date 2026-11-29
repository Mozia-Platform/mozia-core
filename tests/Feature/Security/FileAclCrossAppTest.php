<?php

use App\Enums\AppKeyType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Files\app\Models\File;

/**
 * A file ACL never grants a user of another app, in read or write, under `users` or
 * `app_users` (JS SDK live qualification, test 21, against afe76a8).
 *
 * A key upload that names one is a 422. An app-user upload is answered 201 and the id is
 * dropped before the ACL is stored (R4 / SEC-ORACLE-03: a 422 there would tell any app
 * user which ids exist). Either way no grant to the other app's user is stored, and that
 * user cannot download the file.
 */
function crossAppFileAclFixture(): array
{
    $app = App::factory()->create();
    $other = App::factory()->create();

    return [
        'app' => $app,
        'uploader' => AppUser::factory()->create(['app_id' => $app->id]),
        'stranger' => AppUser::factory()->create(['app_id' => $other->id]),
        'other' => $other,
    ];
}

function crossAppFileAclSession(App $app, AppUser $appUser): array
{
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $rawToken];
}

dataset('cross-app ACL slots', [
    'read users' => ['read', 'users'],
    'read app_users' => ['read', 'app_users'],
    'write users' => ['write', 'users'],
    'write app_users' => ['write', 'app_users'],
]);

test('a key upload naming a user of another app is refused with 422 and stores nothing', function (string $side, string $space): void {
    Storage::fake('local');
    $f = crossAppFileAclFixture();
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $f['app']->id])->rawKey;

    $this->postJson("/api/apps/{$f['app']->id}/files", [
        'file' => UploadedFile::fake()->create('x.txt', 1, 'text/plain'),
        'acl' => [$side => [$space => [$f['stranger']->id]]],
    ], ['X-Mozia-App-Key' => $key])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors(["acl.{$side}.{$space}.0"]);

    expect(File::query()->where('app_id', $f['app']->id)->count())->toBe(0);
})->with('cross-app ACL slots');

test('an app-user upload naming a user of another app stores no grant to them', function (string $side, string $space): void {
    Storage::fake('local');
    $f = crossAppFileAclFixture();

    $response = $this->postJson("/api/apps/{$f['app']->id}/files", [
        'file' => UploadedFile::fake()->create('x.txt', 1, 'text/plain'),
        'acl' => [$side => [$space => [$f['stranger']->id]]],
    ], crossAppFileAclSession($f['app'], $f['uploader']))->assertCreated();

    $file = File::query()->findOrFail($response->json('data.id'));
    expect($file->acl)->toBe([$side => [$space => []]]);

    // The other app's user, signed in to their own app, cannot download it.
    $download = $this->get("/api/apps/{$f['app']->id}/files/{$file->id}", crossAppFileAclSession($f['other'], $f['stranger']));
    expect($download->status())->not->toBe(200);
})->with('cross-app ACL slots');
