<?php

namespace Modules\Files\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

class File extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'app_id',
        'app_user_id',
        'filename',
        'path',
        'disk',
        'mime_type',
        'size',
        'acl',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Files\database\factories\FileFactory
    {
        return \Modules\Files\database\factories\FileFactory::new();
    }

    protected function casts(): array
    {
        return [
            'acl' => 'array',
        ];
    }

    public function storageDisk(): string
    {
        return $this->disk ?: 'local';
    }

    public function canAppUserRead(int $appUserId): bool
    {
        if ($this->app_user_id === $appUserId) {
            return true;
        }

        $readAcl = $this->acl['read'] ?? [];

        return ($readAcl['public'] ?? false) === true
            || in_array($appUserId, self::appUserIds($readAcl), true);
    }

    public function canAppUserWrite(int $appUserId): bool
    {
        if ($this->app_user_id === $appUserId) {
            return true;
        }

        return in_array($appUserId, self::appUserIds($this->acl['write'] ?? []), true);
    }

    /**
     * App-user ids named by one half of a file ACL.
     *
     * Unlike records, file ACLs were never read against dashboard ids —
     * FileAuthorizationService decides dashboard access by capability, not ACL — so
     * there was no collision here. `app_users` is accepted for one consistent ACL
     * vocabulary across records and files.
     *
     * $side is whatever was stored under `read` or `write`. A scalar there names nobody
     * (a malformed grant fails closed, as on records) instead of raising a TypeError that
     * answered 500 to every read or write of the file.
     *
     * @return array<int, int>
     */
    protected static function appUserIds(mixed $side): array
    {
        if (! is_array($side)) {
            return [];
        }

        $ids = array_merge(
            is_array($side['users'] ?? null) ? $side['users'] : [],
            is_array($side['app_users'] ?? null) ? $side['app_users'] : [],
        );

        return array_values(array_filter($ids, static fn (mixed $id): bool => is_int($id)));
    }

    public function hasSafeStoragePath(): bool
    {
        $path = str_replace('\\', '/', $this->path);

        if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0")) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        if (str_starts_with($path, "apps/{$this->app_id}/")) {
            return true;
        }

        return $this->app !== null && str_starts_with($path, "apps/{$this->app->slug}/");
    }

    /**
     * Get the app this file belongs to.
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Get the app user who uploaded this file.
     */
    public function appUser(): BelongsTo
    {
        return $this->belongsTo(AppUser::class);
    }
}
