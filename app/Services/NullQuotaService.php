<?php

namespace App\Services;

use App\Contracts\QuotaServiceInterface;
use Modules\Apps\app\Models\App;

/**
 * No-op quota service for OSS mode when mozia-cloud is not installed.
 * Always allows operations; no enforcement.
 */
class NullQuotaService implements QuotaServiceInterface
{
    public function checkQuota(App $app, string $operation): ?array
    {
        return null;
    }

    public function checkStorageQuotaForUpload(App $app, int $incomingBytes): ?array
    {
        return null;
    }

    public function forgetStorageUsage(App $app): void
    {
        // No-op
    }

    public function reserveStorage(App $app, int $bytes, string $token): ?array
    {
        // Self-hosted installations have no limits, so there is nothing to reserve
        // and nothing a reservation could refuse.
        return null;
    }

    public function commitStorageReservation(App $app, string $token): void
    {
        // No-op
    }

    public function releaseStorageReservation(App $app, string $token): void
    {
        // No-op
    }

    public function guardRecordCreation(App $app): ?array
    {
        // Self-hosted installations have no record ceiling to enforce.
        return null;
    }
}
