<?php

use App\Enums\AppKeyType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;
use Modules\Files\app\Models\File;

/**
 * R-25-1 / O24 (PGC-10): an upload whose ACL holds a NUL (U+0000) in any key or string is
 * refused with a 422 on `acl` that never echoes the value, and nothing is stored. The id
 * lists accept objects, whose keys used to be stored as sent.
 */
test('a NUL anywhere in a file ACL is a 422 and stores nothing', function (string $acl): void {
    Storage::fake('local');
    $app = App::factory()->create();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $response = $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->create('x.txt', 1, 'text/plain'),
        'acl' => str_replace('__ID__', (string) $ann->id, $acl),
    ], ['X-Mozia-App-Key' => $key->rawKey]);

    $response->assertStatus(422)->assertJsonValidationErrors(['acl']);

    expect(File::query()->where('app_id', $app->id)->count())->toBe(0)
        ->and($response->getContent())->not->toContain("\0");
})->with([
    'key in a users object' => ['{"read": {"users": {"\u0000": __ID__}}}'],
    'key in an app_users object' => ['{"write": {"app_users": {"a\u0000b": __ID__}}}'],
]);

test('an ACL without NUL still uploads', function (): void {
    Storage::fake('local');
    $app = App::factory()->create();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $key = AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $app->id]);

    $this->postJson("/api/apps/{$app->id}/files", [
        'file' => UploadedFile::fake()->create('x.txt', 1, 'text/plain'),
        'acl' => "{\"read\": {\"users\": {\"a\": {$ann->id}}}}",
    ], ['X-Mozia-App-Key' => $key->rawKey])->assertCreated();
});
