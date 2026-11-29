<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RegexSql;
use App\Support\Query\Regex\PortableRegex;
use App\Support\Query\Regex\RegexFlavour;
use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use PDOException;

/**
 * MySQL's REGEXP is ICU, MariaDB's is PCRE2. One rendering serves both, because each
 * construct the portable subset admits is spelled the same in the two libraries:
 *
 *   (?-imsx)  pins the options a collation or the server can switch on: a `_ci`
 *             collation makes both case-insensitive, and MariaDB's `default_regex_flags`
 *             can set MULTILINE, DOTALL or EXTENDED. Also keeps the pattern non-empty
 *             (MySQL refuses an empty one).
 *   (?s:.)    `.` reaches line terminators, as on PostgreSQL.
 *   \z        the very end; `$` would also match before a final newline.
 *
 * REGEXP rather than MySQL's REGEXP_LIKE(e, p, 'c'): MariaDB has no REGEXP_LIKE, and the
 * inline `(?-i)` already makes the match case-sensitive on both.
 */
class MySqlFamilyRegexSql implements RegexSql
{
    /** ER_REGEXP_ERROR: MariaDB's code for every PCRE2 failure, error or warning. */
    protected const MARIADB_REGEX_ERROR = 1139;

    /**
     * C1 (contract 4.12, form T): the subject is JSON_UNQUOTE text, utf8mb4_bin and COERCIBLE,
     * which the server refuses to put beside the pattern parameter in the connection
     * collation (1267). It is converted to character text with an explicit utf8mb4_bin here,
     * where it is consumed: never binary (ICU refuses binary subjects, 3995; PCRE2 would match
     * bytes, not code points), and never compared, so utf8mb4_bin's PAD SPACE plays no part.
     * The explicit collation also keeps PCRE2 from switching on CASELESS, as a `_ci` one would.
     */
    public function matches(string $expr): string
    {
        return "CONVERT({$expr} USING utf8mb4) COLLATE utf8mb4_bin REGEXP ?";
    }

    public function render(PortableRegex $regex): string
    {
        return $regex->render(new RegexFlavour(prefix: '(?-imsx)', anyChar: '(?s:.)', start: '^', end: '\z'));
    }

    /**
     * Probe run 173, C2: when PCRE2 gives up (match limit, depth limit), MariaDB does not
     * fail the statement. It adds Warning 1139 "Regex error 'match limit exceeded'" and
     * treats the row as not matching, so a backtracking-heavy pattern silently dropped rows.
     * The warning is read back right after the statement and raised as the error MariaDB
     * would have given, which the classifier maps to the time limit (422).
     *
     * MySQL's ICU raises its limits as errors (3698, 3699), so nothing is read there. Whether
     * the server is MariaDB comes from the PDO server version, without a query.
     *
     * @throws QueryException
     */
    public function raiseSuppressedFailure(Connection $connection): void
    {
        if (! $connection instanceof MySqlConnection || ! $connection->isMaria()) {
            return;
        }

        // Both are diagnostic statements: neither clears the warnings of the statement before.
        $total = (int) (array_values((array) ($connection->selectOne('SHOW COUNT(*) WARNINGS') ?? []))[0] ?? 0);
        $warnings = $connection->select('SHOW WARNINGS');

        foreach ($warnings as $warning) {
            $row = array_change_key_case((array) $warning, CASE_LOWER);

            if ((int) ($row['code'] ?? 0) === self::MARIADB_REGEX_ERROR) {
                throw $this->failure($connection, (string) ($row['message'] ?? 'Regex error'));
            }
        }

        // MariaDB keeps at most max_error_count warnings (64 by default). If some were not
        // kept, a 1139 may be among them, so the read is refused as if it were: the safe
        // answer is the same 422, never rows read as "no match" without proof.
        if ($total > count($warnings)) {
            throw $this->failure($connection, "Regex error: {$total} warnings, ".count($warnings).' kept; a match limit cannot be ruled out');
        }
    }

    protected function failure(Connection $connection, string $message): QueryException
    {
        $pdo = new PDOException($message);
        $pdo->errorInfo = ['HY000', self::MARIADB_REGEX_ERROR, $message];

        return new QueryException($connection->getName(), 'SHOW WARNINGS', [], $pdo);
    }
}
