<?php

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;

/**
 * REL-09B -- one supported upload limit, 50 MB, and every layer agrees with it.
 *
 * REL-09 read docker/nginx.conf and found no client_max_body_size: nginx's 1 MiB default
 * refused any upload over 1 MiB with its own HTML 413, while the application accepts 50 MB
 * (UploadFileRequest) and the image's PHP accepts 64 MB. The layers now line up:
 *
 *   ≤ 50 MB file             accepted (201)
 *   50 MB < file, body ≤ 64M  422 VALIDATION_ERROR, "must not exceed 50MB" (Laravel)
 *   body > 64 MB              413 PAYLOAD_TOO_LARGE, JSON -- from nginx in the image,
 *                             from Laravel's post-size check behind any other server
 *
 * The 14 MB between the file limit and the body limit is room for multipart framing and
 * the ACL fields, so a 50 MB file is never refused by the gateway.
 */
function ultOwner(): array
{
    Storage::fake('local');

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);

    return [$user, $app];
}

/** "64m" / "64M" -> bytes. */
function ultBytes(string $size): int
{
    $size = trim($size);
    $unit = strtolower(substr($size, -1));
    $number = (int) $size;

    return match ($unit) {
        'k' => $number * 1024,
        'm' => $number * 1024 * 1024,
        'g' => $number * 1024 * 1024 * 1024,
        default => (int) $size,
    };
}

it('accepts a file at exactly the 50 MB limit', function (): void {
    [$user, $app] = ultOwner();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", ['file' => UploadedFile::fake()->create('max.bin', 51200)])
        ->assertCreated();
});

it('refuses a file over 50 MB with a validation error', function (): void {
    [$user, $app] = ultOwner();

    $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/files", ['file' => UploadedFile::fake()->create('big.bin', 51201)])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.file.0', 'The file must not exceed 50MB.');
});

it('answers a body over PHP post_max_size with a JSON 413', function (): void {
    [$user, $app] = ultOwner();
    $tooLarge = ultBytes((string) ini_get('post_max_size')) + 1;

    $response = $this->actingAs($user, 'sanctum')
        ->call('POST', "/api/apps/{$app->id}/files", [], [], [], [
            'CONTENT_LENGTH' => (string) $tooLarge,
            'HTTP_ACCEPT' => 'application/json',
        ]);

    $response->assertStatus(413)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'PAYLOAD_TOO_LARGE');
    expect($response->json('message'))->toContain('50 MB');
});

it('still requires credentials before an upload is considered', function (): void {
    [, $app] = ultOwner();

    $this->postJson("/api/apps/{$app->id}/files", ['file' => UploadedFile::fake()->create('a.bin', 2048)])
        ->assertUnauthorized();
});

it('ships gateway and PHP limits that admit a 50 MB upload and bound the body', function (): void {
    $nginx = file_get_contents(base_path('docker/nginx.conf'));
    $ini = parse_ini_file(base_path('docker/php.ini'));

    expect(preg_match('/^\s*client_max_body_size\s+(\S+);/m', $nginx, $m))->toBe(1, 'docker/nginx.conf sets no client_max_body_size (nginx default: 1 MiB)');

    $gateway = ultBytes($m[1]);
    $fileLimit = 50 * 1024 * 1024;

    expect($gateway)->toBeGreaterThan($fileLimit)
        ->and($gateway)->toBeLessThanOrEqual(ultBytes($ini['post_max_size']))
        ->and(ultBytes($ini['upload_max_filesize']))->toBeGreaterThanOrEqual($fileLimit)
        ->and(ultBytes($ini['post_max_size']))->toBeGreaterThanOrEqual(ultBytes($ini['upload_max_filesize']))
        // nginx's own 413 page is HTML; the image answers the API's JSON shape instead.
        ->and($nginx)->toMatch('/error_page\s+413\s/')
        ->and($nginx)->toContain('PAYLOAD_TOO_LARGE');
});
