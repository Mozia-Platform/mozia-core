<?php

namespace App\Support\Query\Regex;

/** A greedy `*`, `+`, `?`, `{m}`, `{m,}` or `{m,n}` on one atom. */
final class RegexNodeQuantified implements RegexNode
{
    /** pg RE_DUP_MAX: the largest count every engine accepts. */
    public const MAX_COUNT = 255;

    public function __construct(
        public readonly RegexNode $atom,
        public readonly int $min,
        public readonly ?int $max,
    ) {}

    public function render(RegexFlavour $flavour): string
    {
        $quantifier = match (true) {
            $this->min === 0 && $this->max === null => '*',
            $this->min === 1 && $this->max === null => '+',
            $this->min === 0 && $this->max === 1 => '?',
            $this->max === null => '{'.$this->min.',}',
            $this->min === $this->max => '{'.$this->min.'}',
            default => '{'.$this->min.','.$this->max.'}',
        };

        return $this->atom->render($flavour).$quantifier;
    }
}
