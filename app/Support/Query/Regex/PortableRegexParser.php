<?php

namespace App\Support\Query\Regex;

/**
 * Reads a pattern into the portable subset (D3), or refuses it with the reason.
 *
 * Admitted, and meaning the same on PostgreSQL ARE, MySQL ICU, MariaDB PCRE2 and PHP PCRE:
 *
 *   literal          any code point other than the metacharacters below
 *   \x               a literal x, for x in . ^ $ | ( ) [ ] { } * + ? \ / -
 *   .                any character
 *   [..] [^..]       literals (escaped as above where needed) and the ranges 0-9, a-z and
 *                    A-Z or a sub-range of one of them
 *   ^ $              start and end of the string, anywhere in the pattern
 *   |  ( )           alternation and grouping
 *   * + ? {m} {m,} {m,n}   greedy, counts up to 255
 *
 * Everything else is refused, because at least one engine reads it differently or not at
 * all: backreferences, lookaround, any `(?` group, lazy and possessive quantifiers, class
 * and boundary escapes (\d \w \s \b ...), Unicode properties, hex/octal/control escapes,
 * POSIX classes and collating elements, and `***` embedded options. Unescaped `{ } ]` that
 * are not syntax are refused too: engines disagree on whether they are literals.
 */
final class PortableRegexParser
{
    /** The characters `\` may escape into a literal. */
    public const ESCAPABLE = ['.', '^', '$', '|', '(', ')', '[', ']', '{', '}', '*', '+', '?', '\\', '/', '-'];

    /** @var array<int, string> code points */
    protected array $chars;

    protected int $pos = 0;

    public function __construct(protected string $pattern) {}

    /**
     * @throws InvalidPortableRegex
     */
    public function parse(): RegexNodeAlternation
    {
        if (! mb_check_encoding($this->pattern, 'UTF-8')) {
            throw new InvalidPortableRegex('must be valid UTF-8.');
        }

        if (str_starts_with($this->pattern, '***')) {
            throw new InvalidPortableRegex('cannot start with *** (embedded options).');
        }

        $this->chars = mb_str_split($this->pattern, 1, 'UTF-8');
        $this->pos = 0;

        $root = $this->alternation(0);

        if ($this->pos < count($this->chars)) {
            // Only an unmatched `)` stops the top-level alternation early.
            throw $this->error('has an unmatched ")"');
        }

        return $root;
    }

    protected function alternation(int $depth): RegexNodeAlternation
    {
        $branches = [$this->sequence($depth)];

        while ($this->peek() === '|') {
            $this->pos++;
            $branches[] = $this->sequence($depth);
        }

        return new RegexNodeAlternation($branches);
    }

    protected function sequence(int $depth): RegexNodeSequence
    {
        $nodes = [];

        while (($c = $this->peek()) !== null && $c !== '|' && $c !== ')') {
            $atom = $this->atom($depth);
            $nodes[] = $this->quantified($atom);
        }

        return new RegexNodeSequence($nodes);
    }

    protected function atom(int $depth): RegexNode
    {
        $c = $this->peek();

        switch ($c) {
            case '(':
                return $this->group($depth);
            case '[':
                return $this->bracket();
            case '.':
                $this->pos++;

                return new RegexNodeAnyChar;
            case '^':
            case '$':
                $this->pos++;

                return new RegexNodeAnchor($c === '^');
            case '\\':
                return new RegexNodeLiteral($this->escape(false));
            case '*':
            case '+':
            case '?':
                throw $this->error("has a quantifier \"{$c}\" with nothing to repeat");
            case '{':
                throw $this->bracePosition() !== null
                    ? $this->error('has a quantifier "{" with nothing to repeat')
                    : $this->error('has an unescaped "{" that does not start {m}, {m,} or {m,n}; write \{ for a literal brace');
            case '}':
                throw $this->error('has an unescaped "}"; write \} for a literal brace');
            case ']':
                throw $this->error('has an unescaped "]"; write \] for a literal bracket');
        }

        $this->pos++;

        return new RegexNodeLiteral($c);
    }

