<?php

namespace App\Contracts;

use Modules\Apps\app\Models\App;

/**
 * Interface for tracking API usage (requests, etc.).
 * Core calls this from LogApiRequest; mozia-cloud provides real implementation.
 */
interface QuotaUsageTrackerInterface
{
    /**
     * Increment request counter for real-time usage tracking.
     */
    public function incrementRequestCount(App $app): void;

    /**
     * Increment record write usage for daily aggregation.
     */
    public function incrementRecordWriteCount(App $app, int $count = 1): void;

    /**
     * Increment uploaded file metrics for daily aggregation.
     */
    public function incrementStorageUsage(App $app, int $bytes, int $filesUploaded = 1): void;
}
