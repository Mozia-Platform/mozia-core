<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-12 -- the portable `$regex` subset means the same on pg, MySQL and MariaDB (contract 4.2, D3; DB-5).
 *
 * Every corpus pattern is written in the portable subset, tokenised here, and rendered
 * the way contract 4.2 says DB-5 will render it: groups non-capturing; `.` as `(?s:.)` and
 * `$` as `\z` for ICU and PCRE2; `REGEXP_LIKE(e, ?, 'c')` on MySQL; a `(?-i)` prefix on
 * MariaDB. The operand is the dialect's `stringValue` over a JSON document, so collation
 * and JSON unescaping are part of what is tested. The oracle is PHP PCRE (`/u`) over the
 * same rendering, applied to each subject as the engine reads it back.
 *
 * The tokeniser is the probe's own, not DB-5's parser: it exists so the corpus can only
 * contain portable constructs. The forbidden list is checked against it, and against
 * DB-5's `PortableRegex` once that class exists.
 */
uses(TestCase::class)->group('probes');

afterEach(fn () => ProbeTargets::cleanup());
afterAll(fn () => ProbeReport::write());

const PRB12_ESCAPABLE = '.^$|()[]{}*+?\\/-';

/**
 * Tokenise a portable pattern, or throw InvalidArgumentException for anything outside the subset.
 *
 * @return list<array{0: string, 1?: mixed}>
 */
function prb12Tokens(string $pattern): array
{
    $chars = mb_str_split($pattern);
    $tokens = [];
    $n = count($chars);

    for ($i = 0; $i < $n; $i++) {
        $c = $chars[$i];

        switch ($c) {
            case '\\':
                $next = $chars[++$i] ?? '';
                if ($next === '' || ! str_contains(PRB12_ESCAPABLE, $next)) {
                    throw new InvalidArgumentException("escape \\{$next}");
                }
                $tokens[] = ['lit', $next];
                break;
            case '.': $tokens[] = ['any'];
                break;
            case '^': $tokens[] = ['bol'];
                break;
            case '$': $tokens[] = ['eol'];
                break;
            case '|': $tokens[] = ['alt'];
                break;
            case '(':
                if (($chars[$i + 1] ?? '') === '?' || ($chars[$i + 1] ?? '') === '*') {
                    throw new InvalidArgumentException('group options or lookaround');
                }
                $tokens[] = ['open'];
                break;
            case ')': $tokens[] = ['close'];
                break;
            case '*': case '+': case '?':
                if (! in_array(end($tokens)[0] ?? '', ['lit', 'any', 'close', 'bracket'], true)) {
                    throw new InvalidArgumentException("quantifier {$c} with nothing to repeat");
                }
                if (in_array($chars[$i + 1] ?? '', ['?', '+'], true)) {
                    throw new InvalidArgumentException('lazy or possessive quantifier');
                }
                $tokens[] = ['quant', $c];
                break;
            case '{':
                if (! in_array(end($tokens)[0] ?? '', ['lit', 'any', 'close', 'bracket'], true)) {
                    throw new InvalidArgumentException('bound with nothing to repeat');
                }
                $close = array_search('}', array_slice($chars, $i, null, true), true);
                $body = $close === false ? '' : implode('', array_slice($chars, $i + 1, $close - $i - 1));
                if (! preg_match('/^(\d+)(,(\d*))?$/', $body, $m) || (isset($m[3]) && $m[3] !== '' && ((int) $m[3] > 255 || (int) $m[3] < (int) $m[1])) || (int) $m[1] > 255) {
                    throw new InvalidArgumentException("bound {{$body}}");
                }
                $i = $close;
                if (in_array($chars[$i + 1] ?? '', ['?', '+'], true)) {
                    throw new InvalidArgumentException('lazy or possessive bound');
                }
                $tokens[] = ['quant', '{'.$body.'}'];
                break;
            case '[':
                $negated = ($chars[$i + 1] ?? '') === '^';
                $i += $negated ? 2 : 1;
                $items = [];
                while ($i < $n && $chars[$i] !== ']') {
                    $lo = $chars[$i];
                    if ($lo === '[') {
                        throw new InvalidArgumentException('POSIX class or nested bracket');
                    }
                    if ($lo === '\\') {
                        $lo = $chars[++$i] ?? '';
                        if ($lo === '' || ! str_contains(PRB12_ESCAPABLE, $lo)) {
                            throw new InvalidArgumentException("escape \\{$lo} in bracket");
                        }
                        $items[] = [$lo, $lo];
                        $i++;

                        continue;
                    }
                    if (($chars[$i + 1] ?? '') === '-' && ($chars[$i + 2] ?? ']') !== ']') {
                        $hi = $chars[$i + 2];
                        $ok = (ctype_digit($lo) && ctype_digit($hi)) || (ctype_lower($lo) && ctype_lower($hi)) || (ctype_upper($lo) && ctype_upper($hi));
                        if (! $ok || strcmp($lo, $hi) > 0) {
                            throw new InvalidArgumentException("range {$lo}-{$hi}");
                        }
                        $items[] = [$lo, $hi];
                        $i += 3;

                        continue;
                    }
                    if ($lo === '-' || $lo === '^') {
                        throw new InvalidArgumentException("unescaped {$lo} in bracket");
                    }
                    $items[] = [$lo, $lo];
                    $i++;
                }
                if ($i >= $n || $items === []) {
                    throw new InvalidArgumentException('unterminated or empty bracket');
                }
                $tokens[] = ['bracket', [$negated, $items]];
                break;
            case ']': case '}':
                throw new InvalidArgumentException("unescaped {$c}");
            default:
                $tokens[] = ['lit', $c];
        }
    }

    return $tokens;
}

