<?php

use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\HiddenFieldSubject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\TestCase;

/**
 * PRB-00 -- the probes run the SQL the code builds (QA2-CI-1..3; ruling R-C1-ci-1).
 *
 * The probes take their MySQL-family SQL from Tests\Compatibility\ProbeSql, a verbatim copy
 * of the dialect methods at integration/stage2-01 a08f9dd. The drift guard is output
 * equivalence: where the dialect classes are in the tree, every case below is built with the
 * real class and with the copy, and the SQL text and bindings must be identical. There are
 * no pinned hashes (producing them needed a local run).
 *
 * Completeness: ProbeSql::COVERAGE maps every mirrored method to the cases that reach it
 * (private helpers through a public entry point), and ProbeSql::NOT_MIRRORED lists the
 * methods that build no SQL. A method of a mirrored class in neither list fails PRB-00, so a
 * method added to the code later is caught here until it is copied.
 *
 * None of this needs a database: lockForUpdateCount() runs under Connection::pretend(), which
 * records the statements without opening a connection.
 */
uses(TestCase::class)->group('probes', 'PRB-00');

afterAll(fn () => ProbeReport::write());

function prb00SkipUnlessPresent(): void
{
    $missing = array_values(array_filter(ProbeSql::MIRRORED_CLASSES, fn (string $class) => ! class_exists($class)));

    if ($missing !== []) {
        Assert::markTestSkipped('Dialect classes not in this tree ('.implode(', ', $missing).'); the probes run ProbeSql (copied at '.ProbeSql::SOURCE.').');
    }
}

/**
 * Every case: [real output, copy output]. Output is SQL text, or [SQL, bindings] for a
 * fragment, or the statements a callback issued under pretend().
 *
 * @return array<string, array{0: mixed, 1: mixed}>
 */
