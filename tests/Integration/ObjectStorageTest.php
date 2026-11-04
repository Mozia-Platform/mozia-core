<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\AppUser;
use Tests\Integration\IntegrationFixture;
use Tests\Integration\IntegrationTestCase;

/**
 * Real S3-compatible object storage.
 *
 * `Storage::fake()` proves that the application called a disk. It does not prove that
 * the configured disk works, that the credentials are right, that the endpoint is
 * reachable, or that the bytes came back. These do: every assertion below either crosses
 * HTTP to the served application or reads the object store through the S3 driver.
 */
uses(IntegrationTestCase::class);

beforeEach(function (): void {
    $this->fixture = IntegrationFixture::create('attachments');
});

afterEach(function (): void {
    $this->fixture->destroy();
});

function integrationUpload(object $test, string $contents, ?array $acl = null): array
{
    $payload = IntegrationFixture::http()
        ->withHeaders($test->fixture->masterHeaders())
        ->attach('file', $contents, 'probe.txt', ['Content-Type' => 'text/plain']);

    // A multipart body has no nesting, and `UploadFileRequest::prepareForValidation()`
    // is built for exactly that: `acl` travels as one JSON string and is decoded server
    // side. Sending bracketed field names instead (`acl[read][app_users][0]=7`) also
    // reaches the server as an array, but every value is then a *string* -- and
    // `File::appUserIds()` keeps only integers, so such an ACL names nobody. Fail-closed,
    // and a trap: the upload still answers 201.
    $response = $payload->post(
        $test->apiUrl("apps/{$test->fixture->app->id}/files"),
        $acl === null ? [] : ['acl' => json_encode($acl, JSON_THROW_ON_ERROR)],
    );

    return [$response, $response->json('data.id')];
}

it('stores an uploaded file in the object store on the configured disk', function (): void {
    $contents = 'store-probe-'.bin2hex(random_bytes(8));

    [$response, $fileId] = integrationUpload($this, $contents);

    expect($response->status())->toBe(201)
        ->and($fileId)->toBeInt();

    $row = DB::table('files')->where('id', $fileId)->first();

    // The persisted disk is authoritative, and it has to be the one we configured.
    expect($row->disk)->toBe('s3')
        ->and(config('filesystems.default'))->toBe('s3');

    // The object is really in the store, with the bytes we sent.
    expect(Storage::disk('s3')->exists($row->path))->toBeTrue()
        ->and(Storage::disk('s3')->get($row->path))->toBe($contents);

    // And it is under the app's own prefix, not somewhere a neighbour could reach.
    expect($row->path)->toStartWith("apps/{$this->fixture->app->id}/");
});

it('serves the stored bytes back over HTTP', function (): void {
    $contents = 'download-probe-'.bin2hex(random_bytes(8));
    [, $fileId] = integrationUpload($this, $contents);

    $download = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())
        ->get($this->apiUrl("apps/{$this->fixture->app->id}/files/{$fileId}"));

    expect($download->status())->toBe(200)
        ->and($download->body())->toBe($contents);
});

it('removes the object from the object store when the file is deleted', function (): void {
    [, $fileId] = integrationUpload($this, 'delete-probe-'.bin2hex(random_bytes(8)));
    $path = DB::table('files')->where('id', $fileId)->value('path');

    expect(Storage::disk('s3')->exists($path))->toBeTrue();

    $deleted = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())
        ->delete($this->apiUrl("apps/{$this->fixture->app->id}/files/{$fileId}"));

    expect($deleted->status())->toBeIn([200, 204])
        ->and(Storage::disk('s3')->exists($path))->toBeFalse();
});