/** Render a portable pattern for 'pg' (ARE), 'icu' (MySQL), 'pcre' (MariaDB, and the PHP oracle). */
function prb12Render(string $pattern, string $flavour): string
{
    $escape = fn (string $c): string => strlen($c) === 1 && ctype_punct($c) ? '\\'.$c : $c;
    $out = '';

    foreach (prb12Tokens($pattern) as $token) {
        $out .= match ($token[0]) {
            'lit' => $escape($token[1]),
            'any' => $flavour === 'pg' ? '.' : '(?s:.)',
            'bol' => '^',
            'eol' => $flavour === 'pg' ? '$' : '\\z',
            'alt' => '|',
            'open' => '(?:',
            'close' => ')',
            'quant' => $token[1],
            'bracket' => '['.($token[1][0] ? '^' : '').implode('', array_map(
                fn (array $item) => $item[0] === $item[1] ? $escape($item[0]) : $escape($item[0]).'-'.$escape($item[1]),
                $token[1][1]
            )).']',
        };
    }

    return $out;
}

function prb12Corpus(): array
{
    return [
        'abc', '^abc$', '^abc', 'abc$', 'a.c', '^.$', '^..$', '^a.b$', '.', '^$',
        'a|b', '^(a|b)$', '^(ab)+$', '^a*$', '^a+$', '^a?$', '^a{3}$', '^a{2,}$', '^a{1,3}$', '^ab{0,255}$',
        '^[abc]+$', '^[^abc]+$', '[0-9]', '^[0-9]+$', '^[a-z]+$', '^[A-Z]+$', '^[a-zA-Z]+$', '[c-e]', '^[^0-9]*$', '^[a-c]{2,4}$',
        '\\.', 'a\\|b', 'a\\+b', '\\(a\\)', '\\[a\\]', '\\{1\\}', '\\\\', 'a\\/b', 'a\\-b', '[.]',
        '[\\-]', '[\\]]', '[\\\\]', '[\\^a]', 'é', '^é$', 'É', '😀', '^x.y$', '^.+$',
        'c$', 'b$', 'a^b', 'a$b', '(^a)', '(c$)', "a\nb", "a\rb", 'a b', '^(a|ab)(c|bcd)$',
        '^.{3}$', 'ß', 'Straße', '^[é]$', 'naïve',
    ];
}

function prb12Subjects(): array
{
    return [
        '', 'a', 'A', 'b', 'abc', 'ABC', 'aBc', 'abcd', 'xabc', "a\nb", "abc\n", "\nabc", "a\rb", "a\r\nb",
        'é', 'É', "e\u{0301}", 'naïve', 'straße', 'Straße', 'STRASSE', '😀', 'x😀y', 'x\ny', 'a b', ' a', 'a ',
        '123', '0', '12a', 'a.b', 'a|b', 'a+b', '(a)', '[a]', '{1}', '\\', 'a/b', 'a-b', '-', ']', '^',
        'aaa', 'aa', 'aaaa', 'abab', 'abcd'.str_repeat('b', 10), 'ab'.str_repeat('b', 254), 'ab'.str_repeat('b', 255),
        'cde', 'bcd', 'abcd',
    ];
}

