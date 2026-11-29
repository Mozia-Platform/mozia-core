<?php

namespace App\Support\Query\Regex;

/** `[...]` or `[^...]` of literal code points and ranges inside 0-9, a-z or A-Z. */
final class RegexNodeBracket implements RegexNode
{
    /**
     * Escaped inside the brackets on every engine: the bracket syntax itself; `&`, `{`, `}`
     * and `$`, which ICU set syntax can read as an operator, a string element or a
     * variable; and `/`, so the pattern can sit between PCRE delimiters (PHP finds the
     * closing delimiter without regard to brackets). A backslash before any of these is a
     * literal on PostgreSQL ARE (backslash stays special inside ARE brackets), ICU and
     * PCRE alike.
     */
    public const SPECIAL = ['\\', ']', '[', '^', '-', '&', '{', '}', '$', '/'];

    /**
     * @param  array<int, string|array{0: string, 1: string}>  $items  a code point, or a range [from, to]
     */
    public function __construct(
        public readonly bool $negated,
        public readonly array $items,
    ) {}

    public function render(RegexFlavour $flavour): string
    {
        $body = '';

        foreach ($this->items as $item) {
            $body .= is_array($item) ? $item[0].'-'.$item[1] : self::literal($item);
        }

        return '['.($this->negated ? '^' : '').$body.']';
    }

    protected static function literal(string $char): string
    {
        return in_array($char, self::SPECIAL, true) ? '\\'.$char : $char;
    }
}
