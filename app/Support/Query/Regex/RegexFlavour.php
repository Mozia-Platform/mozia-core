<?php

namespace App\Support\Query\Regex;

/**
 * How one regex engine spells the constructs whose default meaning differs between engines.
 *
 * Everything else -- literals, brackets, groups, quantifiers -- is spelled the same way on
 * PostgreSQL ARE, MySQL ICU, MariaDB PCRE2 and PHP PCRE, so the flavour only carries these.
 */
final class RegexFlavour
{
    /**
     * @param  string  $prefix  prepended to the whole pattern (inline options that pin the defaults)
     * @param  string  $anyChar  `.`: any character, line terminators included
     * @param  string  $start  `^`: the start of the string only
     * @param  string  $end  `$`: the end of the string only, not before a final newline
     */
    public function __construct(
        public readonly string $prefix,
        public readonly string $anyChar,
        public readonly string $start,
        public readonly string $end,
    ) {}

    /**
     * PHP PCRE with the `u` modifier: the test oracle (PRB-12) and the realtime matcher.
     * Without options `^` is the start only; `$` would also match before a final newline,
     * so the end is `\z`, and `.` needs `s` to reach line terminators.
     */
    public static function pcre(): self
    {
        return new self(prefix: '', anyChar: '(?s:.)', start: '^', end: '\z');
    }
}
