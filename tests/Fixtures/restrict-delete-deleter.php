<?php

/*
 * The delete half of tests/Feature/Database/RestrictDeleteIsolationTest.php, in its own
 * PHP process with its own database connection, at the connection's configured isolation
 * level (READ COMMITTED on every supported engine). Not a test itself.
 *
 *   argv[1] name  how this session identifies itself (RaceLocks::identify)
 *   argv[2] mode  record      RecordService::delete() of the record (A2's guardRecordDelete,
 *                             with no earlier lock: its first read is the rule lookup)
 *                 collection  CollectionService::delete() of the collection
 *   argv[3] id    the record or collection id
 *   argv[4] isolation  (optional) `repeatable-read`: run the delete under REPEATABLE READ
 *                instead, the control that shows what READ COMMITTED prevents (P5)
 *
 * Prints {"outcome": "refused"|"deleted"}, or {"outcome": "error", "error": "..."}.
 */

use App\Exceptions\RelationDeleteRestrictedException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Modules\Collections\app\Models\Collection;
use Modules\Collections\app\Services\CollectionService;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;
use Tests\Support\RaceLocks;

require __DIR__.'/../../vendor/autoload.php';

[, $name, $mode, $id] = $argv;
$isolation = $argv[4] ?? 'configured';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
RaceLocks::identify(DB::connection(), $name);

if ($isolation === 'repeatable-read') {
    // For the transactions this session starts from now on.
    DB::statement(RaceLocks::isPostgres(DB::connection())
        ? 'SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ'
        : 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
}

try {
    $mode === 'record'
        ? app(RecordService::class)->delete(Record::query()->findOrFail((int) $id))
        : app(CollectionService::class)->delete(Collection::query()->findOrFail((int) $id));

    $outcome = ['outcome' => 'deleted'];
} catch (RelationDeleteRestrictedException) {
    $outcome = ['outcome' => 'refused'];
} catch (Throwable $e) {
    $outcome = ['outcome' => 'error', 'error' => get_class($e).': '.$e->getMessage()];
}

fwrite(STDOUT, json_encode($outcome));
