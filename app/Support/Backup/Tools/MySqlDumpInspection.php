<?php

namespace App\Support\Backup\Tools;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * What a mysqldump / mariadb-dump file holds, read in one streaming pass (Stage 2 DB-12;
 * QA2-DB12-1, -2, -3). Nothing here touches a database.
 *
 *  - The statements a restore must never run: USE, CREATE / DROP DATABASE or SCHEMA, DROP
 *    TABLE, including inside MySQL's executable comments. A dump made with --databases
 *    carries USE and CREATE DATABASE, which would switch a restore into the source database;
 *    mysqldump's default --add-drop-table drops before it creates.
 *  - The tables it creates, the tables it has a data section for ("-- Dumping data for
 *    table", absent under --no-data), whether it was cut by --where ("-- WHERE:"), and the
 *    rows each table's INSERT statements carry.
 *  - The header and the "-- Dump completed on" trailer the client writes last.
 *
 * Row counting expects the clients' own output: one INSERT statement per line (extended or
 * not), values as literals. Quoted strings are removed first, so separators inside them do
 * not count. Any other layout counts wrongly and is refused, never accepted.
 */
final class MySqlDumpInspection
{
    /**
     * @param  list<string>  $tables  CREATE TABLE, in order
     * @param  list<string>  $dataTables  "-- Dumping data for table" sections
     * @param  array<string, int>  $rows  rows in each table's INSERT statements
     */
    public function __construct(
        public readonly string $head,
        public readonly array $tables,
        public readonly array $dataTables,
        public readonly array $rows,
        public readonly ?string $forbidden,
        public readonly bool $partial,
        public readonly string $trailer,
    ) {}

    public static function of(string $file): self
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        $head = '';
        $tables = [];
        $dataTables = [];
        $rows = [];
        $forbidden = null;
        $partial = false;
        $trailer = '';

        try {
            for ($n = 0; ($line = fgets($handle)) !== false; $n++) {
                if ($n < 8) {
                    $head .= $line;
                }

                if (trim($line) !== '') {
                    $trailer = rtrim($line);
                }

                if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`((?:[^`]|``)+)`(?:\s*\([^)]*\))?\s+VALUES\s*/', $line, $m) === 1) {
                    $table = str_replace('``', '`', $m[1]);
                    $rows[$table] = ($rows[$table] ?? 0) + self::tuples(substr($line, strlen($m[0])));

                    continue;
                }

                if (str_starts_with($line, '--')) {
                    if (preg_match('/^-- Dumping data for table `((?:[^`]|``)+)`/', $line, $m) === 1) {
                        $dataTables[] = str_replace('``', '`', $m[1]);
                    } elseif (str_starts_with($line, '-- WHERE:')) {
                        $partial = true;
                    }

                    continue;
                }

                if (preg_match('/^CREATE TABLE `((?:[^`]|``)+)`/', $line, $m) === 1) {
                    $tables[] = str_replace('``', '`', $m[1]);

                    continue;
                }

                // Executable comments run: /*!40000 DROP DATABASE ... */ is a statement.
                $statement = preg_replace('~/\*M?!\d*\s?|\*/~', '', $line) ?? $line;

                if ($forbidden === null
                    && preg_match('/^\s*(USE\s|CREATE\s+(DATABASE|SCHEMA)\b|DROP\s+(DATABASE|SCHEMA|TABLE)\b)/i', $statement) === 1) {
                    $forbidden = mb_strimwidth(trim($statement), 0, 80, '...');
                }
            }
        } finally {
            fclose($handle);
        }

        return new self($head, $tables, $dataTables, $rows, $forbidden, $partial, $trailer);
    }

    /**
     * The number of value tuples in the rest of an INSERT line: quoted strings removed, then
     * every "),(" separates two tuples.
     */
    public static function tuples(string $values): int
    {
        $stripped = preg_replace("/'(?:[^'\\\\]++|\\\\.)*+'/s", "''", $values);

        if ($stripped === null) {
            throw new RuntimeException('An INSERT statement in the dump could not be read.');
        }

        return trim($stripped) === '' ? 0 : substr_count($stripped, '),(') + 1;
    }

    public function isComplete(): bool
    {
        return str_starts_with($this->trailer, '-- Dump completed');
    }

    /**
     * When the client finished, from "-- Dump completed on 2026-11-29 10:00:00". The client
     * writes its own local time without a zone; the official images run in UTC, so it is read
     * as UTC. Null when the dump was made with --skip-dump-date.
     */
    public function completedAt(): ?CarbonImmutable
    {
        if (preg_match('/^-- Dump completed on (\d{4}-\d{2}-\d{2})\s+(\d{1,2}):(\d{2}):(\d{2})/', $this->trailer, $m) !== 1) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', sprintf('%s %02d:%s:%s', $m[1], $m[2], $m[3], $m[4]), 'UTC') ?: null;
    }
}
