<?php

namespace App\Support\Query\Regex;

/** Branches separated by `|`; one branch when there is no `|`. */
final class RegexNodeAlternation implements RegexNode
{
    /** @param  array<int, RegexNodeSequence>  $branches */
    public function __construct(public readonly array $branches) {}

    public function render(RegexFlavour $flavour): string
    {
        return implode('|', array_map(static fn (RegexNodeSequence $b): string => $b->render($flavour), $this->branches));
    }
}