it('PRB-12 portable patterns match the same subjects on every engine as in PHP', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb12', 'id INT PRIMARY KEY, doc '.ProbeTargets::jsonType($engine));

    $subjects = array_values(array_unique(prb12Subjects()));
    foreach ($subjects as $i => $subject) {
        // json_encode with Core's default flags: MariaDB then stores \u escapes verbatim.
        $db->insert('INSERT INTO probe_prb12 (id, doc) VALUES (?, ?)', [$i + 1, json_encode(['s' => $subject])]);
    }

    [$expr, $flavour] = match (true) {
        ProbeTargets::isPg($engine) => ["(CASE WHEN jsonb_typeof(doc->'s') = 'string' THEN doc->>'s' END)", 'pg'],
        default => ["(CASE WHEN JSON_TYPE(JSON_EXTRACT(doc, '$.\"s\"')) = 'STRING' THEN JSON_UNQUOTE(JSON_EXTRACT(doc, '$.\"s\"')) END)", ProbeTargets::isMySql($engine) ? 'icu' : 'pcre'],
    };

    $operator = match (true) {
        ProbeTargets::isPg($engine) => "{$expr} ~ ?",
        ProbeTargets::isMySql($engine) => "REGEXP_LIKE({$expr}, ?, 'c')",
        default => "{$expr} REGEXP ?",
    };

    $readBack = [];
    foreach ($db->select("SELECT id, {$expr} AS s FROM probe_prb12 ORDER BY id") as $row) {
        $readBack[(int) $row->id] = $row->s;
    }

    $mismatches = [];
    $errors = [];
    $unreadable = array_keys(array_filter($readBack, fn ($s, $id) => $s !== $subjects[$id - 1], ARRAY_FILTER_USE_BOTH));

    foreach (prb12Corpus() as $pattern) {
        $rendered = prb12Render($pattern, $flavour);
        $bound = ProbeTargets::isMariaDb($engine) ? '(?-i)'.$rendered : $rendered;

        $oracle = [];
        foreach ($readBack as $id => $subject) {
            if (preg_match("\x01".prb12Render($pattern, 'pcre')."\x01u", (string) $subject) === 1) {
                $oracle[] = $id;
            }
        }

        $result = ProbeReport::attempt(fn () => array_map('intval', array_column(
            $db->select("SELECT id FROM probe_prb12 WHERE {$operator} ORDER BY id", [$bound]), 'id'
        )));

        if (! isset($result['ok'])) {
            $errors[$pattern] = ['rendered' => $bound] + $result;

            continue;
        }

        if ($result['ok'] !== $oracle) {
            $mismatches[$pattern] = [
                'rendered' => $bound,
                'engine_only' => array_map(fn ($id) => $subjects[$id - 1], array_values(array_diff($result['ok'], $oracle))),
                'oracle_only' => array_map(fn ($id) => $subjects[$id - 1], array_values(array_diff($oracle, $result['ok']))),
            ];
        }
    }

    ProbeReport::observe('PRB-12', $engine, 'corpus_size', ['patterns' => count(prb12Corpus()), 'subjects' => count($subjects)]);
    ProbeReport::observe('PRB-12', $engine, 'subjects_not_read_back_verbatim', $unreadable);
    ProbeReport::observe('PRB-12', $engine, 'mismatches', $mismatches);
    ProbeReport::observe('PRB-12', $engine, 'errors', $errors);

    expect($unreadable)->toBe([])
        ->and($errors)->toBe([])
        ->and($mismatches)->toBe([]);
})->with(ProbeTargets::ALL)->group('PRB-12');

function prb12Forbidden(): array
{
    return [
        '(a)\\1', '(?=a)', '(?!a)', '(?<=a)', '(?<!a)', 'a*?', 'a+?', 'a??', 'a{1,2}?', 'a*+', 'a++',
        '\\b', '\\B', '\\y', '\\m', '\\M', '\\d', '\\D', '\\w', '\\W', '\\s', '\\S', '\\A', '\\Z', '\\z',
        '\\p{L}', '\\101', '\\x41', '\\u0041', '[[:alpha:]]', '(?i)a', '(?x)a', '***=a', 'a{256}', 'a{1,256}', '[a-Z]', '[à-é]',
    ];
}

it('PRB-12 the probe tokeniser refuses every forbidden construct', function (): void {
    $accepted = [];

    foreach (prb12Forbidden() as $pattern) {
        try {
            prb12Tokens($pattern);
            $accepted[] = $pattern;
        } catch (InvalidArgumentException) {
            // refused, as required
        }
    }

    expect($accepted)->toBe([]);
})->group('PRB-12');

it('PRB-12 the DB-5 portable parser refuses every forbidden construct before SQL', function (): void {
    $parser = 'App\\Support\\Query\\Regex\\PortableRegex';

    if (! class_exists($parser) || ! method_exists($parser, 'parse')) {
        $this->markTestSkipped("{$parser}::parse() is not in this tree yet (DB-5).");
    }

    $accepted = [];

    foreach (prb12Forbidden() as $pattern) {
        try {
            $parser::parse($pattern);
            $accepted[] = $pattern;
        } catch (Throwable) {
            // refused, as required
        }
    }

    ProbeReport::observe('PRB-12', 'php', 'portable_regex_accepted_forbidden', $accepted);

    expect($accepted)->toBe([]);
})->group('PRB-12');
