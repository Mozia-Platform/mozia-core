<?php

use App\Support\Database\Dialect\MySql\MySqlFamilyLockingSql;
use App\Support\Database\Dialect\Postgres\PostgresLockingSql;
use Illuminate\Database\Connection;
use Tests\TestCase;

uses(TestCase::class);

/*
| DB-8: the locks Laravel's builder cannot express portably (LockingSql). The application
| lock is the SQL BootstrapAdmin ran before the move, on each engine.
*/

test('the application lock is PostgreSQL\'s advisory lock and the MySQL family\'s GET_LOCK', function () {
    $postgres = Mockery::mock(Connection::class);
    $postgres->shouldReceive('selectOne')->once()->with('SELECT pg_try_advisory_lock(?) AS locked', [7430150001])->andReturn((object) ['locked' => true]);
    $postgres->shouldReceive('selectOne')->once()->with('SELECT pg_advisory_unlock(?)', [7430150001])->andReturn((object) []);

    $mysql = Mockery::mock(Connection::class);
    $mysql->shouldReceive('selectOne')->once()->with('SELECT GET_LOCK(?, 0) AS locked', ['mozia:bootstrap-admin'])->andReturn((object) ['locked' => 0]);
    $mysql->shouldReceive('selectOne')->once()->with('SELECT RELEASE_LOCK(?)', ['mozia:bootstrap-admin'])->andReturn((object) []);

    $pgLocks = new PostgresLockingSql;
    $myLocks = new MySqlFamilyLockingSql;

    expect($pgLocks->tryApplicationLock($postgres, 7430150001, 'mozia:bootstrap-admin'))->toBeTrue()
        ->and($myLocks->tryApplicationLock($mysql, 7430150001, 'mozia:bootstrap-admin'))->toBeFalse();

    $pgLocks->releaseApplicationLock($postgres, 7430150001, 'mozia:bootstrap-admin');
    $myLocks->releaseApplicationLock($mysql, 7430150001, 'mozia:bootstrap-admin');
});
