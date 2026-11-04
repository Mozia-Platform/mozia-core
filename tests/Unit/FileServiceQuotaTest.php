<?php

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Exceptions\QuotaExceededException;
use App\Models\User;
use App\Services\NullQuotaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Files\app\Models\File;
use Modules\Files\app\Services\FileService;
use Tests\TestCase;

uses(TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * The upload path takes space before it uses it, and gives it back if it fails.
 *
 * These assert the *contract* — who is called, with what, and in which order. Whether
 * the reservation is genuinely atomic is a property of the implementation behind the
 * interface and cannot be shown here: core ships NullQuotaService, which has nothing to
 * enforce. The concurrency proof lives in the cloud package's
 * tests/Concurrency/storage_reservation_race.php, against real PostgreSQL.
 */
test('an upload that cannot be reserved is refused before anything is written', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $file = UploadedFile::fake()->create('video.mp4', 2048, 'video/mp4');

    $mock = Mockery::mock(QuotaServiceInterface::class);
    $mock->shouldReceive('reserveStorage')
        ->once()
        ->withArgs(function ($resolvedApp, int $incomingBytes, string $token) use ($app, $file): bool {
            return $resolvedApp->id === $app->id
                && $incomingBytes === $file->getSize()
                && $token !== '';
        })
        ->andReturn([
            'metric' => 'storage',
            'limit' => 1024,
            'current' => 1024,
        ]);
    $mock->shouldReceive('checkQuota')->zeroOrMoreTimes()->andReturnNull();

    app()->instance(QuotaServiceInterface::class, $mock);

    expect(fn () => app(FileService::class)->upload($app, null, $file))
        ->toThrow(QuotaExceededException::class);

    expect(File::query()->count())->toBe(0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('a successful upload commits the reservation it was granted', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $uploadedFile = UploadedFile::fake()->create('asset.bin', 8, 'application/octet-stream');

    $reserved = null;

    $quota = Mockery::mock(QuotaServiceInterface::class);
    $quota->shouldReceive('reserveStorage')
        ->once()
        ->withArgs(function (App $resolvedApp, int $bytes, string $token) use ($app, $uploadedFile, &$reserved): bool {
            $reserved = $token;

            return $resolvedApp->id === $app->id && $bytes === $uploadedFile->getSize();
        })
        ->andReturnNull();
    // The same token, so the commit cannot retire somebody else's reservation.
    $quota->shouldReceive('commitStorageReservation')
        ->once()
        ->withArgs(function (App $resolvedApp, string $token) use (&$reserved): bool {
            return $token === $reserved;
        });
    $quota->shouldReceive('releaseStorageReservation')->never();
    $quota->shouldReceive('forgetStorageUsage')
        ->twice()
        ->withArgs(fn (App $resolvedApp): bool => $resolvedApp->id === $app->id);

    $usage = Mockery::mock(QuotaUsageTrackerInterface::class);
    $usage->shouldReceive('incrementStorageUsage')
        ->once()
        ->with($app, $uploadedFile->getSize());

    app()->instance(QuotaServiceInterface::class, $quota);
    app()->instance(QuotaUsageTrackerInterface::class, $usage);

    $service = app(FileService::class);
    $file = $service->upload($app, null, $uploadedFile);

    expect($service->delete($file))->toBeTrue();

    Storage::disk('local')->assertMissing($file->path);
    $this->assertSoftDeleted('files', ['id' => $file->id]);
});

test('a failed write releases the reservation and leaves nothing behind', function (): void {
    Storage::fake('local');

    $app = App::factory()->create();
    $uploadedFile = UploadedFile::fake()->create('asset.bin', 8, 'application/octet-stream');

    $reserved = null;

    $quota = Mockery::mock(QuotaServiceInterface::class);
    $quota->shouldReceive('reserveStorage')
        ->once()
        ->withArgs(function (App $a, int $b, string $token) use (&$reserved): bool {
            $reserved = $token;

            return true;
        })
        ->andReturnNull();
    $quota->shouldReceive('releaseStorageReservation')
        ->once()
        ->withArgs(function (App $a, string $token) use (&$reserved): bool {
            return $token === $reserved;
        });
    $quota->shouldReceive('commitStorageReservation')->never();
    $quota->shouldReceive('forgetStorageUsage')->zeroOrMoreTimes();

    $usage = Mockery::mock(QuotaUsageTrackerInterface::class);
    $usage->shouldReceive('incrementStorageUsage')->never();

    app()->instance(QuotaServiceInterface::class, $quota);
    app()->instance(QuotaUsageTrackerInterface::class, $usage);

    // A write that fails after the object is on disk: the row never lands, so without a
    // release the app would lose that space until the reservation expired.
    File::creating(fn (): never => throw new RuntimeException('write failed'));

    try {
        expect(fn () => app(FileService::class)->upload($app, null, $uploadedFile))
            ->toThrow(RuntimeException::class);
    } finally {
        File::flushEventListeners();
    }

    expect(File::query()->withTrashed()->count())->toBe(0);
    expect(Storage::disk(config('filesystems.default'))->allFiles())->toBe([]);
});

test('a self-hosted install reserves nothing and refuses nothing', function (): void {
    $app = App::factory()->create();
    $quota = new NullQuotaService;

    expect($quota->reserveStorage($app, PHP_INT_MAX, 'tok'))->toBeNull();

    // Both are no-ops, and neither may throw: core calls them on every upload.
    $quota->commitStorageReservation($app, 'tok');
    $quota->releaseStorageReservation($app, 'tok');

    expect($quota->checkStorageQuotaForUpload($app, PHP_INT_MAX))->toBeNull();
});