    protected function group(int $depth): RegexNode
    {
        if ($this->peek(1) === '?') {
            throw $this->error($this->questionGroupReason());
        }

        $this->pos++;
        $inner = $this->alternation($depth + 1);

        if ($this->peek() !== ')') {
            throw new InvalidPortableRegex('has an unmatched "(".');
        }

        $this->pos++;

        return new RegexNodeGroup($inner);
    }

    /** Why a `(?` group is refused, by what follows the `?`. */
    protected function questionGroupReason(): string
    {
        $next = $this->peek(2);
        $after = $this->peek(3);

        return match (true) {
            $next === '=' || $next === '!' || ($next === '<' && ($after === '=' || $after === '!')) => 'cannot use lookaround ((?=, (?!, (?<=, (?<!)',
            $next === '<' || $next === "'" || ($next === 'P' && $after === '<') => 'cannot use a named group; use ( )',
            $next === 'P' && $after === '=' => 'cannot use a backreference',
            $next === ':' => 'cannot use (?:...); use ( ), which does not capture anything here either',
            $next === '>' => 'cannot use an atomic group (?>...)',
            $next === '#' => 'cannot use a comment group (?#...)',
            default => 'cannot use inline flags or options ((?i), (?x), ...)',
        };
    }

    /**
     * The atom with its quantifier, if one follows.
     */
    protected function quantified(RegexNode $atom): RegexNode
    {
        $bounds = $this->quantifier();

        if ($bounds === null) {
            return $atom;
        }

        if ($atom instanceof RegexNodeAnchor) {
            throw $this->error('cannot repeat an anchor (^ or $)');
        }

        $next = $this->peek();

        if ($next === '?') {
            throw $this->error('cannot use a lazy quantifier (*?, +?, ??, {m,n}?)');
        }

        if ($next === '+') {
            throw $this->error('cannot use a possessive quantifier (*+, ++, ?+, {m,n}+)');
        }

        if ($next === '*' || ($next === '{' && $this->bracePosition() !== null)) {
            throw $this->error('cannot put a quantifier directly after another quantifier');
        }

        return new RegexNodeQuantified($atom, $bounds[0], $bounds[1]);
    }

    /**
     * Consume a quantifier at the current position.
     *
     * @return array{0: int, 1: int|null}|null
     */
    protected function quantifier(): ?array
    {
        $c = $this->peek();

        if ($c === '*' || $c === '+' || $c === '?') {
            $this->pos++;

            return match ($c) {
                '*' => [0, null],
                '+' => [1, null],
                '?' => [0, 1],
            };
        }

        if ($c !== '{') {
            return null;
        }

        $bounds = $this->bracePosition();

        if ($bounds === null) {
            throw $this->error('has an unescaped "{" that does not start {m}, {m,} or {m,n}; write \{ for a literal brace');
        }

        [$min, $max, $length] = $bounds;

        if ($min > RegexNodeQuantified::MAX_COUNT || ($max !== null && $max > RegexNodeQuantified::MAX_COUNT)) {
            throw $this->error('has a repetition count over '.RegexNodeQuantified::MAX_COUNT);
        }

        if ($max !== null && $min > $max) {
            throw $this->error("has a repetition {{$min},{$max}} whose minimum is above its maximum");
        }

        $this->pos += $length;

        return [$min, $max];
    }

    /**
     * The `{m}`, `{m,}` or `{m,n}` starting at the current position, without consuming
     * it: [min, max, length in code points], or null when the brace starts none of them.
     *
     * @return array{0: int, 1: int|null, 2: int}|null
     */
    protected function bracePosition(): ?array
    {
        $rest = implode('', array_slice($this->chars, $this->pos, 32));

        if (preg_match('/^\{(\d+)(,(\d*))?\}/', $rest, $m) !== 1) {
            return null;
        }

        $min = (int) $m[1];
        $max = ! isset($m[2]) || $m[2] === '' ? $min : (($m[3] ?? '') === '' ? null : (int) $m[3]);

        return [$min, $max, strlen($m[0])];
    }

