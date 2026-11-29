<?php

namespace Modules\Files\app\Services;

use App\Contracts\QuotaServiceInterface;
use App\Contracts\QuotaUsageTrackerInterface;
use App\Events\FileDeleted;
use App\Events\FileUploaded;
use App\Exceptions\QuotaExceededException;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\UnsupportedEngineException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Files\app\Models\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileService
{
    public function __construct(
        protected QuotaServiceInterface $quotaService,
        protected QuotaUsageTrackerInterface $usageTracker,
    ) {}

    /**
     * List paginated files for an app.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForApp(App $app, int $limit = 20, int $skip = 0): array
    {
        $query = File::query()
            ->where('app_id', $app->id);

        $total = $query->count();

        $items = (clone $query)
            ->with('appUser:id,name,email')
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * The app's files one app user may read, as File::canAppUserRead() decides it, in SQL:
     * the uploader, `read.public` the JSON boolean, or a JSON integer equal to the id among
     * the values of `read.users` or `read.app_users`.
     *
     * The clauses are the record ACL's own (RecordAclSql), on every engine. Up to 1.2 the
     * query builder's `acl->read->public = true` compared the text `true` with 1 on MariaDB
     * and left public files out, `read.app_users` was not consulted, and the JSON
     * containment test also matched `5.0`, which the model refuses.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForAppUser(App $app, int $appUserId, int $limit = 20, int $skip = 0): array
    {
        $query = File::query()->where('app_id', $app->id);

        $dialect = app(DialectResolver::class)->for($query->getConnection());

        if (! $dialect->capabilities()->sqlRecordAcl) {
            throw UnsupportedEngineException::for($dialect->engine(), 'The file read ACL');
        }

        $sql = $dialect->recordAcl();
        $acl = $sql->aclColumn($query->getQuery()->getGrammar()->wrap($query->qualifyColumn('acl')));
        $grants = [
            $sql->publicRead($acl),
            $sql->principalIdGrant($acl, 'users', $appUserId),
            $sql->principalIdGrant($acl, 'app_users', $appUserId),
        ];

        $query->where(function ($query) use ($appUserId, $grants): void {
            $query->where('app_user_id', $appUserId);

            foreach ($grants as $grant) {
                $query->orWhereRaw($grant->sql, $grant->bindings);
            }
        });

        $total = $query->count();
        $items = (clone $query)
            ->with('appUser:id,name,email')
            ->latest()
            ->skip($skip)
            ->take($limit)
            ->get();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * Upload a file for an app.
     */
    public function upload(
        App $app,
        ?int $appUserId,
        UploadedFile $uploadedFile,
        ?array $acl = null,
    ): File {
        $incomingBytes = (int) $uploadedFile->getSize();

        // Reserve before writing anything. The old shape asked
        // checkStorageQuotaForUpload() and then proceeded, which is check-then-act:
        // concurrent uploads each read the same total and each believed they fitted.
        // The reservation is granted at most once for the space it names.
        $reservation = Str::uuid()->toString();
        $quotaError = $this->quotaService->reserveStorage($app, $incomingBytes, $reservation);
        if ($quotaError !== null) {
            throw new QuotaExceededException(
                $quotaError['metric'],
                $quotaError['limit'],
                $quotaError['current'],
            );
        }

        $disk = (string) config('filesystems.default', 'local');
        $extension = $uploadedFile->extension();
        $storageFilename = Str::uuid()->toString().($extension ? ".{$extension}" : '');
        $path = null;

        try {
            $path = $uploadedFile->storeAs(
                "apps/{$app->id}",
                $storageFilename,
                $disk,
            );

            if (! is_string($path)) {
                throw new \RuntimeException('File storage failed.');
            }

            $file = DB::transaction(fn (): File => File::query()->create([
                'app_id' => $app->id,
                'app_user_id' => $appUserId,
                'filename' => $uploadedFile->getClientOriginalName(),
                'path' => $path,
                'disk' => $disk,
                'mime_type' => $uploadedFile->getClientMimeType(),
                'size' => $incomingBytes,
                'acl' => $acl,
            ]));
        } catch (\Throwable $exception) {
            // Give the space back before rethrowing, or a failing disk would consume the
            // app's quota one abandoned reservation at a time.
            $this->quotaService->releaseStorageReservation($app, $reservation);

            if (is_string($path)) {
                Storage::disk($disk)->delete($path);
            }

            throw $exception;
        }

        // The `files` row is now what usage reads count, so the reservation has done its
        // job and retires. Committing cannot fail open: an unknown token is a no-op, and
        // a reservation left behind expires on its own.
        $this->quotaService->commitStorageReservation($app, $reservation);

        $this->usageTracker->incrementStorageUsage($app, $incomingBytes);
        $this->quotaService->forgetStorageUsage($app);

        event(new FileUploaded($app, $file));

        return $file;
    }

    /**
     * Download a file.
     */
    public function download(File $file): StreamedResponse
    {
        $this->ensureStoredFileIsSafe($file);

        return Storage::disk($file->storageDisk())->download(
            $file->path,
            $file->filename,
            [
                'Content-Type' => $file->mime_type,
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ],
        );
    }

    /**
     * Delete a file.
     */
    public function delete(File $file): bool
    {
        $app = $file->app;
        $this->ensureStoredFileIsSafe($file);

        $disk = Storage::disk($file->storageDisk());
        if ($disk->exists($file->path) && ! $disk->delete($file->path)) {
            throw new \RuntimeException('File deletion failed.');
        }

        $result = $file->delete();

        if ($result && $app) {
            $this->quotaService->forgetStorageUsage($app);
            event(new FileDeleted($app, $file));
        }

        return $result;
    }

    protected function ensureStoredFileIsSafe(File $file): void
    {
        if (! $file->hasSafeStoragePath()) {
            abort(404, 'Resource not found.');
        }

        if (! Storage::disk($file->storageDisk())->exists($file->path)) {
            abort(404, 'Resource not found.');
        }
    }
}
