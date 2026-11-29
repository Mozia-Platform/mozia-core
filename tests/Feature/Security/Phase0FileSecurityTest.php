<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Files\app\Models\File;

function fileSecuritySessionHeaders(App $app, AppUser $appUser): array
{
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
    ]);

    return ['X-Mozia-Session-Token' => $rawToken];
}

test('public SDK keys cannot list app files', function (): void {
    $app = App::factory()->create();
    File::factory()->create(['app_id' => $app->id]);
    $publicKey = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create([
        'app_id' => $app->id,
    ]);

    $this->getJson("/api/apps/{$app->id}/files", [
        'X-Mozia-App-Key' => $publicKey->rawKey,
    ])->assertForbidden();
});

test('app users can upload and list their own files', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fileSecuritySessionHeaders($app, $appUser);

    $upload = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->create('owned.txt', 2, 'text/plain'),
    ], $headers);

    $upload->assertCreated()
        ->assertJsonPath('data.app_user_id', $appUser->id);

    $this->getJson("/api/apps/{$app->id}/files", $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $upload->json('data.id'));
});

test('app users cannot discover another users files in the same app', function (): void {
    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $otherUser = AppUser::factory()->create(['app_id' => $app->id]);
    File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $owner->id,
    ]);

    $this->getJson("/api/apps/{$app->id}/files", fileSecuritySessionHeaders($app, $otherUser))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);
});

test('uploads use the configured default storage disk', function (): void {
    Storage::fake('local');
    Storage::fake('s3');
    config()->set('filesystems.default', 's3');

    $app = App::factory()->create();
    $serverKey = AppKey::factory()->ofType(AppKeyType::FileKey)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->create('object.txt', 2, 'text/plain'),
    ], [
        'X-Mozia-App-Key' => $serverKey->rawKey,
    ])->assertCreated();

    $storedFile = File::query()->findOrFail($response->json('data.id'));

    Storage::disk('s3')->assertExists($storedFile->path);
    Storage::disk('local')->assertMissing($storedFile->path);
});

test('app users can download and delete their own files', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $headers = fileSecuritySessionHeaders($app, $appUser);
    $upload = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->createWithContent('private.txt', 'private contents'),
    ], $headers)->assertCreated();
    $file = File::query()->findOrFail($upload->json('data.id'));

    $this->get("/api/apps/{$app->id}/files/{$file->id}", $headers)
        ->assertOk()
        ->assertDownload('private.txt');

    $this->deleteJson("/api/apps/{$app->id}/files/{$file->id}", [], $headers)
        ->assertOk();

    Storage::disk('local')->assertMissing($file->path);
    $this->assertSoftDeleted('files', ['id' => $file->id]);
});

test('app users cannot download or delete another users file', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $otherUser = AppUser::factory()->create(['app_id' => $app->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $owner->id,
    ]);
    Storage::disk('local')->put($file->path, 'private');
    $headers = fileSecuritySessionHeaders($app, $otherUser);

    $this->get("/api/apps/{$app->id}/files/{$file->id}", $headers)->assertNotFound();
    $this->deleteJson("/api/apps/{$app->id}/files/{$file->id}", [], $headers)->assertNotFound();

    Storage::disk('local')->assertExists($file->path);
    $this->assertDatabaseHas('files', ['id' => $file->id, 'deleted_at' => null]);
});

test('file ACL grants read without granting delete', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $reader = AppUser::factory()->create(['app_id' => $app->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $owner->id,
        'acl' => ['read' => ['users' => [$reader->id]]],
    ]);
    Storage::disk('local')->put($file->path, 'shared');
    $headers = fileSecuritySessionHeaders($app, $reader);

    $this->getJson("/api/apps/{$app->id}/files", $headers)
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $file->id)
        ->assertJsonMissingPath('data.0.acl')
        ->assertJsonMissingPath('data.0.path')
        ->assertJsonMissingPath('data.0.disk');

    $this->get("/api/apps/{$app->id}/files/{$file->id}", $headers)->assertDownload($file->filename);
    $this->deleteJson("/api/apps/{$app->id}/files/{$file->id}", [], $headers)->assertNotFound();
});

test('file ACL can explicitly grant delete access', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $writer = AppUser::factory()->create(['app_id' => $app->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $owner->id,
        'acl' => ['write' => ['users' => [$writer->id]]],
    ]);
    Storage::disk('local')->put($file->path, 'shared');

    $this->deleteJson(
        "/api/apps/{$app->id}/files/{$file->id}",
        [],
        fileSecuritySessionHeaders($app, $writer),
    )->assertOk();
});

test('upload ACL from an app user never stores users from another app', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $otherApp = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $otherAppUser = AppUser::factory()->create(['app_id' => $otherApp->id]);

    // R4 (1.1.2): a 422 here told an app user which ids are users of the app. The id is
    // now left out of the stored ACL instead; keys and dashboard members still get the
    // 422 (AppUserIdentityPrivacyTest).
    $upload = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->create('cross-app.txt', 1),
        'acl' => ['read' => ['users' => [$otherAppUser->id]]],
    ], fileSecuritySessionHeaders($app, $appUser))->assertCreated();

    expect(File::query()->findOrFail($upload->json('data.id'))->acl)->toBe(['read' => ['users' => []]]);
});

