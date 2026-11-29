<?php

namespace App\Support\Query\Regex;

/** One literal code point. */
final class RegexNodeLiteral implements RegexNode
{
    /**
     * Escaped wherever some engine gives the character a meaning outside a bracket
     * expression; `/` too, so the pattern can sit between PCRE delimiters. A backslash
     * before any of these is a literal on every engine.
     */
    public const SPECIAL = ['.', '^', '$', '|', '(', ')', '[', ']', '{', '}', '*', '+', '?', '\\', '/'];

    public function __construct(public readonly string $char) {}

    public function render(RegexFlavour $flavour): string
    {
        return in_array($this->char, self::SPECIAL, true) ? '\\'.$this->char : $this->char;
    }
}
