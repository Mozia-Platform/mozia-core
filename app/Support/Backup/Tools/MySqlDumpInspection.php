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
 *    DISABLE / ENABLE KEYS, and INSERT INTO ... VALUES statements of literal tuples, either
 *    on one line (mysqldump) or, as current mariadb-dump writes them, "VALUES" ending its
 *    line and one tuple per following line, each ending "," or the statement's ";";
 *  - UNLOCK TABLES, and MariaDB's `set autocommit=0;` / `commit;` (`COMMIT;` from 11.8), and the plain
 *    autocommit save and restore SETs of newer mariadb-dump (AUTOCOMMIT_SETS).
 *
 * A statement line ends with its only ";", counted after quoted strings are removed.
 *
 * Lexing (QA2-DB12-11): MySQL lets an unclosed string, identifier or comment run on into
 * the next line, so each line is lexed as MySQL would and must end in the neutral state; as
 * every line starts where the last one ended, that holds for the whole stream. Outside
 * strings and identifiers, `"`, `#` and backslashes are refused, and `/*` only opens a
 * complete executable comment (`/*!...*\/`, `/*M!...*\/`) closed on the same line, with no ";"
 * inside. A line the lexer cannot read, for any reason, is refused: a misread never accepts.
 *
 * It also collects the tables created, the tables with a data section ("-- Dumping data for
 * table", absent under --no-data), whether --where cut the dump ("-- WHERE:"), the rows of
 * each table's INSERT lines, the maintenance-window tokens in one table's data, the header
 * and the "-- Dump completed on" trailer.
 */
final class MySqlDumpInspection
{
    /**
     * One whole line of SQL, in tokens that leave the lexer neutral at its end: plain code
     * without quotes, backslashes, `#`, `/`, `*` or a "--" comment (a `-` is fine unless it
     * starts "--" followed by a space, any control character or the end of the line, which
     * MySQL reads as a comment); single-quoted strings
     * (backslash and '' escapes); backtick identifiers (`` escape); complete executable
     * comments whose body has no ";", `"`, `#`, backslash, "-- " or nested "/*" outside its
     * strings; and a `/` or `*` that neither opens nor closes a comment (QA2-DB12-13).
     */
    private const LINE = <<<'RE'
~\A(?:[^'"`\\#/*\-]++|-(?!-(?:[\x00-\x20\x7F]|\z))|'(?:[^'\\]++|\\.|'')*+'|`(?:[^`]++|``)*+`|/\*M?!\d*+(?:[^'*`;"#\\/\-]++|-(?!-(?:[\x00-\x20\x7F]|\z))|/(?!\*)|\*(?!/)|'(?:[^'\\]++|\\.|'')*+'|`(?:[^`]++|``)*+`)*+\*/|/(?!\*)|\*(?!/))*+\z~s
RE;

    /**
     * The SET statements the clients write in executable comments, exactly (QA2-DB12-12):
     * mysqldump 8.4 and mariadb-dump 10.11 / 11.4 save the session settings, set the ones a
     * restore needs, and restore the saved values. Nothing else, so a dump cannot switch the
     * connection to a character set or SQL mode under which strings lex differently (sjis,
     * NO_BACKSLASH_ESCAPES) and smuggle statements past this lexer.
     */
    private const SETS = [
        '@OLD_CHARACTER_SET_CLIENT\s*=\s*@@CHARACTER_SET_CLIENT',
        '@OLD_CHARACTER_SET_RESULTS\s*=\s*@@CHARACTER_SET_RESULTS',
        '@OLD_COLLATION_CONNECTION\s*=\s*@@COLLATION_CONNECTION',
        'NAMES (?:utf8mb4|utf8mb3|utf8|binary)',
        '@OLD_TIME_ZONE\s*=\s*@@TIME_ZONE',
        "TIME_ZONE\\s*=\\s*'\\+00:00'",
        '@OLD_UNIQUE_CHECKS\s*=\s*@@UNIQUE_CHECKS,\s*UNIQUE_CHECKS\s*=\s*0',
        '@OLD_FOREIGN_KEY_CHECKS\s*=\s*@@FOREIGN_KEY_CHECKS,\s*FOREIGN_KEY_CHECKS\s*=\s*0',
        "@OLD_SQL_MODE\\s*=\\s*@@SQL_MODE,\\s*SQL_MODE\\s*=\\s*'NO_AUTO_VALUE_ON_ZERO'",
        '@OLD_NOTE_VERBOSITY\s*=\s*@@NOTE_VERBOSITY,\s*NOTE_VERBOSITY\s*=\s*0',
        '@OLD_SQL_NOTES\s*=\s*@@SQL_NOTES,\s*SQL_NOTES\s*=\s*0',
        '@saved_cs_client\s*=\s*@@character_set_client',
        'character_set_client\s*=\s*(?:utf8mb4|utf8mb3|utf8|binary)',
        'character_set_client\s*=\s*@saved_cs_client',
        'TIME_ZONE\s*=\s*@OLD_TIME_ZONE',
        'SQL_MODE\s*=\s*@OLD_SQL_MODE',
        'FOREIGN_KEY_CHECKS\s*=\s*@OLD_FOREIGN_KEY_CHECKS',
        'UNIQUE_CHECKS\s*=\s*@OLD_UNIQUE_CHECKS',
        'CHARACTER_SET_CLIENT\s*=\s*@OLD_CHARACTER_SET_CLIENT',
        'CHARACTER_SET_RESULTS\s*=\s*@OLD_CHARACTER_SET_RESULTS',
        'COLLATION_CONNECTION\s*=\s*@OLD_COLLATION_CONNECTION',
        'NOTE_VERBOSITY\s*=\s*@OLD_NOTE_VERBOSITY',
        'SQL_NOTES\s*=\s*@OLD_SQL_NOTES',
    ];

    /**
     * The plain (not executable-comment) SETs newer mariadb-dump clients write around the
     * data, exactly (the image's 11.8 client; F2 rc2): save autocommit and turn it off, and
     * put it back. Autocommit decides only when rows commit, never how a string lexes, and
     * every DDL statement commits anyway; a restore missing rows is refused by the row
     * check after it.
     */
    private const AUTOCOMMIT_SETS = [
        '@OLD_AUTOCOMMIT\s*=\s*@@AUTOCOMMIT,\s*@@AUTOCOMMIT\s*=\s*0',
        '(?:@@)?AUTOCOMMIT\s*=\s*@OLD_AUTOCOMMIT',
    ];

    /** A backtick identifier or a single-quoted string, in a line LINE accepted. */
    private const QUOTED = <<<'RE'
~`(?:[^`]++|``)*+`|'(?:[^'\\]++|\\.|'')*+'~s
RE;

    /**
     * @param  list<string>  $tables  CREATE TABLE, in order
     * @param  list<string>  $dataTables  "-- Dumping data for table" sections
     * @param  array<string, int>  $rows  rows in each table's INSERT statements
     * @param  list<string>  $tokens  64-hex-digit strings in the token table's rows
     * @param  list<string>  $unexpectedLines  every distinct unexpected line, up to 10 (the first is $unexpected)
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
        public readonly array $unexpectedLines = [],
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
        $unexpectedLines = [];
        $partial = false;
        $trailer = '';
        $creating = false;
        $inserting = null;

        try {
            for ($n = 0; ($raw = fgets($handle)) !== false; $n++) {
                if ($n < 8) {
                    $head .= $raw;
                }

                $line = rtrim($raw, "\r\n");

                if (trim($line) !== '') {
                    $trailer = rtrim($line);
                }

                $kind = match (true) {
                    $creating => self::definitionLine($line, $creating),
                    $inserting !== null => self::valuesLine($line, $inserting, $rows, $tokens, $tokenTable),
                    default => self::line($line, $n, $tables, $dataTables, $rows, $tokens, $partial, $creating, $inserting, $tokenTable),
                };

                if (! $kind) {
                    $shown = mb_strimwidth(self::redactLiterals(trim($line)), 0, 80, '...');
                    $unexpected ??= $shown;

                    if (count($unexpectedLines) < 10 && ! in_array($shown, $unexpectedLines, true)) {
                        $unexpectedLines[] = $shown;
                    }
                }
            }
        } finally {
            fclose($handle);
        }

        if ($creating && $unexpected === null) {
            $unexpected = 'a CREATE TABLE statement that never ends';
        }

        if ($inserting !== null && $unexpected === null) {
            $unexpected = 'an INSERT statement that never ends';
        }

        return new self($head, $tables, $dataTables, $rows, $unexpected, $partial, $trailer, array_values(array_unique($tokens)), $unexpectedLines);
    }

    /**
     * Replace the content of quoted string literals before an unrecognised dump line is
     * shown to the operator. A data line the lexer did not recognise could otherwise echo
     * record values to the console; SQL structure (keywords, backtick identifiers) is kept
     * for diagnostics. Single- and double-quoted literals, with doubled-quote escapes, are
     * collapsed to a marker.
     */
    private static function redactLiterals(string $line): string
    {
        return preg_replace(
            ["/'(?:[^']|'')*'/", '/"(?:[^"]|"")*"/'],
            ["'…'", '"…"'],
            $line,
        ) ?? $line;
    }

    /**
     * Inside a CREATE TABLE block: an indented definition line, or the closing line.
     */
    private static function definitionLine(string $line, bool &$creating): bool
    {
        $code = self::code($line);

        if (str_starts_with($line, ')')) {
            $creating = false;

            return $code !== null && preg_match('/^\)[^;]*;$/', $code) === 1;
        }

        return $code !== null && preg_match('/^\s+\S/', $code) === 1 && ! str_contains($code, ';');
    }

    /**
     * One line outside a CREATE TABLE block: true when it is a kind the clients write.
     *
     * @param  list<string>  $tables
     * @param  list<string>  $dataTables
     * @param  array<string, int>  $rows
     * @param  list<string>  $tokens
     * @param  string|null  $inserting  set to the table when an INSERT continues on the next lines
     */
    private static function line(string $line, int $n, array &$tables, array &$dataTables, array &$rows, array &$tokens, bool &$partial, bool &$creating, ?string &$inserting, ?string $tokenTable): bool
    {
        if (trim($line) === '') {
            return true;
        }

        // A whole-line comment only where the server and the mysql client agree it is one:
        // "--" then a space, tab, vertical tab, form feed or the end (QA2-DB12-14). After any
        // other control character the server sees a comment but the client's line splitter
        // does not, and would run client commands in it (\u, \!); such a line falls through
        // to the lexer, which refuses it.
        if (preg_match('/^--(?:[ \t\x0B\x0C]|$)/', $line) === 1) {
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

        // Every other kind is judged on the lexed line: strings emptied, nothing left open.
        $code = self::code($line);

        if ($code === null) {
            return false;
        }

        if (preg_match('/^INSERT INTO `((?:[^`]|``)+)` VALUES(?: |$)/', $code, $m) === 1) {
            $table = str_replace('``', '`', $m[1]);

            if (! in_array($table, $tables, true)) {
                return false;
            }

            // mariadb-dump: "VALUES" ends the line and the tuples follow, one per line.
            if (rtrim($m[0]) === $code) {
                $inserting = $table;

                return true;
            }

            // mysqldump: literal tuples only, and the line's one ";" at its end; a "," at the
            // end continues the statement on the next lines, as above.
            $end = self::tuplesLine(substr($code, strlen($m[0])), $line, $table, $rows, $tokens, $tokenTable);

            if ($end === ',') {
                $inserting = $table;
            }

            return $end !== null;
        }

        if (preg_match('/^CREATE TABLE `((?:[^`]|``)+)` \($/', $code, $m) === 1) {
            $tables[] = str_replace('``', '`', $m[1]);
            $creating = true;

            return true;
        }

        $known = static fn (string $quoted): bool => in_array(str_replace('``', '`', $quoted), $tables, true);

        if (preg_match('/^LOCK TABLES `((?:[^`]|``)+)` WRITE;$/', $code, $m) === 1) {
            return $known($m[1]);
        }

        if (preg_match('~^/\*!\d{5} ALTER TABLE `((?:[^`]|``)+)` (?:DISABLE|ENABLE) KEYS \*/;$~', $code, $m) === 1) {
            return $known($m[1]);
        }

        // Judged on the raw line, whose string values ('+00:00') the lexed line has emptied.
        if (preg_match('~^/\*(?:!\d{5}|M!\d{6}) SET (.*) \*/;$~', $line, $m) === 1) {
            return self::knownSet($m[1]);
        }

        // `COMMIT;` in capitals: the image's mariadb-dump 11.8 (F2 rc3). Both spellings exactly.
        if (in_array($code, ['UNLOCK TABLES;', 'set autocommit=0;', 'commit;', 'COMMIT;'], true)) {
            return true;
        }

        if (preg_match('/^SET (.+);$/i', $code, $m) === 1) {
            foreach (self::AUTOCOMMIT_SETS as $set) {
                if (preg_match('~\A'.$set.'\z~i', trim($m[1])) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A line of an INSERT whose tuples follow "VALUES" one per line (mariadb-dump): one or
     * more literal tuples ending "," (more follow) or ";" (the statement ends).
     *
     * @param  array<string, int>  $rows
     * @param  list<string>  $tokens
     */
    private static function valuesLine(string $line, ?string &$inserting, array &$rows, array &$tokens, ?string $tokenTable): bool
    {
        $code = self::code($line);
        $end = $code === null ? null : self::tuplesLine($code, $line, (string) $inserting, $rows, $tokens, $tokenTable);

        if ($end !== ',') {
            $inserting = null;
        }

        return $end !== null;
    }

    /**
     * Count the literal tuples in $values (a lexed line, strings emptied) for $table and
     * collect the window tokens from the raw $line. Returns the terminator, ";" (the
     * statement ends) or "," (it goes on), or null when the text is not tuples alone.
     *
     * @param  array<string, int>  $rows
     * @param  list<string>  $tokens
     */
    private static function tuplesLine(string $values, string $line, string $table, array &$rows, array &$tokens, ?string $tokenTable): ?string
    {
        if (preg_match('/^\([^;()]*+\)(?:,\([^;()]*+\))*+([;,])$/', $values, $m) !== 1) {
            return null;
        }

        $rows[$table] = ($rows[$table] ?? 0) + substr_count($values, '),(') + 1;

        if ($table === $tokenTable && preg_match_all("/'([0-9a-f]{64})'/", $line, $found) > 0) {
            array_push($tokens, ...$found[1]);
        }

        return $m[1];
    }

    /** One of the exact SET bodies the clients write (SETS). */
    private static function knownSet(string $body): bool
    {
        foreach (self::SETS as $set) {
            if (preg_match('~\A'.$set.'\z~i', trim($body)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The line as MySQL would lex it, with every string emptied to '' (identifiers kept), or
     * null when it does not lex to the neutral state (LINE) or the lexer fails for any reason.
     */
    private static function code(string $line): ?string
    {
        if (preg_match(self::LINE, $line) !== 1) {
            return null;
        }

        return preg_replace_callback(self::QUOTED, static fn (array $m): string => $m[0][0] === '`' ? $m[0] : "''", $line);
    }

    /**
     * The number of value tuples in the rest of an INSERT line: quoted strings removed, then
     * every "),(" separates two tuples.
     */
    public static function tuples(string $values): int
    {
        $stripped = self::code($values);

        if ($stripped === null) {
            throw new RuntimeException('The INSERT values could not be read.');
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
