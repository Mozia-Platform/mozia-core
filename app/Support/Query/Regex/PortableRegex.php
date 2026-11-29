<?php

namespace App\Support\Query\Regex;

/**
 * A `$regex` pattern in the portable subset (D3), parsed. It renders for each engine
 * (RegexSql::render()) and for PHP PCRE, which is the reference the engines are tested
 * against (PRB-12) and what the realtime matcher evaluates.
 *
 * Meaning, on every engine: case-sensitive, by code point; `.` matches any character,
 * line terminators included; `^` and `$` match only at the start and end of the whole
 * string (`$` not before a final newline). The constructs are listed in
 * PortableRegexParser.
 */
final class PortableRegex
{
    public function __construct(
        public readonly string $source,
        public readonly RegexNodeAlternation $root,
    ) {}

    /**
     * @throws InvalidPortableRegex
     */
    public static function parse(string $pattern): self
    {
        return new self($pattern, (new PortableRegexParser($pattern))->parse());
    }

    public function render(RegexFlavour $flavour): string
    {
        return $flavour->prefix.$this->root->render($flavour);
    }

    /** The PHP PCRE pattern, delimiters and modifier included. */
    public function toPcre(): string
    {
        return '/'.$this->render(RegexFlavour::pcre()).'/u';
    }

    /** Whether $subject matches, by the reference semantics. */
    public function matches(string $subject): bool
    {
        return preg_match($this->toPcre(), $subject) === 1;
    }
}
