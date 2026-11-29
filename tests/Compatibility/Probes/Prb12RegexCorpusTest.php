<?php

use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\Compatibility\ProbeTargets;
use Tests\TestCase;

/**
 * PRB-12 -- the portable `$regex` subset means the same on pg, MySQL and MariaDB (contract 4.2, D3; DB-5).
 *
 * Every corpus pattern is written in the portable subset, tokenised here, and rendered
 * as DB-5 (26a3cf1) renders it: groups non-capturing; for ICU and PCRE2 one rendering with
 * a `(?-imsx)` prefix, `.` as `(?s:.)` and `$` as `\z`, bound to `REGEXP ?`. The operand is
 * the dialect's `stringValue` over a JSON document, so collation and JSON unescaping are
 * part of what is tested. The oracle is PHP PCRE (`/u`) over the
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

/**
 * Run the corpus against $operand (an SQL string expression over probe_prb12) with each
 * pattern rendered and prefixed, and compare with the PHP oracle over $readBack.
 *
 * @return array{mismatches: array, errors: array}
 */
function prb12RunCorpus(Illuminate\Database\Connection $db, string $operator, string $flavour, string $prefix, array $readBack, array $subjects): array
{
    $mismatches = [];
    $errors = [];

    foreach (prb12Corpus() as $pattern) {
        $bound = $prefix.prb12Render($pattern, $flavour);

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

    return ['mismatches' => $mismatches, 'errors' => $errors];
}

/*
 * DB-5 renders one pattern for MySQL ICU and MariaDB PCRE2: a `(?-imsx)` prefix (case
 * sensitivity, and MULTILINE/DOTALL/EXTENDED against MariaDB's default_regex_flags), `.` as
 * `(?s:.)`, `$` as `\z`. DB-5b (C1, contract 4.12 form T) binds it through
 * MySqlFamilyRegexSql::matches() on DB-4c's stringValue(): `CONVERT(<subject> USING utf8mb4)
 * COLLATE utf8mb4_bin REGEXP ?` -- both ProbeSql copies at a08f9dd; this run is asserted.
 * pg binds the ARE rendering to `~`. Two runs with the operand forced to a _ci collation
 * (with and without the prefix) are recorded only: the code's subject always carries an
 * explicit utf8mb4_bin.
 */
it('PRB-12 portable patterns match the same subjects on every engine as in PHP', function (string $engine): void {
    $db = ProbeTargets::connect($engine);
    ProbeTargets::table($db, $engine, 'probe_prb12', 'id INT PRIMARY KEY, data '.ProbeTargets::jsonType($engine));

    $subjects = array_values(array_unique(prb12Subjects()));
    foreach ($subjects as $i => $subject) {
        // json_encode with Core's default flags: MariaDB then stores \u escapes verbatim.
        $db->insert('INSERT INTO probe_prb12 (id, data) VALUES (?, ?)', [$i + 1, json_encode(['s' => $subject])]);
    }

    $expr = ProbeTargets::isPg($engine)
        ? "(CASE WHEN jsonb_typeof(data->'s') = 'string' THEN data->>'s' END)"
        : ProbeSql::stringValue('s');

    $readBack = [];
    foreach ($db->select("SELECT id, {$expr} AS s FROM probe_prb12 ORDER BY id") as $row) {
        $readBack[(int) $row->id] = $row->s;
    }
    $unreadable = array_keys(array_filter($readBack, fn ($s, $id) => $s !== $subjects[$id - 1], ARRAY_FILTER_USE_BOTH));

    if (ProbeTargets::isPg($engine)) {
        $runs = ['are' => prb12RunCorpus($db, "{$expr} ~ ?", 'pg', '', $readBack, $subjects)];
        $asserted = ['are'];
    } else {
        $ci = ProbeTargets::isMySql($engine) ? 'utf8mb4_0900_ai_ci' : 'utf8mb4_general_ci';
        $runs = [
            'db5' => prb12RunCorpus($db, ProbeSql::regexMatches($expr), 'icu', '(?-imsx)', $readBack, $subjects),
            'db5_ci_operand' => prb12RunCorpus($db, "({$expr} COLLATE {$ci}) REGEXP ?", 'icu', '(?-imsx)', $readBack, $subjects),
            'ci_operand_without_prefix' => prb12RunCorpus($db, "({$expr} COLLATE {$ci}) REGEXP ?", 'icu', '', $readBack, $subjects),
        ];
        $asserted = ['db5'];
    }

    ProbeReport::observe('PRB-12', $engine, 'corpus_size', ['patterns' => count(prb12Corpus()), 'subjects' => count($subjects)]);
    ProbeReport::observe('PRB-12', $engine, 'subjects_not_read_back_verbatim', $unreadable);
    foreach ($runs as $name => $run) {
        ProbeReport::observe('PRB-12', $engine, "{$name}_mismatches", $run['mismatches']);
        ProbeReport::observe('PRB-12', $engine, "{$name}_errors", $run['errors']);
    }

    expect($unreadable)->toBe([]);
    foreach ($asserted as $name) {
        expect($runs[$name]['errors'])->toBe([], "{$name}: errors")
            ->and($runs[$name]['mismatches'])->toBe([], "{$name}: mismatches");
    }
})->with(ProbeTargets::ALL)->group('PRB-12');

/*
 * Matching is by code point (D3). MariaDB gets that from PCRE2_UTF, which it sets for a
 * multi-byte character set; MySQL from ICU, which always works on UTF-16 code points. A
 * byte-mode engine would see `é` as two characters and an emoji as four.
 */
it('PRB-12 the MySQL family matches by code point (MariaDB PCRE2_UTF, MySQL ICU)', function (string $engine): void {
    $db = ProbeTargets::connect($engine);

    $cases = [
        // [subject, pattern (DB-5 rendering), expected]
        'one_char_e_acute' => ['é', '(?-imsx)^(?s:.)\z', true],
        'two_chars_e_acute' => ['é', '(?-imsx)^(?s:.)(?s:.)\z', false],
        'one_char_cjk' => ['日', '(?-imsx)^(?s:.)\z', true],
        'one_char_emoji' => ['😀', '(?-imsx)^(?s:.)\z', true],
        'emoji_in_bracket' => ['😀', '(?-imsx)^[😀]\z', true],
        'e_acute_in_bracket_not_e' => ['e', '(?-imsx)^[é]\z', false],
        'three_chars' => ['x😀y', '(?-imsx)^(?s:.){3}\z', true],
        'dot_matches_newline' => ["a\nb", '(?-imsx)^a(?s:.)b\z', true],
        'end_not_before_final_newline' => ["abc\n", '(?-imsx)abc\z', false],
        'case_sensitive' => ['ABC', '(?-imsx)abc', false],
    ];

    $observed = [];
    foreach ($cases as $label => [$subject, $pattern, $expected]) {
        $result = ProbeReport::attempt(fn () => (int) $db->scalar('SELECT ? REGEXP ?', [$subject, $pattern]));
        $observed[$label] = ['expected' => $expected, 'matched' => isset($result['ok']) ? $result['ok'] === 1 : $result];
    }

    $flags = ProbeTargets::isMariaDb($engine)
        ? ProbeReport::attempt(fn () => $db->scalar('SELECT @@SESSION.default_regex_flags'))
        : ProbeReport::attempt(fn () => $db->scalar('SELECT @@GLOBAL.regexp_time_limit'));

    ProbeReport::observe('PRB-12', $engine, 'code_point_cases', $observed);
    ProbeReport::observe('PRB-12', $engine, ProbeTargets::isMariaDb($engine) ? 'default_regex_flags' : 'regexp_time_limit', $flags);

    expect(array_filter($observed, fn ($row) => $row['matched'] !== $row['expected']))->toBe([]);
})->with(ProbeTargets::MYSQL_FAMILY)->group('PRB-12');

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
