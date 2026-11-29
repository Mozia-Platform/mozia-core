<?php

namespace App\Support\Query\Regex;

/**
 * One node of a parsed portable pattern (D3). Every node renders itself for an engine
 * flavour; the constructs the portable subset admits mean the same thing on all of them.
 */
interface RegexNode
{
    public function render(RegexFlavour $flavour): string;
}
