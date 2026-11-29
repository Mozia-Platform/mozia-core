<?php

/**
 * Skip-policy guard for the backend and focused suites (Stage 2, strategy 3.3; DB-17).
 *
 *   php scripts/ci/assert-skips.php <junit.xml> <engine>
 *
 * <engine> is the CI engine key: pgsql, mysql, mariadb1011 or mariadb114.
 *
 * Fails (exit 1) when the junit report holds a skipped test that is not on the allowed
 * list for that engine. Core 1.2.0 supports four engines; behaviour that differs between
 * them is asserted (a capability, an "unsupported" answer), never skipped, so a skip on a
 * supported engine is a test that did not run there. Exit 2 means the report could not be
 * read or holds no tests, which is never a pass.
 *
 * The list is deliberately short. An entry names the test file, optionally one test by
 * name, and why skipping it is correct on that engine. Adding an entry needs the same
 * review as removing a test.
 */
const ENGINES = ['pgsql', 'mysql', 'mariadb1011', 'mariadb114'];

/** DB-4's sync test: pg only, because D5 makes field indexes a no-op on the MySQL family (coordinator ruling). */
const FIELD_INDEX_SYNC = [
    'tests/Feature/Database/FieldIndexSyncTest.php',
    null,
    'D5: `indexed: true` creates no index on the MySQL family; the no-op is asserted in AdvancedArchitectureTest.',
];

/**
 * engine => list of [file, test name or null for every test in the file, reason]; '*' applies to every engine.
 *
 * @var array<string, list<array{0: string, 1: ?string, 2: string}>>
 */
const ALLOWED = [
    '*' => [
        [
            'tests/Unit/StripeRehearsalScriptTest.php',
            null,
            'scripts/stripe-rehearsal.sh ships with the private operations repository, not public core.',
        ],
    ],
    'pgsql' => [],
    'mysql' => [FIELD_INDEX_SYNC],
    'mariadb1011' => [FIELD_INDEX_SYNC],
    'mariadb114' => [FIELD_INDEX_SYNC],
];

[$junit, $engine] = [$argv[1] ?? '', $argv[2] ?? ''];

if ($junit === '' || ! in_array($engine, ENGINES, true)) {
    fwrite(STDERR, 'usage: php scripts/ci/assert-skips.php <junit.xml> <'.implode('|', ENGINES).">\n");
    exit(2);
}

$xml = is_file($junit) ? @simplexml_load_file($junit) : false;

if ($xml === false) {
    fwrite(STDERR, "assert-skips: cannot read {$junit}\n");
    exit(2);
}

$cases = $xml->xpath('//testcase') ?: [];

if ($cases === []) {
    fwrite(STDERR, "assert-skips: {$junit} holds no test cases\n");
    exit(2);
}

/** The test file relative to the project root, from the `file` attribute or Pest's class name. */
function testFile(SimpleXMLElement $case): string
{
    $file = str_replace('\\', '/', (string) ($case['file'] ?? ''));

    if ($file !== '' && ($at = strpos($file, 'tests/')) !== false) {
        return substr($file, $at);
    }

    // Pest names its generated class P\Tests\<Dir>\<File>.
    $class = preg_replace('/^P\\\\/', '', (string) ($case['class'] ?? $case['classname'] ?? ''));

    return lcfirst(str_replace('\\', '/', (string) $class)).'.php';
}

$rules = array_merge(ALLOWED['*'], ALLOWED[$engine]);
$allowed = [];
$violations = [];

foreach ($cases as $case) {
    if (! isset($case->skipped)) {
        continue;
    }

    $file = testFile($case);
    $name = (string) ($case['name'] ?? '');
    $rule = null;

    foreach ($rules as [$ruleFile, $ruleName, $reason]) {
        if ($ruleFile === $file && ($ruleName === null || $ruleName === $name)) {
            $rule = $reason;
            break;
        }
    }

    if ($rule === null) {
        $violations[] = "{$file} :: {$name}";
    } else {
        $allowed[] = "{$file} :: {$name} ({$rule})";
    }
}

printf("assert-skips (%s): %d test(s), %d allowed skip(s), %d disallowed skip(s)\n", $engine, count($cases), count($allowed), count($violations));

foreach ($allowed as $line) {
    echo "  allowed:    {$line}\n";
}

foreach ($violations as $line) {
    echo "  DISALLOWED: {$line}\n";
}

if ($violations !== []) {
    echo "Engine-specific behaviour must be asserted, not skipped (strategy 3.3). Port the test, or add a reviewed entry to ALLOWED.\n";
    exit(1);
}

exit(0);
