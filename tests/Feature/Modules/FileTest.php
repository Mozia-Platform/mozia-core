<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;

test('app owner can upload a file', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $file = UploadedFile::fake()->create('document.pdf', 1024, 'application/pdf');

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", [
            'file' => $file,
        ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['success', 'data' => ['id', 'filename', 'mime_type', 'size']]);

    $this->assertDatabaseHas('files', [
        'app_id' => $app->id,
        'filename' => 'document.pdf',
    ]);
});

test('viewer cannot upload a file', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    $file = UploadedFile::fake()->create('test.txt', 100);

    $response = $this->actingAs($viewer, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", [
            'file' => $file,
        ]);

    $response->assertForbidden();
});

test('app owner can list files', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    \Modules\Files\app\Models\File::factory()->count(3)->create([
        'app_id' => $app->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/files");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(3, 'data')
        ->assertJsonStructure(['success', 'data', 'meta' => ['total', 'limit', 'skip']]);
});

test('file upload requires a file', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", []);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonValidationErrors(['file']);
});

test('app owner can delete a file', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    $file = \Modules\Files\app\Models\File::factory()->create([
        'app_id' => $app->id,
    ]);
    Storage::disk($file->storageDisk())->put($file->path, 'delete me');

    $response = $this->actingAs($user, 'sanctum')
        ->deleteJson("/api/apps/{$app->id}/files/{$file->id}");

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'File deleted successfully.');

    $this->assertSoftDeleted('files', ['id' => $file->id]);
});
