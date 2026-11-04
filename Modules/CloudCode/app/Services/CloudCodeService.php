<?php

namespace Modules\CloudCode\app\Services;

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use Modules\CloudCode\app\Events\RecordDeleted;
use Modules\CloudCode\app\Events\RecordSaved;
use Modules\CloudCode\app\Events\RecordSaving;
use Modules\Records\app\Models\Record;

class CloudCodeService
{
    /**
     * Fire the BeforeSave event for a record.
     */
    public function fireBeforeSave(Record $record, string $action = 'create'): void
    {
        RecordSaving::dispatch($record, $action);
    }

    /**
     * Fire the AfterSave event for a record.
     */
    public function fireAfterSave(Record $record, string $action = 'create'): void
    {
        RecordSaved::dispatch($record, $action);
    }

    /**
     * Fire the AfterDelete event for a record.
     */
    public function fireAfterDelete(Record $record): void
    {
        RecordDeleted::dispatch($record);
    }

    /**
     * Dispatch a cloud function job.
     *
     * @param  array<string, mixed>  $payload
     */
    public function runFunction(int $appId, string $functionName, array $payload = []): void
    {
        throw new CloudCodeDisabledException;
    }
}
