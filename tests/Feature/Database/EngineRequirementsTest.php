<?php

use App\Console\Commands\DeploymentCheckCommand;
use App\Support\Database\Dialect\Capabilities;
use App\Support\Database\Dialect\Contracts\EngineRequirements;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\MySql\MySqlFamilyDialect;
use App\Support\Database\Dialect\MySql\UnsupportedDialect;
use App\Support\Database\Dialect\RequirementCheck;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
 * Stage 2 DB-3: the engine lines of `mozia:deployment-check` (SQL_DIALECT_CONTRACT.md 4.6)
 * and the MySQL-family connection contract (4.7).
 *
 * These run on every engine and assert what that engine must report; nothing is skipped.
 * The MySQL-family servers in CI run at vendor defaults, so a passing run proves that
 * Core's connection options alone satisfy the checks (P5 isolation, P6 collation, D6 time
 * zone, strict mode).
 */

/**
 * @return array<string, RequirementCheck>
 */
function erChecks(?string $connection = null): array
{
    $checks = app(DialectResolver::class)->for(DB::connection($connection))->requirements()->checks();

    return array_column(array_map(static fn (RequirementCheck $c): array => ['key' => $c->capability, 'check' => $c], $checks), 'check', 'key');
}

/**
 * The default connection's configuration with $overrides, as a second connection to the
 * same database. Only connection options change: no server setting is touched.
 *
 * @param  array<string, mixed>  $overrides
 */
function erMisconfigured(array $overrides): string
{
    $name = 'er_misconfigured';
    DB::purge($name);
    config(["database.connections.{$name}" => array_merge(config('database.connections.'.config('database.default')), $overrides)]);

    return $name;
}

function erEngine(): Engine
{
    return app(DialectResolver::class)->for()->engine();
}

test('each engine reports exactly its own lines', function (): void {
    $keys = array_keys(erChecks());
    sort($keys);

    $expected = match (erEngine()) {
        // PGC-7, DB-21b and DB-12 are the only lines PostgreSQL gains; its `database` row
        // stays in the command, unchanged.
        Engine::Postgres => ['backup_tool', 'database_unicode', 'record_shapes'],
        Engine::MySql, Engine::MariaDb => [
            'backup_tool', 'database', 'database_binlog', 'database_collation', 'database_composite_key',
            'database_field_indexes', 'database_isolation', 'database_sort_length', 'database_storage_engine',
            'database_strict_mode', 'database_temporal_columns', 'database_time_zone', 'record_shapes',
        ],
        Engine::Unsupported => [],
    };

    expect($keys)->toBe($expected);
});

test("Core's connection options alone satisfy every engine check", function (): void {
    $checks = erChecks();

    foreach ($checks as $key => $check) {
        // PGC-7: a C/POSIX ctype without ICU is a warning about search, never a failure.
        // DB-12: a test machine need not have the dump client; that is a warning too.
        $allowed = (erEngine() === Engine::Postgres && $key === 'database_unicode') || $key === 'backup_tool'
            ? [RequirementCheck::OK, RequirementCheck::WARN]
            : [RequirementCheck::OK, RequirementCheck::INFO];

        expect($check->state)->toBeIn($allowed, "{$key}: {$check->detail}");
    }

    if (erEngine()->isMySqlFamily()) {
        expect($checks['database_field_indexes']->state)->toBe(RequirementCheck::INFO)
            ->and($checks['database_field_indexes']->detail)->toContain('D5');
    }
});

test('a misconfigured MySQL-family session fails the matching check', function (array $overrides, string $capability): void {
    $checks = erChecks(erMisconfigured($overrides));

    if (erEngine()->isMySqlFamily()) {
        expect($checks[$capability]->state)->toBe(RequirementCheck::FAIL, $checks[$capability]->detail);
    } else {
        // The MySQL-family session contract has no PostgreSQL counterpart.
        expect($checks)->not->toHaveKey($capability);
    }
})->with([
    'REPEATABLE READ (P5)' => [['isolation_level' => 'REPEATABLE READ'], 'database_isolation'],
    'a non-UTC time zone (D6)' => [['timezone' => '+02:00'], 'database_time_zone'],
    'a _ci collation (P6)' => [['collation' => 'utf8mb4_general_ci'], 'database_collation'],
    'non-strict mode' => [['strict' => false], 'database_strict_mode'],
]);

