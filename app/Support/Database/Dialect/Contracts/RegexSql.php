<?php

namespace App\Support\Database\Dialect\Contracts;

/**
 * `$regex` matching (D3).
 */
interface RegexSql
{
    /** A predicate: $expr matches the pattern bound to its one placeholder. */
    public function matches(string $expr): string;
}
