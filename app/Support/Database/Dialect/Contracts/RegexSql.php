<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Query\Regex\PortableRegex;

/**
 * `$regex` matching (D3): a pattern in the portable subset, with the same meaning on
 * every engine.
 */
interface RegexSql
{
    /**
     * A predicate: the string expression $expr matches the pattern bound to its one
     * placeholder. The value bound is render()'s output, never the caller's text.
     */
    public function matches(string $expr): string;

    /** The pattern as this engine's regex library must read it to mean what D3 says. */
    public function render(PortableRegex $regex): string;
}
