<?php

namespace App\Support\Query\Regex;

/** `( )`, rendered non-capturing: nothing reads a capture, and no backreference exists. */
final class RegexNodeGroup implements RegexNode
{
    public function __construct(public readonly RegexNodeAlternation $inner) {}

    public function render(RegexFlavour $flavour): string
    {
        return '(?:'.$this->inner->render($flavour).')';
    }
}
