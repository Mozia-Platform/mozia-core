<?php

use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\MySql\MySqlFamilyDialect;
use App\Support\Database\Dialect\MySql\MySqlFamilyRequirements;
use App\Support\Database\Dialect\Postgres\PostgresRequirements;
use App\Support\Database\Dialect\RequirementCheck;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Grammars\Grammar;

/*
 * Stage 2 DB-3, PGC-7 / QA2-DB3-1: the PostgreSQL Unicode line judges what search uses today,
 * plain lower() under the database's default collation. ICU collations merely present on the
 * server do not make it OK.
 */

test('the Unicode line follows the database default collation, not the server ICU collations', function (string $provider, string $ctype, string $encoding, bool $icuAvailable, string $state, string $detail): void {
    $check = PostgresRequirements::unicodeFolding($provider, $ctype, $encoding, $icuAvailable);

    expect($check->capability)->toBe('database_unicode')
        ->and($check->state)->toBe($state)
        ->and($check->detail)->toContain($detail);
})->with([
    'libc C, ICU on the server (the QA case)' => ['c', 'C', 'UTF8', true, RequirementCheck::WARN, 'does not use them'],
    'libc POSIX, no ICU' => ['c', 'POSIX', 'UTF8', false, RequirementCheck::WARN, 'LC_CTYPE is POSIX'],
    'libc en_US.UTF-8' => ['c', 'en_US.UTF-8', 'UTF8', false, RequirementCheck::OK, 'folds Unicode letters'],
    'libc C.UTF-8' => ['c', 'C.UTF-8', 'UTF8', true, RequirementCheck::OK, 'folds Unicode letters'],
    'libc locale, LATIN1 encoding' => ['c', 'de_DE', 'LATIN1', false, RequirementCheck::WARN, 'encoding is LATIN1'],
    'ICU default collation, C ctype' => ['i', 'C', 'UTF8', false, RequirementCheck::OK, 'uses ICU'],
    'builtin provider (PostgreSQL 17)' => ['b', 'C.UTF-8', 'UTF8', true, RequirementCheck::WARN, 'builtin locale provider'],
]);

/*
 * QA2-DB3-2: a setting that cannot be read is not assumed to be right. Every guarded
 * MySQL-family line FAILs, the `database` line too outside production, and no detail carries
 * the driver message, which can name hosts and users.
 */
test('every MySQL-family line FAILs when nothing can be read, without printing the driver message', function (): void {
    $secret = 'SQLSTATE[HY000] [2002] Connection refused (host db.internal.example, user mozia_admin)';
    $grammar = Mockery::mock(Grammar::class);
    $grammar->shouldReceive('wrap')->andReturn('`records`.`data`');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('mariadb');
    $connection->shouldReceive('getQueryGrammar')->andReturn($grammar);
    $connection->shouldReceive('selectOne', 'select', 'scalar', 'table')->andThrow(new RuntimeException($secret));

    $checks = (new MySqlFamilyRequirements($connection, new MySqlFamilyDialect($connection, Engine::MariaDb)))->checks();
    $states = array_column(array_map(static fn (RequirementCheck $c): array => [$c->capability, $c->state], $checks), 1, 0);

    foreach (['database', 'database_isolation', 'database_time_zone', 'database_collation', 'database_strict_mode', 'database_sort_length',
        'database_storage_engine', 'database_binlog', 'database_temporal_columns', 'database_composite_key'] as $guarded) {
        expect($states[$guarded] ?? null)->toBe(RequirementCheck::FAIL, $guarded);
    }

    expect($states['database_field_indexes'])->toBe(RequirementCheck::INFO)
        ->and($states['record_shapes'])->toBe(RequirementCheck::INFO);

    foreach ($checks as $check) {
        expect($check->detail)->not->toContain('db.internal.example')
            ->and($check->detail)->not->toContain('mozia_admin')
            ->and($check->detail)->not->toContain('SQLSTATE');
    }
});
