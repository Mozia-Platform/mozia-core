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
     * with plain lower() under the database's default collation, so what matters is that
     * collation, not which collations the server could offer: with a libc default whose ctype
     * is C or POSIX, lower() folds ASCII letters only, and the guaranteed Unicode repertoire
     * would not match case-insensitively (QA2-DB3-1). When search adopts an explicit ICU
     * collation (Q2, after PRB-24), this check tests that collation instead.
     */
    protected function unicodeCtype(): RequirementCheck
    {
        try {
            $database = $this->connection->selectOne('select datlocprovider as provider, datctype as ctype, pg_encoding_to_char(encoding) as encoding from pg_database where datname = current_database()');
            $icuAvailable = (int) $this->connection->selectOne("select count(*) as n from pg_collation where collname = 'und-x-icu'")->n > 0;
        } catch (Throwable $e) {
            return new RequirementCheck('database_unicode', RequirementCheck::WARN, 'Could not be checked ('.get_class($e).').');
        }

        return self::unicodeFolding((string) $database->provider, (string) $database->ctype, (string) $database->encoding, $icuAvailable);
    }

    /**
     * Whether lower() under the database's default collation folds Unicode letters.
     *
     * @param  string  $provider  pg_database.datlocprovider: 'i' (ICU), 'c' (libc) or 'b' (builtin, PostgreSQL 17)
     * @param  bool  $icuAvailable  the server has ICU collations; reported, but lower() does not use them
     */
    public static function unicodeFolding(string $provider, string $ctype, string $encoding, bool $icuAvailable): RequirementCheck
    {
        if ($provider === 'i') {
            return new RequirementCheck('database_unicode', RequirementCheck::OK, 'The database\'s default collation uses ICU: case-insensitive search folds Unicode letters.');
        }

        if ($provider === 'b') {
            return new RequirementCheck('database_unicode', RequirementCheck::WARN, 'The database uses the builtin locale provider (PostgreSQL 17 or newer), which this check does not evaluate: its C locale folds ASCII letters only, its C.UTF-8 locale folds Unicode. Core 1.2.0 targets PostgreSQL 16 (see docs/operations/DATABASE_ENGINES.md).');
        }

        $byteCtype = in_array(strtoupper($ctype), ['C', 'POSIX'], true);

        if ($provider === 'c' && ! $byteCtype && strtoupper($encoding) === 'UTF8') {
            return new RequirementCheck('database_unicode', RequirementCheck::OK, "LC_CTYPE is {$ctype} (UTF8): case-insensitive search folds Unicode letters.");
        }

        $why = $encoding !== '' && strtoupper($encoding) !== 'UTF8'
            ? "the database encoding is {$encoding}, not UTF8"
            : "LC_CTYPE is {$ctype}";
        $icu = $icuAvailable
            ? ' The server has ICU collations, but search folds with the database\'s default collation, which does not use them.'
            : '';

        return new RequirementCheck('database_unicode', RequirementCheck::WARN, "Case-insensitive search folds ASCII letters only, not the documented Unicode repertoire: {$why}.{$icu} Use a database created with a UTF-8 LC_CTYPE, or with the ICU locale provider (see docs/operations/DATABASE_ENGINES.md).");
    }
}