test('dashboard file access follows role permissions', function (): void {
    Storage::fake('local');

    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);
    $file = File::factory()->create(['app_id' => $app->id]);
    Storage::disk('local')->put($file->path, 'dashboard readable');

    $this->actingAs($viewer, 'sanctum')
        ->getJson("/api/apps/{$app->id}/files")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
    $this->actingAs($viewer, 'sanctum')
        ->get("/api/apps/{$app->id}/files/{$file->id}")
        ->assertDownload($file->filename);
    $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", [
            'file' => UploadedFile::fake()->create('denied.txt', 1),
        ])->assertForbidden();
    $this->actingAs($viewer, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/files/{$file->id}")
        ->assertNotFound();
});

test('trusted file and master keys retain app wide file access', function (AppKeyType $keyType): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $key = AppKey::factory()->ofType($keyType)->create(['app_id' => $app->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
    Storage::disk('local')->put($file->path, 'server readable');
    $headers = ['X-Mozia-App-Key' => $key->rawKey];

    $this->getJson("/api/apps/{$app->id}/files", $headers)
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
    $this->get("/api/apps/{$app->id}/files/{$file->id}", $headers)
        ->assertDownload($file->filename);
    $this->deleteJson("/api/apps/{$app->id}/files/{$file->id}", [], $headers)->assertOk();
})->with([
    'file key' => AppKeyType::FileKey,
    'master key' => AppKeyType::MasterKey,
]);

test('legacy files without a recorded disk remain local after the default changes', function (): void {
    Storage::fake('local');
    Storage::fake('s3');
    config()->set('filesystems.default', 's3');

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $legacyPath = "apps/{$app->slug}/legacy.txt";
    $file = File::factory()->create([
        'app_id' => $app->id,
        'path' => $legacyPath,
        'disk' => null,
    ]);
    Storage::disk('local')->put($legacyPath, 'legacy');

    $this->actingAs($owner, 'sanctum')
        ->get("/api/apps/{$app->id}/files/{$file->id}")
        ->assertDownload($file->filename);
});

test('delete uses the persisted file disk instead of the current default', function (): void {
    Storage::fake('local');
    Storage::fake('s3');
    config()->set('filesystems.default', 'local');

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'disk' => 's3',
    ]);
    Storage::disk('s3')->put($file->path, 'remote');

    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/files/{$file->id}")
        ->assertOk();

    Storage::disk('s3')->assertMissing($file->path);
});

test('unsafe persisted paths cannot be downloaded or deleted', function (): void {
    Storage::fake('local');

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'path' => '../private.txt',
    ]);

    $this->actingAs($owner, 'sanctum')
        ->get("/api/apps/{$app->id}/files/{$file->id}")
        ->assertNotFound();
    $this->actingAs($owner, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/files/{$file->id}")
        ->assertNotFound();

    $this->assertDatabaseHas('files', ['id' => $file->id, 'deleted_at' => null]);
});

test('cross app file identifiers are not reachable', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $otherApp = App::factory()->create();
    $foreignFile = File::factory()->create(['app_id' => $otherApp->id]);
    Storage::disk('local')->put($foreignFile->path, 'other tenant');

    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);
    $headers = ['X-Mozia-App-Key' => $key->rawKey];

    $this->get("/api/apps/{$app->id}/files/{$foreignFile->id}", $headers)->assertNotFound();
    $this->deleteJson("/api/apps/{$app->id}/files/{$foreignFile->id}", [], $headers)->assertNotFound();

    Storage::disk('local')->assertExists($foreignFile->path);
    $this->assertDatabaseHas('files', ['id' => $foreignFile->id, 'deleted_at' => null]);
});

test('public read ACL shares a file without granting delete', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $reader = AppUser::factory()->create(['app_id' => $app->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $owner->id,
        'acl' => ['read' => ['public' => true]],
    ]);
    Storage::disk('local')->put($file->path, 'public contents');
    $headers = fileSecuritySessionHeaders($app, $reader);

    $this->getJson("/api/apps/{$app->id}/files", $headers)
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $file->id);
    $this->get("/api/apps/{$app->id}/files/{$file->id}", $headers)->assertDownload($file->filename);
    $this->deleteJson("/api/apps/{$app->id}/files/{$file->id}", [], $headers)->assertNotFound();

    Storage::disk('local')->assertExists($file->path);
});

test('upload supplied ACL is persisted and enforced', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $reader = AppUser::factory()->create(['app_id' => $app->id]);
    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    $upload = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->createWithContent('shared.txt', 'shared contents'),
        'acl' => ['read' => ['users' => [$reader->id]]],
    ], fileSecuritySessionHeaders($app, $owner))->assertCreated();

    $file = File::query()->findOrFail($upload->json('data.id'));
    expect($file->acl)->toBe(['read' => ['users' => [$reader->id]]]);

    $this->get("/api/apps/{$app->id}/files/{$file->id}", fileSecuritySessionHeaders($app, $reader))
        ->assertDownload($file->filename);
    $this->get("/api/apps/{$app->id}/files/{$file->id}", fileSecuritySessionHeaders($app, $stranger))
        ->assertNotFound();
});

test('expired app user sessions cannot reach file routes', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $file = File::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
    ]);
    Storage::disk('local')->put($file->path, 'owned');

    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->expired()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
    ]);
    $headers = ['X-Mozia-Session-Token' => $rawToken];

    $this->getJson("/api/apps/{$app->id}/files", $headers)->assertUnauthorized();
    $this->get("/api/apps/{$app->id}/files/{$file->id}", $headers)->assertUnauthorized();
    $this->deleteJson("/api/apps/{$app->id}/files/{$file->id}", [], $headers)->assertUnauthorized();

    Storage::disk('local')->assertExists($file->path);
});
