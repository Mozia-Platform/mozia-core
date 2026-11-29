<?php

namespace App\Support\Database\Dialect;

use Illuminate\Database\Connection;
use Throwable;

/**
 * The deployment-check line for records whose stored top-level `data` is a JSON array
 * (Stage 2 DB-21b, G1 in storage): data written before 1.2.0, served correctly but invisible
 * to search and field filters until the record is updated or canonicalised. Nothing is
 * converted here; the line counts and names the command that does it, on request.
 *
 * The predicate is the engine's RecordShapeSql::topLevelIsList() (DB-21b). The count stops
 * at LIMIT rows, so a large backlog costs a bounded read; no backlog still reads the table.
 */
trait ChecksLegacyRecordShapes
{
    protected const LEGACY_SHAPE_LIMIT = 10000;

    /**
     * @param  string  $topLevelIsList  the engine's predicate over the wrapped `records.data` column
     */
    protected function legacyRecordShapesCheck(Connection $connection, string $topLevelIsList): RequirementCheck
    {
        try {
            $count = $connection->query()
                ->fromSub($connection->table('records')->select('id')->whereRaw($topLevelIsList)->limit(self::LEGACY_SHAPE_LIMIT + 1), 'legacy')
                ->count();
        } catch (Throwable $e) {
            return new RequirementCheck('record_shapes', RequirementCheck::INFO, 'Not checked ('.get_class($e).'); run it again after `php artisan migrate`.');
        }

        if ($count === 0) {
            return new RequirementCheck('record_shapes', RequirementCheck::OK, 'No record stores list-shaped top-level data.');
        }

        $shown = $count > self::LEGACY_SHAPE_LIMIT ? 'More than '.self::LEGACY_SHAPE_LIMIT : (string) $count;

        return new RequirementCheck('record_shapes', RequirementCheck::WARN, "{$shown} record(s) store list-shaped top-level data written before 1.2.0. They are served as objects, but search and field filters do not match them until each is updated. Review them with `php artisan mozia:records:canonicalize-shapes` (a dry run unless --apply).");
    }
}
