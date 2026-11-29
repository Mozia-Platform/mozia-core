<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\ChecksBackupTool;
use App\Support\Database\Dialect\ChecksLegacyRecordShapes;
use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\RequirementCheck;
use Illuminate\Database\Connection;
use Throwable;

/**
 * PostgreSQL lines of deployment-check beyond the `database` row, which stays in the
 * command (its version contract and text are unchanged). Contract 4.6.
 */
class PostgresRequirements implements EngineRequirements
{
    use ChecksBackupTool;
    use ChecksLegacyRecordShapes;

    public function __construct(
        protected Connection $connection,
        protected PostgresDialect $dialect,
    ) {}

    public function checks(): array
    {
        return [
            $this->unicodeCtype(),
            $this->legacyRecordShapesCheck($this->connection, $this->dialect->recordShapes()),
            $this->backupToolCheck($this->connection, Engine::Postgres),
        ];
    }

    /**
     * [PG-CHANGE D1, deployment-check only: PGC-7] Case-insensitive search (D1) folds case
     * with lower(), which follows the database's LC_CTYPE. Under C or POSIX it folds ASCII
     * letters only, so the guaranteed Unicode repertoire would not match case-insensitively.
     * An ICU collation in the server makes the folding independent of the ctype.
     */
    protected function unicodeCtype(): RequirementCheck
    {
        try {
            $icu = (int) $this->connection->selectOne("select count(*) as n from pg_collation where collname = 'und-x-icu'")->n > 0;
            $ctype = (string) $this->connection->selectOne('select datctype from pg_database where datname = current_database()')->datctype;
        } catch (Throwable $e) {
            return new RequirementCheck('database_unicode', RequirementCheck::WARN, 'Could not be checked ('.get_class($e).').');
        }

        $utf8 = preg_match('/utf-?8/i', $ctype) === 1 && ! in_array(strtoupper($ctype), ['C', 'POSIX'], true);

        return match (true) {
            $icu => new RequirementCheck('database_unicode', RequirementCheck::OK, "ICU collations are available (und-x-icu); LC_CTYPE is {$ctype}."),
            $utf8 => new RequirementCheck('database_unicode', RequirementCheck::OK, "LC_CTYPE is {$ctype}: case-insensitive search folds Unicode letters."),
            default => new RequirementCheck('database_unicode', RequirementCheck::WARN, "LC_CTYPE is {$ctype} and the server has no ICU collations: case-insensitive search folds ASCII letters only, not the documented Unicode repertoire. Use a server built with ICU, or a database created with a UTF-8 LC_CTYPE (see docs/operations/DATABASE_ENGINES.md)."),
        };
    }
}
