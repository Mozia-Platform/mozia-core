<?php

namespace App\Support\Query\Regex;

/** `.`: any one character, line terminators included. */
final class RegexNodeAnyChar implements RegexNode
{
    public function render(RegexFlavour $flavour): string
    {
        return $flavour->anyChar;
    }
}
