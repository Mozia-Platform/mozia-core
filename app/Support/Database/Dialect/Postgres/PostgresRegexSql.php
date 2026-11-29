<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\RegexSql;

class PostgresRegexSql implements RegexSql
{
    public function matches(string $expr): string
    {
        return "{$expr} ~ ?";
    }
}