    /**
     * A backslash escape: the literal it stands for, or the reason it is refused.
     */
    protected function escape(bool $inBracket): string
    {
        $c = $this->peek(1);

        if ($c === null) {
            throw $this->error('ends with an unfinished escape "\\"');
        }

        if (in_array($c, self::ESCAPABLE, true)) {
            $this->pos += 2;

            return $c;
        }

        $reason = match (true) {
            ctype_digit($c) && $c !== '0' => 'cannot use a backreference',
            $c === 'k' || $c === 'g' => 'cannot use a backreference',
            in_array($c, ['d', 'D', 'w', 'W', 's', 'S'], true) => "cannot use \\{$c}: class escapes are not portable; use a bracket expression such as [0-9] or [a-zA-Z0-9_]",
            in_array($c, ['b', 'B', 'y', 'Y', 'm', 'M', '<', '>'], true) => "cannot use \\{$c}: word boundaries are not portable",
            in_array($c, ['A', 'Z', 'z'], true) => "cannot use \\{$c}; use ^ and \$, which match only at the start and end of the string",
            $c === 'p' || $c === 'P' => 'cannot use a Unicode property escape (\p, \P)',
            in_array($c, ['x', 'u', 'U', 'o', 'c', 'N', '0'], true) || ctype_digit($c) => "cannot use \\{$c}: hex, octal, Unicode and control escapes are not portable; write the character itself",
            in_array($c, ['n', 'r', 't', 'f', 'v', 'e', 'a'], true) => "cannot use \\{$c}; write the character itself",
            default => "cannot use the escape \\{$c}; only . ^ \$ | ( ) [ ] { } * + ? \\ / - may be escaped",
        };

        throw $this->error($reason.($inBracket ? ' (inside a bracket expression)' : ''));
    }

    protected function bracket(): RegexNode
    {
        $this->pos++;
        $negated = false;

        if ($this->peek() === '^') {
            $negated = true;
            $this->pos++;
        }

        $items = [];

        while (true) {
            $c = $this->peek();

            if ($c === null) {
                throw new InvalidPortableRegex('has an unterminated bracket expression "[".');
            }

            if ($c === ']') {
                if ($items === []) {
                    throw $this->error('has an empty bracket expression; write \] for a literal bracket');
                }

                $this->pos++;

                return new RegexNodeBracket($negated, $items);
            }

            if ($c === '[') {
                throw in_array($this->peek(1), [':', '=', '.'], true)
                    ? $this->error('cannot use POSIX classes or collating elements ([[:alpha:]], [[=a=]], [[.a.]]); use ranges such as [a-zA-Z]')
                    : $this->error('has an unescaped "[" inside a bracket expression; write \[');
            }

            if ($c === '-') {
                throw $this->error('has an unescaped "-" outside a range; write \- for a literal hyphen');
            }

            if ($c === '^') {
                throw $this->error('has an unescaped "^" inside a bracket expression; write \^');
            }

            $escaped = $c === '\\';
            $from = $escaped ? $this->escape(true) : $c;

            if (! $escaped) {
                $this->pos++;
            }

            if ($this->peek() !== '-') {
                $items[] = $from;

                continue;
            }

            $to = $this->peek(1);

            if ($to === ']' || $to === null) {
                throw $this->error('has an unescaped "-" outside a range; write \- for a literal hyphen');
            }

            if ($escaped || $to === '\\' || ! self::isPortableRange($from, $to)) {
                throw $this->error('has a range outside 0-9, a-z and A-Z; ranges must lie inside one of them, low to high');
            }

            $this->pos += 2;
            $items[] = [$from, $to];
        }
    }

    /** Both ends inside one of 0-9, a-z, A-Z, low to high. */
    protected static function isPortableRange(string $from, string $to): bool
    {
        foreach ([['0', '9'], ['a', 'z'], ['A', 'Z']] as [$low, $high]) {
            if (strlen($from) === 1 && strlen($to) === 1
                && $low <= $from && $from <= $to && $to <= $high) {
                return true;
            }
        }

        return false;
    }

    protected function peek(int $offset = 0): ?string
    {
        return $this->chars[$this->pos + $offset] ?? null;
    }

    protected function error(string $reason): InvalidPortableRegex
    {
        return new InvalidPortableRegex("{$reason} (at position ".($this->pos + 1).').');
    }
}
