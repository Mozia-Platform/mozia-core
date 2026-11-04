<?php

namespace Modules\Files\app\Services;

use App\Enums\Permission;
use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Modules\Apps\app\Models\App;
use Modules\Files\app\Models\File;

class FileAuthorizationService
{
    public function __construct(
        protected AppKeyCapabilityRegistry $capabilities,
    ) {}

    public function canList(PrincipalDTO $principal, App $app, ?User $dashboardUser): bool
    {
        if ($principal->isAppUser()) {
            return $principal->appId === $app->id && $principal->appUserId !== null;
        }

        return $this->canPerform($principal, $app, $dashboardUser, Permission::FilesRead, 'files.read');
    }

    public function canUpload(PrincipalDTO $principal, App $app, ?User $dashboardUser): bool
    {
        if ($principal->isAppUser()) {
            return $principal->appId === $app->id && $principal->appUserId !== null;
        }

        return $this->canPerform($principal, $app, $dashboardUser, Permission::FilesUpload, 'files.upload');
    }

    public function canRead(PrincipalDTO $principal, App $app, File $file, ?User $dashboardUser): bool
    {
        if ($file->app_id !== $app->id || $principal->appId !== $app->id) {
            return false;
        }

        if ($principal->isAppUser()) {
            return $principal->appUserId !== null && $file->canAppUserRead($principal->appUserId);
        }

        return $this->canPerform($principal, $app, $dashboardUser, Permission::FilesRead, 'files.read');
    }

    public function canDelete(PrincipalDTO $principal, App $app, File $file, ?User $dashboardUser): bool
    {
        if ($file->app_id !== $app->id || $principal->appId !== $app->id) {
            return false;
        }

        if ($principal->isAppUser()) {
            return $principal->appUserId !== null && $file->canAppUserWrite($principal->appUserId);
        }

        return $this->canPerform($principal, $app, $dashboardUser, Permission::FilesDelete, 'files.delete');
    }

    protected function canPerform(
        PrincipalDTO $principal,
        App $app,
        ?User $dashboardUser,
        Permission $permission,
        string $capability,
    ): bool {
        if ($principal->appId !== $app->id) {
            return false;
        }

        if ($principal->isDashboardUser()) {
            return $dashboardUser !== null
                && $dashboardUser->id === $principal->dashboardUserId
                && $app->userHasPermission($dashboardUser, $permission);
        }

        if (! $principal->isKey() || $principal->appKey === null || ! $principal->appKey->key_type->isSecret()) {
            return false;
        }

        return $this->capabilities->allowsCapability($principal->appKey, $capability);
    }
}
