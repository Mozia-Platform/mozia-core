<?php

namespace App\Support\Database\Dialect;

use App\Support\Database\Dialect\Contracts\RecordShapeSql;
use Illuminate\Database\Connection;
use Throwable;

/**
 * The deployment-check line for records whose stored top-level `data` is a JSON array
 * (Stage 2 DB-21b, G1 in storage): data written before 1.2.0, served correctly but missed by
 * search and field filters until the record is updated or canonicalised. Nothing is
 * converted here; the line counts and names the command that does it, on request. Never a
 * failure: it degrades search and filtering on those rows only.
 *
 * The predicate is the engine's RecordShapeSql::topLevelIsList() and the count is
 * LegacyRecordShapes::count() (DB-21b): every row, soft-deleted ones too, a full scan of
 * `records` with no index on the JSON type, which deployment-check can afford. On the MySQL
 * family it is always 0 (fresh installs only); the line stays, as it is engine-neutral.
 */
trait ChecksLegacyRecordShapes
{
    protected function legacyRecordShapesCheck(Connection $connection, RecordShapeSql $shapes): RequirementCheck
    {
        $topLevelIsList = $shapes->topLevelIsList($connection->getQueryGrammar()->wrap('records.data'));

        try {
            $legacy = $connection->table('records')->whereRaw($topLevelIsList)->count();
        } catch (Throwable $e) {
            return new RequirementCheck('record_shapes', RequirementCheck::INFO, 'Not checked ('.get_class($e).'); run it again after `php artisan migrate`.');
        }

        return $legacy === 0
            ? new RequirementCheck('record_shapes', RequirementCheck::OK, 'Every record stores its top-level data as an object.')
            : new RequirementCheck('record_shapes', RequirementCheck::WARN, "{$legacy} record(s) written before 1.2.0 store top-level data as a list: they are served as objects, but search and field filters miss them until updated. Run `php artisan mozia:records:canonicalize-shapes` (dry run), back up, then add --apply.");
    }
}
