<?php

use App\Support\Query\Regex\InvalidPortableRegex;
use App\Support\Query\Regex\PortableRegex;
use App\Support\Query\Regex\RegexFlavour;

/*
| D3: the portable subset. Everything admitted means the same on PostgreSQL ARE, MySQL ICU,
| MariaDB PCRE2 and PHP PCRE; everything else is refused with its reason, before any SQL.
*/

function prxRender(string $pattern): string
{
    return PortableRegex::parse($pattern)->render(new RegexFlavour(prefix: '', anyChar: 'ANY', start: 'START', end: 'END'));
}

test('the admitted constructs parse and render construct by construct', function (string $pattern, string $rendered) {
    expect(prxRender($pattern))->toBe($rendered);
})->with([
    'literals' => ['abc', 'abc'],
    'non-ASCII literals' => ['é€😀', 'é€😀'],
    'space, hash and other plain punctuation stay literal' => ['a #b,c:d=e!f@g%h~i\'j"k<l>m&n_o-p', 'a #b,c:d=e!f@g%h~i\'j"k<l>m&n_o-p'],
    'escaped metacharacters' => ['\\.\\^\\$\\|\\(\\)\\[\\]\\{\\}\\*\\+\\?\\\\\\/\\-', '\\.\\^\\$\\|\\(\\)\\[\\]\\{\\}\\*\\+\\?\\\\\\/-'],
    'an unescaped slash is a literal, escaped for the delimiter' => ['a/b', 'a\\/b'],
    'any character' => ['a.b', 'aANYb'],
    'anchors anywhere' => ['^a$|b^', 'STARTaEND|bSTART'],
    'groups do not capture' => ['(a|b)c', '(?:a|b)c'],
    'empty group and empty branch' => ['()|a|', '(?:)|a|'],
    'quantifiers' => ['a*b+c?d{2}e{2,}f{2,5}g{0,1}', 'a*b+c?d{2}e{2,}f{2,5}g?'],
    'counts up to 255' => ['a{255}b{0,255}', 'a{255}b{0,255}'],
    'quantified group, bracket and dot' => ['(ab)+[xy]*.?', '(?:ab)+[xy]*ANY?'],
    'brackets with ranges and sub-ranges' => ['[a-z0-9A-Z][b-d3-5]', '[a-z0-9A-Z][b-d3-5]'],
    'negated bracket' => ['[^a-c]', '[^a-c]'],
    'bracket literals escaped for every engine' => ['[.$*+?(){}|/&é]', '[.\\$*+?()\\{\\}|\\/\\&é]'],
    'escaped bracket syntax' => ['[\\]\\[\\^\\-\\\\]', '[\\]\\[\\^\\-\\\\]'],
    'nested groups' => ['((a|b)(c))*', '(?:(?:a|b)(?:c))*'],
]);

test('the pattern is read by code point', function () {
    // One code point, so the quantifier applies to all of `é`, not its last byte.
    expect(PortableRegex::parse('^é{2}$')->matches('éé'))->toBeTrue()
        ->and(PortableRegex::parse('^.$')->matches('😀'))->toBeTrue()
        ->and(PortableRegex::parse('^[é]$')->matches('é'))->toBeTrue();
});

test('the reference meaning: case-sensitive, dot takes newlines, anchors are the whole string', function () {
    $p = fn (string $pattern) => PortableRegex::parse($pattern);

    expect($p('john')->matches('John'))->toBeFalse()
        ->and($p('^a.b$')->matches("a\nb"))->toBeTrue()
        ->and($p('^a$')->matches("a\n"))->toBeFalse()
        ->and($p('^b')->matches("a\nb"))->toBeFalse()
        ->and($p('a$')->matches("a\nb"))->toBeFalse()
        ->and($p('')->matches('anything'))->toBeTrue()
        ->and($p('a/b')->matches('a/b'))->toBeTrue()
        ->and($p('[/]')->matches('/'))->toBeTrue();
});

