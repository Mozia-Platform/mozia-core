<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RegexSql;

/**
 * MySQL's REGEXP is ICU, MariaDB's is PCRE2. The portable subset and its per-engine
 * rendering are DB-5 (D3).
 */
class MySqlFamilyRegexSql implements RegexSql
{
    public function matches(string $expr): string
    {
        return "{$expr} REGEXP ?";
    }
}
