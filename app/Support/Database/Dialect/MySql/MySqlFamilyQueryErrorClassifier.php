<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\QueryErrorClassifier;
use App\Support\Database\Dialect\QueryErrorKind;
use Illuminate\Database\QueryException;

/**
 * By the driver error code (`errorInfo[1]`); the SQLSTATE is HY000 for most of these. The
 * MySQL and MariaDB codes below do not collide, so one table serves both.
 *
 *   3024        MySQL: max_execution_time exceeded
 *   1969        MariaDB: max_statement_time exceeded
 *   3698, 3699  MySQL ICU: regex stack or time limit (regexp_stack_limit, regexp_time_limit)
 *   3684-3700   MySQL ICU: any other regex error
 *   1139        MariaDB PCRE2: a regex error; a match, depth or heap limit counts as the time
 *               limit, anything else as an invalid pattern
 *   1213 1205   deadlock, lock wait timeout (both)
 *
 * A portable pattern is validated before it reaches the engine, so InvalidRegex here means
 * a rendering defect, not user input. PRB-13 pins the codes.
 */
class MySqlFamilyQueryErrorClassifier implements QueryErrorClassifier
{
    public function classify(QueryException $e): ?QueryErrorKind
    {
        $code = (int) ($e->errorInfo[1] ?? 0);

        return match (true) {
            $code === 3024, $code === 1969, $code === 3698, $code === 3699 => QueryErrorKind::StatementTimeout,
            $code >= 3684 && $code <= 3700 => QueryErrorKind::InvalidRegex,
            $code === 1139 => preg_match('/limit|recursion|stack|depth|heap/i', (string) ($e->errorInfo[2] ?? $e->getMessage())) === 1
                ? QueryErrorKind::StatementTimeout
                : QueryErrorKind::InvalidRegex,
            $code === 1213 => QueryErrorKind::Deadlock,
            $code === 1205 => QueryErrorKind::LockWaitTimeout,
            default => null,
        };
    }
}