function prb00Cases(): array
{
    $json = new (ProbeSql::MIRRORED_CLASSES[0]);
    $acl = new (ProbeSql::MIRRORED_CLASSES[1]);
    $shape = new (ProbeSql::MIRRORED_CLASSES[2]);
    $regex = new (ProbeSql::MIRRORED_CLASSES[3]);
    $searchClass = ProbeSql::MIRRORED_CLASSES[4];
    $refs = new (ProbeSql::MIRRORED_CLASSES[5]);
    $locks = new (ProbeSql::MIRRORED_CLASSES[6]);

    $mysqlSearch = new $searchClass(fn () => Engine::MySql);
    $mariadbSearch = new $searchClass(fn () => Engine::MariaDb);

    $pair = fn ($fragment) => [$fragment->sql, $fragment->bindings];

    $cases = [
        'json.jsonPath' => [$json->jsonPath('a.b'), ProbeSql::jsonPath('a.b')],
        'json.stringValue' => [$json->stringValue('s'), ProbeSql::stringValue('s')],
        'json.booleanValue' => [$json->booleanValue('flag'), ProbeSql::booleanValue('flag')],
        'json.numericValue' => [$json->numericValue('n'), ProbeSql::numericValue('n')],
        'json.isJsonNull' => [$json->isJsonNull('n'), ProbeSql::isJsonNull('n')],
        'json.keyMissing' => [$json->keyMissing('a.b'), ProbeSql::keyMissing('a.b')],
        'json.textIsNull' => [$json->textIsNull('a'), ProbeSql::textIsNull('a')],
        'json.textAsNumeric' => [$json->textAsNumeric('a'), ProbeSql::textAsNumeric('a')],
        'json.stringEquals' => [$pair($json->stringEquals($json->stringValue('s'), 'a ')), $pair(ProbeSql::stringEquals(ProbeSql::stringValue('s'), 'a '))],
        'json.stringComparisonValue' => [$json->stringComparisonValue('s'), ProbeSql::stringComparisonValue('s')],
        'json.textSortKey.dotted' => [$json->textSortKey('a.b_1.10'), ProbeSql::textSortKey('a.b_1.10')],
        'json.numericOperand' => [$json->numericOperand(), ProbeSql::numericOperand()],
        'json.textSortOperand' => [$json->textSortOperand(), ProbeSql::textSortOperand()],
        'json.calendarDate' => [$json->calendarDate('created_at'), ProbeSql::calendarDate('created_at')],
        'acl.unrestrictedRead' => [$pair($acl->unrestrictedRead('t.acl')), $pair(ProbeSql::unrestrictedRead('t.acl'))],
        'acl.publicRead' => [$pair($acl->publicRead('t.acl')), $pair(ProbeSql::publicRead('t.acl'))],
        'acl.principalIdGrant.app_users' => [$pair($acl->principalIdGrant('t.acl', 'app_users', 5)), $pair(ProbeSql::principalIdGrant('t.acl', 'app_users', 5))],
        'acl.principalIdGrant.users' => [$pair($acl->principalIdGrant('t.acl', 'users', 12)), $pair(ProbeSql::principalIdGrant('t.acl', 'users', 12))],
        'acl.roleGrant' => [$pair($acl->roleGrant('t.acl', 'editor')), $pair(ProbeSql::roleGrant('t.acl', 'editor'))],
        'acl.aclColumn' => [$acl->aclColumn('files.acl'), ProbeSql::aclColumn('files.acl')],
        'acl.aclColumn.pg' => [(new App\Support\Database\Dialect\Postgres\PostgresRecordAclSql)->aclColumn('files.acl'), ProbeSql::pgAclColumn('files.acl')],
        'shape.topLevelIsList' => [$shape->topLevelIsList('t.data'), ProbeSql::topLevelIsList('t.data')],
        'regex.matches' => [$regex->matches('(subject)'), ProbeSql::regexMatches('(subject)')],
        'search.carriesHiddenFields' => [$pair($mysqlSearch->carriesHiddenFields('t.acl')), $pair(ProbeSql::carriesHiddenFields('t.acl'))],
        'search.open.mysql' => [$pair($mysqlSearch->visibleTermMatch('t.data', 't.acl', 'a_b%!', null)), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'a_b%!', null, 'mysql'))],
        'search.open.mariadb' => [$pair($mariadbSearch->visibleTermMatch('t.data', 't.acl', 'é', null)), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'é', null, 'mariadb'))],
        'search.appUser' => [$pair($mysqlSearch->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::appUser(5))), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::appUser(5), 'mysql'))],
        'search.dashboardRole' => [$pair($mariadbSearch->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, 'é-role'))), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, 'é-role'), 'mariadb'))],
        'search.dashboardNumericRole' => [$pair($mysqlSearch->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, '12'))), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, '12'), 'mysql'))],
        'search.publicKey' => [$pair($mariadbSearch->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::publicKey())), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::publicKey(), 'mariadb'))],
        'refs.referencesId' => [$pair($refs->referencesId('t.data', 'f', 5)), $pair(ProbeSql::referencesId('t.data', 'f', 5))],
        'refs.referencesLiveRecordIn' => [$pair($refs->referencesLiveRecordIn('t.data', 'f.x "y"', 1, 2)), $pair(ProbeSql::referencesLiveRecordIn('t.data', 'f.x "y"', 1, 2))],
        'refs.numericStringPattern' => [$refs::numericStringPattern(), ProbeSql::numericStringPattern()],
        'refs.numericStringTrimPattern' => [$refs::numericStringTrimPattern(), ProbeSql::numericStringTrimPattern()],
    ];

    // lockForUpdateCount() issues its statements instead of returning SQL: compare what each
    // issues under pretend(), on a MySQL connection that is never opened.
    config(['database.connections.prb00_mysql' => [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'prb00', 'username' => 'prb00',
        'password' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_bin', 'prefix' => '',
    ]]);
    DB::purge('prb00_mysql');
    $connection = DB::connection('prb00_mysql');
    $statements = fn (callable $run) => array_map(
        fn (array $entry) => [$entry['query'], $entry['bindings']],
        $connection->pretend($run),
    );
    $model = new class extends Model
    {
        protected $table = 'probe_lock';
    };

    $cases['locks.lockForUpdateCount'] = [
        $statements(fn () => $locks->lockForUpdateCount($model->setConnection('prb00_mysql')->newQuery()->where('grp', 1))),
        $statements(fn () => ProbeSql::lockForUpdateCount($connection->table('probe_lock')->where('grp', 1))),
    ];

    DB::purge('prb00_mysql');

    return $cases;
}

