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

/** D9's composite collection keys: the migration's own work is MySQL-family only, its no-op is pg only. */
const COMPOSITE_FK = 'tests/Feature/Database/CompositeForeignKeyMigrationTest.php';

const COMPOSITE_FK_MYSQL_FAMILY = [
    [COMPOSITE_FK, 'a re-run on the MySQL family finds the keys in place and changes nothing', 'PostgreSQL already had the composite key; the migration is a no-op there, asserted by "the migration does nothing on PostgreSQL".'],
    [COMPOSITE_FK, 'over a violating row the MySQL-family migration refuses before any DDL, and orphans names the row', 'PostgreSQL runs no DDL in this migration, so there is no refusal to test; the orphans report itself runs on every engine.'],
];

const COMPOSITE_FK_PG = [
    COMPOSITE_FK,
    'the migration does nothing on PostgreSQL',
    'The pg no-op; on the MySQL family the migration\'s work is asserted by the re-run and violating-row tests.',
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
        [
            'tests/Feature/Webhooks/EndToEndReceiverTest.php',
            null,
            'Opt-in (MOZIA_E2E=true) real-HTTP acceptance against a controlled loopback receiver not run in the standard backend job; engine-agnostic delivery behaviour, exercised in the webhooks acceptance phase.',
        ],
        [
            'tests/Feature/Webhooks/TlsTransportTest.php',
            null,
            'Opt-in (MOZIA_TLS_E2E=true) live TLS certificate-validation acceptance needing a controlled HTTPS receiver + test CA not run in the standard backend job; engine-agnostic transport behaviour, exercised in the acceptance phase.',
        ],
        [
            'tests/Feature/Webhooks/TlsTimeoutTest.php',
            null,
            'Opt-in (MOZIA_TLS_E2E=true) live timeout/response-limit acceptance needing a controlled delaying/oversizing receiver not run in the standard backend job; engine-agnostic transport behaviour, exercised in the acceptance phase.',
        ],
        [
            'tests/Feature/LifecycleHooks/LifecycleHookE2ETest.php',
            null,
            'Opt-in (MOZIA_E2E=true) real-HTTP acceptance against a controlled loopback receiver not run in the standard backend job; engine-agnostic before/after hook delivery behaviour, exercised in the lifecycle-hooks acceptance phase.',
        ],
        [
            'tests/Feature/LifecycleHooks/LifecycleHookTlsTest.php',
            null,
            'Opt-in (MOZIA_TLS_E2E=true) live TLS certificate-validation acceptance needing a controlled HTTPS receiver + test CA not run in the standard backend job; engine-agnostic transport behaviour (shared with webhooks), exercised in the acceptance phase.',
        ],
        [
            'tests/Feature/Functions/FunctionsExecutionTest.php',
            null,
            'Opt-in (MOZIA_FUNCTIONS_E2E=true) full-path Functions Runtime execution against the Deno sandbox; needs the deno binary which the standard backend job does not provide, and running tenant code is an acceptance concern. Engine-agnostic (the control plane is covered by FunctionsControlPlaneTest on every engine).',
        ],
        [
            'tests/Feature/Functions/FunctionsExecutionIdentityTest.php',
            null,
            'Opt-in (MOZIA_FUNCTIONS_E2E=true) full-path Functions Runtime execution identity (caller- vs service-scoped) against the Deno sandbox; needs the deno binary which the standard backend job does not provide, and running tenant code is an acceptance concern. Engine-agnostic (the authorization clamp itself is covered by Phase0AuthorizationContainmentTest on every engine).',
        ],
        [
            'tests/Feature/Functions/FunctionsOrphanSweepTest.php',
            null,
            'Opt-in (MOZIA_FUNCTIONS_E2E=true) gVisor/Docker sandbox orphan reclamation; needs a container runtime (runsc/docker) which the standard backend job does not provide, and is a production-isolation acceptance concern qualified in the runtime acceptance phase. Engine-agnostic.',
        ],
    ],
    'pgsql' => COMPOSITE_FK_MYSQL_FAMILY,
    'mysql' => [FIELD_INDEX_SYNC, COMPOSITE_FK_PG],
    'mariadb1011' => [FIELD_INDEX_SYNC, COMPOSITE_FK_PG],
    'mariadb114' => [FIELD_INDEX_SYNC, COMPOSITE_FK_PG],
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
        // Pest writes `<file>::<test name>` here: keep the file only, or no file rule matches.
        return explode('::', substr($file, $at), 2)[0];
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
