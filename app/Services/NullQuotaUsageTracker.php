<?php

namespace App\Services;

use App\Contracts\QuotaUsageTrackerInterface;
use Modules\Apps\app\Models\App;

/**
 * No-op usage tracker for OSS mode when mozia-cloud is not installed.
 */
class NullQuotaUsageTracker implements QuotaUsageTrackerInterface
{
    public function incrementRequestCount(App $app): void
    {
        // No-op
    }

    public function incrementRecordWriteCount(App $app, int $count = 1): void
    {
        // No-op
    }

    public function incrementStorageUsage(App $app, int $bytes, int $filesUploaded = 1): void
    {
        // No-op
    }
}