it('enforces the file ACL against a real download', function (): void {
    $owner = AppUser::query()->create([
        'app_id' => $this->fixture->app->id,
        'name' => 'Owner', 'email' => 'owner+'.bin2hex(random_bytes(4)).'@integration.test',
        'password' => 'password',
    ]);
    $stranger = AppUser::query()->create([
        'app_id' => $this->fixture->app->id,
        'name' => 'Stranger', 'email' => 'stranger+'.bin2hex(random_bytes(4)).'@integration.test',
        'password' => 'password',
    ]);

    $contents = 'acl-probe-'.bin2hex(random_bytes(8));
    [, $fileId] = integrationUpload($this, $contents, ['read' => ['app_users' => [$owner->id]]]);

    // Assert the ACL actually landed before asserting it is enforced. Without this the
    // denial below could pass -- or fail -- on a file that simply has no ACL.
    $storedAcl = json_decode((string) DB::table('files')->where('id', $fileId)->value('acl'), true);
    expect($storedAcl)->toBe(['read' => ['app_users' => [$owner->id]]]);

    $strangerToken = IntegrationFixture::session($this->fixture->app->id, $stranger->id);
    $ownerToken = IntegrationFixture::session($this->fixture->app->id, $owner->id);

    $denied = IntegrationFixture::http()
        ->withHeaders(['X-Mozia-Session-Token' => $strangerToken, 'Accept' => 'application/json'])
        ->get($this->apiUrl("apps/{$this->fixture->app->id}/files/{$fileId}"));

    // A denial that confirms existence is a disclosure; this one must not.
    expect($denied->status())->toBe(404);

    $allowed = IntegrationFixture::http()
        ->withHeaders(['X-Mozia-Session-Token' => $ownerToken, 'Accept' => 'application/json'])
        ->get($this->apiUrl("apps/{$this->fixture->app->id}/files/{$fileId}"));

    expect($allowed->status())->toBe(200)
        ->and($allowed->body())->toBe($contents);

    // The object itself is still there -- the denial was authorization, not absence.
    $path = DB::table('files')->where('id', $fileId)->value('path');
    expect(Storage::disk('s3')->exists($path))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| PROD-02: the object store must not be a way around the file ACL
|--------------------------------------------------------------------------
*/

it('does not serve a stored object to an unauthenticated request', function (): void {
    $contents = 'private-probe-'.bin2hex(random_bytes(8));
    [, $fileId] = integrationUpload($this, $contents);
    $path = DB::table('files')->where('id', $fileId)->value('path');

    expect(Storage::disk('s3')->exists($path))->toBeTrue();

    // Straight at the object store, with no credentials and no signature. Mozia's file
    // ACL lives in the application; if the bucket were public, every ACL in the product
    // would be a suggestion.
    //
    // The URL comes from the driver rather than from string concatenation: a path-style
    // URL built by hand addresses a different resource under virtual-host addressing
    // (which is `.env.example`'s default and how real AWS is configured), so the test
    // would 404 on the wrong address and pass against a world-readable bucket.
    $client = Storage::disk('s3')->getClient();
    $bucket = (string) config('filesystems.disks.s3.bucket');
    $objectUrl = $client->getObjectUrl($bucket, $path);

    $direct = Http::withOptions(['http_errors' => false])
        ->timeout(15)
        ->get($objectUrl);

    expect($direct->status())->toBeIn([401, 403]);
    expect($direct->body())->not->toContain($contents);

    // And the same URL, signed, must return the object. This is what distinguishes
    // "the store refused an anonymous caller" from "the test asked the wrong address":
    // without it, an unreachable endpoint or a typo passes the assertion above.
    $signed = (string) $client->createPresignedRequest(
        $client->getCommand('GetObject', ['Bucket' => $bucket, 'Key' => $path]),
        '+5 minutes',
    )->getUri();

    $authorized = Http::withOptions(['http_errors' => false])->timeout(15)->get($signed);

    expect($authorized->status())->toBe(200)
        ->and($authorized->body())->toBe($contents);
});

it('does not list the bucket to an unauthenticated request', function (): void {
    // There must be something to disclose, or a refusal proves nothing about listing.
    integrationUpload($this, 'listing-probe-'.bin2hex(random_bytes(4)));

    $endpoint = rtrim((string) config('filesystems.disks.s3.endpoint'), '/');
    $bucket = (string) config('filesystems.disks.s3.bucket');

    $listing = Http::withOptions(['http_errors' => false])
        ->timeout(15)
        ->get("{$endpoint}/{$bucket}");

    // An anonymous listing would disclose every stored path, which is enough to target
    // the objects individually even if each one is refused. A `public-read` bucket
    // answers this with 200 and an XML body naming every key, so the status assertion is
    // the one that discriminates; the body check below only matters if a store answers
    // 200 with something else.
    expect($listing->status())->toBeIn([401, 403]);
    expect($listing->body())->not->toContain('apps/');
});

it('never claims bucket privacy it did not verify', function (): void {
    // Zenko CloudServer -- the store this suite runs against -- answers GetBucketAcl and
    // does *not* implement GetBucketPolicyStatus. So the honest verdict here is a partial
    // one, and the assertion is about the command's discipline rather than about a
    // verdict it cannot reach: it must never print the privacy claim unless both
    // mechanisms answered, and it must never report this bucket as public.
    $exitCode = Artisan::call('mozia:ensure-bucket');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->not->toContain('is PUBLIC');

    if (str_contains($output, 'UNVERIFIED')) {
        expect($output)->not->toContain('no public access');
    } else {
        expect($output)->toContain('no public access');
    }
});

it('fails under --strict exactly when privacy cannot be verified', function (): void {
    // --strict is what a deployment pipeline should run: an unsupported guarantee is a
    // failure, not a warning. Asserting the *relationship* rather than a fixed exit code
    // keeps this honest on a store that answers both calls and on one that does not.
    $plainExit = Artisan::call('mozia:ensure-bucket');
    $unverified = str_contains(Artisan::output(), 'UNVERIFIED');

    expect($plainExit)->toBe(0);

    expect(Artisan::call('mozia:ensure-bucket --strict'))->toBe($unverified ? 1 : 0);
});
