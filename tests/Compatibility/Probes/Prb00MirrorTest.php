<?php

use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\HiddenFieldSubject;
use Tests\Compatibility\ProbeReport;
use Tests\Compatibility\ProbeSql;
use Tests\TestCase;

/**
 * PRB-00 -- the probes run the SQL the code builds (QA2-CI-1..3).
 *
 * The probes take their MySQL-family SQL from Tests\Compatibility\ProbeSql, a verbatim copy
 * of the dialect methods at integration/stage2-01 341cf52. Where the dialect classes are in
 * the tree (the integration branch), this probe proves the copy is still current:
 *  - every copied source method has the token hash recorded at 341cf52;
 *  - the shared constants have the copied values;
 *  - the real classes build the same SQL text and bindings as the copy for sample calls.
 * On the probe branch, which predates those classes, it skips and the copy stands alone.
 */
uses(TestCase::class)->group('probes', 'PRB-00');

afterAll(fn () => ProbeReport::write());

it('PRB-00 every mirrored dialect method is unchanged since the copy', function (): void {
    $present = array_filter(array_keys(ProbeSql::MIRRORED), 'class_exists');

    if ($present === []) {
        $this->markTestSkipped('The dialect classes are not in this tree; the probes run ProbeSql (copied at '.ProbeSql::SOURCE.').');
    }

    $drift = [];

    foreach ($present as $class) {
        $source = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

        foreach (ProbeSql::MIRRORED[$class] as $method => $hash) {
            $actual = ProbeSql::methodHash($source, $method);

            if ($actual !== $hash) {
                $drift[] = "{$class}::{$method}";
            }
        }
    }

    ProbeReport::observe('PRB-00', 'php', 'mirror_drift', $drift);

    expect($drift)->toBe([], 'the code changed since '.ProbeSql::SOURCE.'; re-copy these methods into ProbeSql');
});

it('PRB-00 the shared constants match the copy', function (): void {
    $checks = [
        'App\Support\Schema\LegacyRelationDeleteRules::NUMERIC_STRING_PATTERN' => ProbeSql::NUMERIC_STRING_PATTERN,
        'App\Support\Schema\LegacyRelationDeleteRules::NUMERIC_STRING_TRIM_PATTERN' => ProbeSql::NUMERIC_STRING_TRIM_PATTERN,
        'App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql::SORT_KEY_BYTES' => ProbeSql::SORT_KEY_BYTES,
        'App\Support\Database\Dialect\MySql\MySqlFamilySearchSql::COLLATIONS' => ProbeSql::COLLATIONS,
        'App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql::LOCK_CHUNK' => ProbeSql::LOCK_CHUNK,
    ];

    if (! class_exists('App\Support\Database\Dialect\MySql\MySqlFamilyRelationReferenceSql')) {
        $this->markTestSkipped('The dialect classes are not in this tree.');
    }

    $differ = array_keys(array_filter($checks, fn ($value, $name) => ! defined($name) || constant($name) !== $value, ARRAY_FILTER_USE_BOTH));

    // MySqlFamilySearchSql::MAP is protected: read through reflection.
    $map = new ReflectionClassConstant('App\Support\Database\Dialect\MySql\MySqlFamilySearchSql', 'MAP');
    if ($map->getValue() !== ProbeSql::SEARCH_MAP) {
        $differ[] = 'MySqlFamilySearchSql::MAP';
    }

    ProbeReport::observe('PRB-00', 'php', 'constant_drift', $differ);

    expect($differ)->toBe([]);
});

it('PRB-00 the real dialect classes build the same SQL as the copy', function (): void {
    $json = 'App\Support\Database\Dialect\MySql\MySqlFamilyJsonSql';
    $acl = 'App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql';
    $search = 'App\Support\Database\Dialect\MySql\MySqlFamilySearchSql';
    $refs = 'App\Support\Database\Dialect\MySql\MySqlFamilyRelationReferenceSql';

    if (! class_exists($json) || ! class_exists($acl) || ! class_exists($search) || ! class_exists($refs)) {
        $this->markTestSkipped('The dialect classes are not in this tree.');
    }

    $pair = fn ($fragment) => [$fragment->sql, $fragment->bindings];

    $cases = [
        'stringEquals' => [$pair((new $json)->stringEquals((new $json)->stringValue('s'), 'a ')), $pair(ProbeSql::stringEquals(ProbeSql::stringValue('s'), 'a '))],
        'stringComparisonValue' => [(new $json)->stringComparisonValue('s'), ProbeSql::stringComparisonValue('s')],
        'textSortKey' => [(new $json)->textSortKey('a.b'), ProbeSql::textSortKey('a.b')],
        'numericValue' => [(new $json)->numericValue('n'), ProbeSql::numericValue('n')],
        'textSortOperand' => [(new $json)->textSortOperand(), ProbeSql::textSortOperand()],
        'numericOperand' => [(new $json)->numericOperand(), ProbeSql::numericOperand()],
        'principalIdGrant' => [$pair((new $acl)->principalIdGrant('t.acl', 'app_users', 5)), $pair(ProbeSql::principalIdGrant('t.acl', 'app_users', 5))],
        'roleGrant' => [$pair((new $acl)->roleGrant('t.acl', 'editor')), $pair(ProbeSql::roleGrant('t.acl', 'editor'))],
        'visibleTermMatch_mysql' => [$pair((new $search(fn () => Engine::MySql))->visibleTermMatch('t.data', 't.acl', 'a_b%!', null)), $pair(ProbeSql::visibleTermMatchOpen('t.data', 'a_b%!', 'mysql'))],
        'visibleTermMatch_mariadb' => [$pair((new $search(fn () => Engine::MariaDb))->visibleTermMatch('t.data', 't.acl', 'é', null)), $pair(ProbeSql::visibleTermMatchOpen('t.data', 'é', 'mariadb'))],
        'visibleTermMatch_app_user' => [$pair((new $search(fn () => Engine::MySql))->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::appUser(5))), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::appUser(5), 'mysql'))],
        'visibleTermMatch_dashboard_role' => [$pair((new $search(fn () => Engine::MariaDb))->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, 'editor'))), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, 'editor'), 'mariadb'))],
        'visibleTermMatch_dashboard_numeric_role' => [$pair((new $search(fn () => Engine::MySql))->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, '12'))), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::dashboardUser(7, '12'), 'mysql'))],
        'visibleTermMatch_public_key' => [$pair((new $search(fn () => Engine::MariaDb))->visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::publicKey())), $pair(ProbeSql::visibleTermMatch('t.data', 't.acl', 'x', HiddenFieldSubject::publicKey(), 'mariadb'))],
        'carriesHiddenFields' => [$pair((new $search)->carriesHiddenFields('t.acl')), $pair(ProbeSql::carriesHiddenFields('t.acl'))],
        'referencesId' => [$pair((new $refs)->referencesId('t.data', 'f', 5)), $pair(ProbeSql::referencesId('t.data', 'f', 5))],
        'referencesLiveRecordIn' => [$pair((new $refs)->referencesLiveRecordIn('t.data', 'f.x "y"', 1, 2)), $pair(ProbeSql::referencesLiveRecordIn('t.data', 'f.x "y"', 1, 2))],
    ];

    $differ = array_keys(array_filter($cases, fn ($case) => $case[0] !== $case[1]));

    ProbeReport::observe('PRB-00', 'php', 'sql_drift', $differ);

    expect($differ)->toBe([]);
});
