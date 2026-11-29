<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\RegexSql;
use App\Support\Query\Regex\PortableRegex;
use App\Support\Query\Regex\RegexFlavour;
use Illuminate\Database\Connection;

/**
 * PostgreSQL ARE through `~`, which is case-sensitive. ARE's defaults are already the D3
 * meaning: `.` matches a newline, and `^` and `$` are the start and end of the string
 * (newline-sensitive matching is off unless asked for). So the portable pattern renders
 * with no options.
 *
 * [PG-CHANGE D3] (PGC-3): only the portable subset reaches the engine (PortableRegexParser),
 * and the operand is the stored string only (RecordQueryBuilder), not `data->>'f'`.
 */
class PostgresRegexSql implements RegexSql
{
    public function matches(string $expr): string
    {
        return "{$expr} ~ ?";
    }

    public function render(PortableRegex $regex): string
    {
        return $regex->render(new RegexFlavour(prefix: '', anyChar: '.', start: '^', end: '$'));
    }

    /** ARE fails a statement it cannot finish (57014 under statement_timeout); nothing is only warned. */
    public function raiseSuppressedFailure(Connection $connection): void {}
}
