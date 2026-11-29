<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RegexSql;
use App\Support\Query\Regex\PortableRegex;
use App\Support\Query\Regex\RegexFlavour;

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
    public function matches(string $expr): string
    {
        return "{$expr} REGEXP ?";
    }

    public function render(PortableRegex $regex): string
    {
        return $regex->render(new RegexFlavour(prefix: '(?-imsx)', anyChar: '(?s:.)', start: '^', end: '\z'));
    }
}
