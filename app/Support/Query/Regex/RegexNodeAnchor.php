<?php

namespace App\Support\Query\Regex;

/** `^` or `$`: the start or the end of the whole string, never of a line. */
final class RegexNodeAnchor implements RegexNode
{
    public function __construct(public readonly bool $start) {}

    public function render(RegexFlavour $flavour): string
    {
        return $this->start ? $flavour->start : $flavour->end;
    }
}