test('a session that sorts on fewer bytes than the sort keys fails on the MySQL family', function (): void {
    if (! erEngine()->isMySqlFamily()) {
        // PostgreSQL has no such variable, and no such line.
        expect(erChecks())->not->toHaveKey('database_sort_length');

        return;
    }

    // A session variable, set on a second connection only: no server setting is touched.
    $connection = erMisconfigured([]);
    DB::connection($connection)->statement('SET SESSION max_sort_length = 512');

    try {
        $checks = erChecks($connection);
    } finally {
        DB::purge($connection);
    }

    expect($checks['database_sort_length']->state)->toBe(RequirementCheck::FAIL)
        ->and($checks['database_sort_length']->detail)->toContain('512');
});

test('the MySQL-family connections carry the contract defaults', function (): void {
    foreach (['mysql' => 'utf8mb4_0900_bin', 'mariadb' => 'utf8mb4_nopad_bin'] as $connection => $collation) {
        expect(config("database.connections.{$connection}"))
            ->toMatchArray([
                'charset' => 'utf8mb4',
                'collation' => $collation,
                'isolation_level' => 'READ COMMITTED',
                'timezone' => '+00:00',
                'strict' => true,
                'engine' => 'InnoDB',
            ]);
    }
});

test('a missing security path is a critical failure in every environment', function (): void {
    $command = new class extends DeploymentCheckCommand
    {
        public function engineLines(Capabilities $capabilities): array
        {
            $dialect = new class(DB::connection(), $capabilities) extends MySqlFamilyDialect
            {
                public function __construct($connection, private Capabilities $fixed)
                {
                    parent::__construct($connection, Engine::MySql);
                }

                public function capabilities(): Capabilities
                {
                    return $this->fixed;
                }

                public function requirements(): EngineRequirements
                {
                    return new class implements EngineRequirements
                    {
                        public function checks(): array
                        {
                            return [];
                        }
                    };
                }
            };

            return array_column($this->engineChecks($dialect), null, 'capability');
        }
    };

    $pending = new Capabilities(false, false, false, false, sqlRecordAcl: true, sqlSearch: false, sqlRelationReferences: false);
    $complete = new Capabilities(false, false, false, true, sqlRecordAcl: true, sqlSearch: true, sqlRelationReferences: true);

    $row = $command->engineLines($pending)['database_security_paths'];
    expect($row['state'])->toBe('FAIL')
        ->and($row['severity'])->toBe('critical')
        ->and($row['detail'])->toContain('search')->toContain('relation reference check')->not->toContain('record read ACL');

    expect($command->engineLines($complete)['database_security_paths']['state'])->toBe('OK');
});

test('an unsupported engine is refused in production and reported elsewhere', function (): void {
    $command = new class extends DeploymentCheckCommand
    {
        public function judge(string $driver): array
        {
            return $this->unsupportedEngineCheck($driver);
        }

        public function lines(): array
        {
            return $this->engineChecks(new UnsupportedDialect(DB::connection()));
        }
    };

    expect($command->judge('sqlite')['state'])->toBe('WARN')
        ->and($command->lines())->toBe([]);

    app()->detectEnvironment(fn (): string => 'production');

    expect($command->judge('sqlite')['state'])->toBe('FAIL')
        ->and($command->judge('sqlite')['detail'])->toContain('sqlite');
});

test('deployment-check prints the engine lines and the partitioning note', function (): void {
    Artisan::call('mozia:deployment-check', ['--json' => true]);
    $raw = Artisan::output();
    $checks = array_column(json_decode(substr($raw, 0, strpos($raw, "\n]") + 2), true), null, 'capability');

    foreach (array_keys(erChecks()) as $key) {
        expect($checks)->toHaveKey($key);
    }

    if (erEngine()->isMySqlFamily()) {
        expect($checks['partitions']['state'])->toBe('INFO')
            ->and($checks['partitions']['detail'])->toContain('D7')
            ->and($checks)->toHaveKey('database_security_paths');
    } else {
        // PostgreSQL keeps its own partition line and gets no security-path line.
        expect($checks['partitions']['detail'])->not->toContain('D7')
            ->and($checks)->not->toHaveKey('database_security_paths');
    }
});

test('records with list-shaped top-level data are counted, never changed', function (): void {
    expect(erChecks()['record_shapes']->state)->toBe(RequirementCheck::OK);

    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id]);
    DB::table('records')->where('id', $record->id)->update(['data' => '["a"]']);

    $check = erChecks()['record_shapes'];

    expect($check->state)->toBe(RequirementCheck::WARN)
        ->and($check->detail)->toStartWith('1 record(s)')
        ->and($check->detail)->toContain('mozia:records:canonicalize-shapes')
        ->and(json_decode((string) DB::table('records')->where('id', $record->id)->value('data'), true))->toBe(['a']);
});