test('each construct outside the subset is refused with its reason', function (string $pattern, string $reason) {
    expect(fn () => PortableRegex::parse($pattern))->toThrow(InvalidPortableRegex::class, $reason);
})->with([
    'numbered backreference' => ['(a)\\1', 'cannot use a backreference'],
    'named backreference \\k' => ['(a)\\k<n>', 'cannot use a backreference'],
    'named backreference \\g' => ['(a)\\g1', 'cannot use a backreference'],
    'Python backreference' => ['(?P=n)', 'cannot use a backreference'],
    'lookahead' => ['a(?=b)', 'lookaround'],
    'negative lookahead' => ['a(?!b)', 'lookaround'],
    'lookbehind' => ['(?<=a)b', 'lookaround'],
    'negative lookbehind' => ['(?<!a)b', 'lookaround'],
    'named group' => ['(?<n>a)', 'named group'],
    'quoted named group' => ["(?'n'a)", 'named group'],
    'Python named group' => ['(?P<n>a)', 'named group'],
    'non-capturing group' => ['(?:a)', 'use ( )'],
    'atomic group' => ['(?>a)', 'atomic group'],
    'comment group' => ['(?#x)a', 'comment group'],
    'inline flags' => ['(?i)a', 'inline flags'],
    'scoped inline flags' => ['(?i:a)', 'inline flags'],
    'lazy star' => ['a*?', 'lazy quantifier'],
    'lazy plus' => ['a+?', 'lazy quantifier'],
    'lazy optional' => ['a??', 'lazy quantifier'],
    'lazy count' => ['a{1,2}?', 'lazy quantifier'],
    'possessive' => ['a*+', 'possessive quantifier'],
    'possessive count' => ['a{2}+', 'possessive quantifier'],
    'stacked quantifiers' => ['a{2}{3}', 'directly after another quantifier'],
    'stacked star' => ['a**', 'directly after another quantifier'],
    'nothing to repeat' => ['*a', 'nothing to repeat'],
    'nothing to repeat after a bar' => ['a|+b', 'nothing to repeat'],
    'nothing to repeat in a group' => ['(?a)', 'inline flags'],
    'count with nothing to repeat' => ['{2}a', 'nothing to repeat'],
    'repeated anchor' => ['^*a', 'cannot repeat an anchor'],
    'count over 255' => ['a{256}', 'over 255'],
    'upper count over 255' => ['a{1,1000}', 'over 255'],
    'minimum above maximum' => ['a{3,2}', 'minimum is above its maximum'],
    'open-ended low count' => ['a{,3}', 'write \\{'],
    'malformed count' => ['a{x}', 'write \\{'],
    'unescaped closing brace' => ['a}', 'write \\}'],
    'unescaped closing bracket' => ['a]', 'write \\]'],
    'unmatched open paren' => ['(a', 'unmatched "("'],
    'unmatched close paren' => ['a)', 'unmatched ")"'],
    '\\d' => ['\\d', 'class escapes'],
    '\\W' => ['\\W', 'class escapes'],
    '\\s' => ['\\s', 'class escapes'],
    '\\b' => ['\\b', 'word boundaries'],
    '\\y (pg)' => ['\\y', 'word boundaries'],
    '\\m (pg)' => ['\\m', 'word boundaries'],
    '\\A' => ['\\A', 'use ^ and $'],
    '\\z' => ['\\z', 'use ^ and $'],
    '\\p{L}' => ['\\p{L}', 'Unicode property'],
    '\\x41' => ['\\x41', 'hex, octal'],
    '\\u0041' => ['\\u0041', 'hex, octal'],
    '\\0' => ['\\0', 'hex, octal'],
    '\\c' => ['\\cA', 'hex, octal'],
    '\\n' => ['\\n', 'write the character itself'],
    'unknown escape' => ['\\#', 'only . ^ $ | ( ) [ ] { } * + ? \\ / - may be escaped'],
    'unfinished escape' => ['a\\', 'unfinished escape'],
    'POSIX class' => ['[[:alpha:]]', 'POSIX classes'],
    'equivalence class' => ['[[=a=]]', 'POSIX classes'],
    'collating element' => ['[[.a.]]', 'POSIX classes'],
    'unescaped [ in a bracket' => ['[a[]', 'write \\['],
    'empty bracket' => ['[]a]', 'empty bracket expression'],
    'empty negated bracket' => ['[^]', 'empty bracket expression'],
    'unterminated bracket' => ['[abc', 'unterminated bracket'],
    'leading hyphen' => ['[-a]', 'write \\-'],
    'trailing hyphen' => ['[a-]', 'write \\-'],
    'caret inside' => ['[a^]', 'write \\^'],
    'cross-class range' => ['[0-z]', 'range outside 0-9, a-z and A-Z'],
    'reversed range' => ['[z-a]', 'range outside 0-9, a-z and A-Z'],
    'punctuation range' => ['[!-/]', 'range outside 0-9, a-z and A-Z'],
    'non-ASCII range' => ['[à-ü]', 'range outside 0-9, a-z and A-Z'],
    'escaped range end' => ['[a-\\z]', 'range outside 0-9, a-z and A-Z'],
    'escape inside a bracket' => ['[\\d]', 'inside a bracket expression'],
    'embedded options' => ['***:a', 'embedded options'],
    'invalid UTF-8' => ["a\xC3", 'valid UTF-8'],
]);

test('a refusal names the position', function () {
    expect(fn () => PortableRegex::parse('ab\\d'))->toThrow(InvalidPortableRegex::class, '(at position 3)')
        ->and(fn () => PortableRegex::parse('éa*?'))->toThrow(InvalidPortableRegex::class, '(at position 4)');
});
