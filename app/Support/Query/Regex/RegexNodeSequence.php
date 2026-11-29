<?php

namespace App\Support\Query\Regex;

/** Nodes matched one after another; possibly none. */
final class RegexNodeSequence implements RegexNode
{
    /** @param  array<int, RegexNode>  $nodes */
    public function __construct(public readonly array $nodes) {}

    public function render(RegexFlavour $flavour): string
    {
        return implode('', array_map(static fn (RegexNode $n): string => $n->render($flavour), $this->nodes));
    }
}