it('PRB-00 every method of the mirrored classes is covered or listed as building no SQL', function (): void {
    prb00SkipUnlessPresent();

    $known = array_merge(array_keys(ProbeSql::COVERAGE), array_keys(ProbeSql::NOT_MIRRORED));
    $unaccounted = [];
    $stale = [];

    foreach (ProbeSql::MIRRORED_CLASSES as $class) {
        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === $class && ! in_array("{$class}::{$method->getName()}", $known, true)) {
                $unaccounted[] = "{$class}::{$method->getName()}";
            }
        }
    }

    foreach ($known as $entry) {
        [$class, $method] = explode('::', $entry);
        if (! method_exists($class, $method)) {
            $stale[] = $entry;
        }
    }

    ProbeReport::observe('PRB-00', 'php', 'unaccounted_methods', $unaccounted);
    ProbeReport::observe('PRB-00', 'php', 'stale_entries', $stale);

    expect($unaccounted)->toBe([], 'copy these into ProbeSql (and COVERAGE), or list them in NOT_MIRRORED with the reason')
        ->and($stale)->toBe([], 'these listed methods no longer exist in the code');
});

it('PRB-00 the shared constants match the copy', function (): void {
    prb00SkipUnlessPresent();

    $checks = [
        'App\Support\Schema\LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN' => ProbeSql::NUMERIC_STRING_PATTERN,
        'App\Support\Schema\LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN' => ProbeSql::NUMERIC_STRING_TRIM_PATTERN,
        'App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql::SORT_KEY_BYTES' => ProbeSql::SORT_KEY_BYTES,
        'App\Support\Database\Dialect\MySql\MySqlFamilySearchSql::COLLATIONS' => ProbeSql::COLLATIONS,
        'App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql::LOCK_CHUNK' => ProbeSql::LOCK_CHUNK,
    ];

    $differ = array_keys(array_filter($checks, fn ($value, $name) => ! defined($name) || constant($name) !== $value, ARRAY_FILTER_USE_BOTH));

    // MySqlFamilySearchSql::MAP is protected: read through reflection.
    $map = new ReflectionClassConstant('App\Support\Database\Dialect\MySql\MySqlFamilySearchSql', 'MAP');
    if ($map->getValue() !== ProbeSql::SEARCH_MAP) {
        $differ[] = 'MySqlFamilySearchSql::MAP';
    }

    ProbeReport::observe('PRB-00', 'php', 'constant_drift', $differ);

    expect($differ)->toBe([]);
});

it('PRB-00 the real dialect classes build the same SQL and bindings as the copy, for every covered case', function (): void {
    prb00SkipUnlessPresent();

    $cases = prb00Cases();
    $differ = array_keys(array_filter($cases, fn (array $case) => $case[0] !== $case[1]));

    $named = array_unique(array_merge(...array_values(ProbeSql::COVERAGE)));
    $missingCases = array_values(array_diff($named, array_keys($cases)));
    $uncited = array_values(array_diff(array_keys($cases), $named));

    ProbeReport::observe('PRB-00', 'php', 'sql_drift', $differ);
    ProbeReport::observe('PRB-00', 'php', 'coverage_cases_missing', $missingCases);
    ProbeReport::observe('PRB-00', 'php', 'cases_not_cited_by_coverage', $uncited);

    expect($differ)->toBe([], 'the code changed since '.ProbeSql::SOURCE.'; re-copy these into ProbeSql')
        ->and($missingCases)->toBe([], 'COVERAGE names cases PRB-00 does not build')
        ->and($uncited)->toBe([], 'every PRB-00 case must be cited by COVERAGE');
});
