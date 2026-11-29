<?php

namespace App\Support\Backup\Tools;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * What a mysqldump / mariadb-dump file holds, read in one streaming pass (Stage 2 DB-12;
 * QA2-DB12-1, -2, -3, -7, -10). Nothing here touches a database.
 *
 * Every line must be one of the kinds the clients write for a Mozia dump (one database,
 * --skip-add-drop-table, no routines, triggers or views); anything else is "unexpected" and
 * the dump is refused. An allowlist, not a list of forbidden statements, so that a statement
 * after a comment, two statements on one line, or one split over several lines cannot pass:
 *
 *  - blank lines, and comments: "--" alone or followed by whitespace;
 *  - MariaDB's first line, the sandbox-mode marker;
 *  - executable-comment SETs (`/*!40101 SET ... *\/;`, `/*M!100616 SET ... *\/;`);
 *  - CREATE TABLE blocks: the opening line, indented definition lines, and the closing
 *    ") ...;" line;
 *  - for a table created above: LOCK TABLES ... WRITE, the executable-comment ALTER TABLE ...
 *    DISABLE / ENABLE KEYS, and INSERT INTO ... VALUES lines of literal tuples;
 *  - UNLOCK TABLES, and MariaDB's `set autocommit=0;` / `commit;`.
 *
 * A statement line ends with its only ";", counted after quoted strings are removed.
 *
 * It also collects the tables created, the tables with a data section ("-- Dumping data for
 * table", absent under --no-data), whether --where cut the dump ("-- WHERE:"), the rows of
 * each table's INSERT lines, the maintenance-window tokens in one table's data, the header
 * and the "-- Dump completed on" trailer.
 */
final class MySqlDumpInspection
{
    /**
     * @param  list<string>  $tables  CREATE TABLE, in order
     * @param  list<string>  $dataTables  "-- Dumping data for table" sections
     * @param  array<string, int>  $rows  rows in each table's INSERT statements
     * @param  list<string>  $tokens  64-hex-digit strings in the token table's rows
     */
    public function __construct(
        public readonly string $head,
        public readonly array $tables,
        public readonly array $dataTables,
        public readonly array $rows,
        public readonly ?string $unexpected,
        public readonly bool $partial,
        public readonly string $trailer,
        public readonly array $tokens = [],
    ) {}

    /**
     * @param  string|null  $tokenTable  collect the maintenance-window tokens in this table's rows
     */
    public static function of(string $file, ?string $tokenTable = null): self
    {
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        $head = '';
        $tables = [];
        $dataTables = [];
        $rows = [];
        $tokens = [];
        $unexpected = null;
        $partial = false;
        $trailer = '';
        $creating = false;

        try {
            for ($n = 0; ($raw = fgets($handle)) !== false; $n++) {
                if ($n < 8) {
                    $head .= $raw;
                }

                $line = rtrim($raw, "\r\n");

                if (trim($line) !== '') {
                    $trailer = rtrim($line);
                }

                $kind = $creating
                    ? self::definitionLine($line, $creating)
                    : self::line($line, $n, $tables, $dataTables, $rows, $tokens, $partial, $creating, $tokenTable);

                if (! $kind && $unexpected === null) {
                    $unexpected = mb_strimwidth(trim($line), 0, 80, '...');
                }
            }
        } finally {
            fclose($handle);
        }

        if ($creating && $unexpected === null) {
            $unexpected = 'a CREATE TABLE statement that never ends';
        }

        return new self($head, $tables, $dataTables, $rows, $unexpected, $partial, $trailer, array_values(array_unique($tokens)));
    }

    /**
     * Inside a CREATE TABLE block: an indented definition line, or the closing line.
     */
    private static function definitionLine(string $line, bool &$creating): bool
    {
        if (str_starts_with($line, ')')) {
            $creating = false;

            return preg_match('/^\)[^;]*;$/', self::withoutStrings($line)) === 1;
        }

        return preg_match('/^\s+\S/', $line) === 1 && ! str_contains(self::withoutStrings($line), ';');
    }

    /**
     * One line outside a CREATE TABLE block: true when it is a kind the clients write.
     *
     * @param  list<string>  $tables
     * @param  list<string>  $dataTables
     * @param  array<string, int>  $rows
     * @param  list<string>  $tokens
     */
    private static function line(string $line, int $n, array &$tables, array &$dataTables, array &$rows, array &$tokens, bool &$partial, bool &$creating, ?string $tokenTable): bool
    {
        if (trim($line) === '') {
            return true;
        }

        if (preg_match('/^--(\s|$)/', $line) === 1) {
            if (preg_match('/^-- Dumping data for table `((?:[^`]|``)+)`/', $line, $m) === 1) {
                $dataTables[] = str_replace('``', '`', $m[1]);
            } elseif (str_starts_with($line, '-- WHERE:')) {
                $partial = true;
            }

            return true;
        }

        if ($n === 0 && preg_match('~^/\*M!999999\\\\- enable the sandbox mode \*/\s*$~', $line) === 1) {
            return true;
        }

        if (preg_match('/^INSERT INTO `((?:[^`]|``)+)` VALUES /', $line, $m) === 1) {
            $table = str_replace('``', '`', $m[1]);
            $values = substr($line, strlen($m[0]));
            $stripped = self::withoutStrings($values);

            // Literal tuples only, and the line's one ";" at its end.
            if (! in_array($table, $tables, true) || preg_match('/^\([^;()]*+\)(?:,\([^;()]*+\))*+;$/', $stripped) !== 1) {
                return false;
            }

            $rows[$table] = ($rows[$table] ?? 0) + substr_count($stripped, '),(') + 1;

            if ($table === $tokenTable && preg_match_all("/'([0-9a-f]{64})'/", $values, $found) > 0) {
                array_push($tokens, ...$found[1]);
            }

            return true;
        }

        if (preg_match('/^CREATE TABLE `((?:[^`]|``)+)` \($/', $line, $m) === 1) {
            $tables[] = str_replace('``', '`', $m[1]);
            $creating = true;

            return true;
        }

        $known = static fn (string $quoted): bool => in_array(str_replace('``', '`', $quoted), $tables, true);

        if (preg_match('/^LOCK TABLES `((?:[^`]|``)+)` WRITE;$/', $line, $m) === 1) {
            return $known($m[1]);
        }

        if (preg_match('~^/\*!\d{5} ALTER TABLE `((?:[^`]|``)+)` (?:DISABLE|ENABLE) KEYS \*/;$~', $line, $m) === 1) {
            return $known($m[1]);
        }

        if (preg_match('~^/\*M?!\d{5,6} SET (.*) \*/;$~', $line, $m) === 1) {
            $body = self::withoutStrings($m[1]);

            return ! str_contains($body, ';') && ! str_contains($body, '*/') && ! str_contains($body, '/*');
        }

        return in_array($line, ['UNLOCK TABLES;', 'set autocommit=0;', 'commit;'], true);
    }

    /** The text with every single-quoted string emptied, so separators inside them vanish. */
    private static function withoutStrings(string $text): string
    {
        $stripped = preg_replace("/'(?:[^'\\\\]++|\\\\.)*+'/s", "''", $text);

        if ($stripped === null) {
            throw new RuntimeException('A line in the dump could not be read.');
        }

        return $stripped;
    }

    /**
     * The number of value tuples in the rest of an INSERT line: quoted strings removed, then
     * every "),(" separates two tuples.
     */
    public static function tuples(string $values): int
    {
        $stripped = self::withoutStrings($values);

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
