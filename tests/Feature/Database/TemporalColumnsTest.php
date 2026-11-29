<?php

use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\MySql\MoziaMariaDbConnection;
use App\Support\Database\MySql\MoziaMySqlConnection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

/*
|--------------------------------------------------------------------------
| D6 (Core 1.2.0) -- temporal columns are DATETIME on MySQL and MariaDB
|--------------------------------------------------------------------------
|
| A MySQL-family TIMESTAMP ends on 2038-01-19 and is converted through the session time
| zone. Core registers its own connection classes for the `mysql` and `mariadb` drivers,
| whose schema grammar creates every `timestamp()` column as DATETIME. PostgreSQL keeps
| `timestamp`: its grammar is not touched.
*/

function tcEngine(): Engine
{
    return app(DialectResolver::class)->for()->engine();
}

/** The SQL a create of a table with every temporal helper compiles to on $connection. */
function tcCreateSql(Connection $connection): string
{
    $connection->useDefaultSchemaGrammar();

    $blueprint = new Blueprint($connection, 'probe', function (Blueprint $table): void {
        $table->id();
        $table->timestamp('plain');
        $table->timestamp('precise', 3);
        $table->timestampTz('zoned');
        $table->timestamp('stamped')->useCurrent()->useCurrentOnUpdate();
        $table->timestamps();
        $table->softDeletes();
    });
    $blueprint->create();

    return strtolower(implode(";\n", $blueprint->toSql()));
}

test('the Core MySQL and MariaDB connections create timestamp columns as datetime', function (string $class): void {
    // No server is needed: the connection never opens to compile a create.
    $connection = new $class(fn () => throw new RuntimeException('no connection expected'), 'mozia', '', [
        'driver' => $class === MoziaMariaDbConnection::class ? 'mariadb' : 'mysql',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_bin',
    ]);

    $sql = tcCreateSql($connection);

    expect($sql)->not->toContain(' timestamp')
        ->toContain('`plain` datetime not null')
        ->toContain('`precise` datetime(3) not null')
        ->toContain('`zoned` datetime not null')
        ->toContain('`stamped` datetime not null default current_timestamp on update current_timestamp')
        ->toContain('`created_at` datetime null')
        ->toContain('`updated_at` datetime null')
        ->toContain('`deleted_at` datetime null');
})->with([
    // Keyed: a bare [ClassA::class, ClassB::class] is callable to Pest (is_callable() through
    // Macroable's __callStatic), which calls it while loading the datasets and throws.
    'mysql' => [MoziaMySqlConnection::class],
    'mariadb' => [MoziaMariaDbConnection::class],
]);

test('the configured connection is Core\'s on the MySQL family and Laravel\'s on PostgreSQL', function (): void {
    $connection = DB::connection();

    match (tcEngine()) {
        Engine::MySql => expect($connection)->toBeInstanceOf(MoziaMySqlConnection::class),
        Engine::MariaDb => expect($connection)->toBeInstanceOf($connection->getDriverName() === 'mariadb' ? MoziaMariaDbConnection::class : MoziaMySqlConnection::class),
        default => expect($connection)->not->toBeInstanceOf(MoziaMySqlConnection::class),
    };
});

test('no Core table has a timestamp column on the MySQL family, and PostgreSQL keeps its own', function (): void {
    $engine = tcEngine();

    if ($engine === Engine::Postgres) {
        $types = collect(Schema::getColumns('records'))->pluck('type_name', 'name');

        // Unchanged: PostgreSQL's `timestamp` has no 2038 limit and no conversion.
        expect($types['created_at'])->toBe('timestamp')
            ->and($types['updated_at'])->toBe('timestamp');

        return;
    }

    $timestamps = [];

    // This database only: on the MySQL family a schema is a database.
    foreach (Schema::getTables(DB::connection()->getDatabaseName()) as $table) {
        foreach (Schema::getColumns($table['name']) as $column) {
            if (strtolower((string) $column['type_name']) === 'timestamp') {
                $timestamps[] = "{$table['name']}.{$column['name']}";
            }
        }
    }

    expect($timestamps)->toBe([])
        ->and(collect(Schema::getColumns('records'))->pluck('type_name', 'name')['created_at'])->toBe('datetime');
})->skip(fn (): bool => ! tcEngine()->isSupported(), 'not a supported engine');

test('an expiry after 2038 is stored and read back exactly, in UTC', function (): void {
    $app = App::factory()->create();
    $user = AppUser::factory()->create(['app_id' => $app->id]);
    $expires = CarbonImmutable::parse('2040-06-01 12:34:56', 'UTC');

    $id = DB::table('app_sessions')->insertGetId([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => hash('sha256', uniqid('', true)),
        'expires_at' => $expires,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $stored = CarbonImmutable::parse((string) DB::table('app_sessions')->where('id', $id)->value('expires_at'), 'UTC');

    expect($stored->equalTo($expires))->toBeTrue("stored {$stored->toIso8601String()}")
        ->and(DB::table('app_sessions')->where('expires_at', '>', CarbonImmutable::parse('2038-01-20', 'UTC'))->count())->toBe(1);
})->skip(fn (): bool => ! tcEngine()->isSupported(), 'not a supported engine');
