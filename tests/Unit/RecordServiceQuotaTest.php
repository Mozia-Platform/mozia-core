<?php

use App\Contracts\QuotaServiceInterface;
use App\Exceptions\QuotaExceededException;
use App\Services\NullQuotaService;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Services\RecordService;
use Tests\TestCase;

uses(TestCase::class, \Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * FIX-03B — the record quota is asked where the record is made.
 *
 * It used to be asked by middleware, from a cached count, a whole request before the
 * insert. These assert the *contract*: that the guard runs, that it runs inside the
 * transaction that inserts (which is the entire correctness argument -- outside one it
 * locks and releases and guarantees nothing), and that a refusal leaves nothing behind.
 *
 * Whether the lock genuinely serialises is a property of the implementation behind the
 * interface and cannot be shown here: core ships NullQuotaService, which has no ceiling.
 * That proof is the cloud package's tests/Concurrency/record_quota_race.php, against
 * real PostgreSQL with independent processes.
 */
function recordQuotaFixture(): array
{
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);

    return [$app, $collection];
}

test('a refused record quota throws and leaves no row behind', function (): void {
    [$app, $collection] = recordQuotaFixture();

    $quota = Mockery::mock(QuotaServiceInterface::class);
    $quota->shouldReceive('guardRecordCreation')
        ->once()
        ->withArgs(fn (App $resolved): bool => $resolved->id === $app->id)
        ->andReturn(['metric' => 'records', 'limit' => 10, 'current' => 10]);
    $quota->shouldReceive('checkQuota')->zeroOrMoreTimes()->andReturnNull();

    app()->instance(QuotaServiceInterface::class, $quota);

    expect(fn () => app(RecordService::class)->create($app, $collection, ['data' => ['title' => 'nope']]))
        ->toThrow(QuotaExceededException::class);

    expect(Record::query()->withTrashed()->where('app_id', $app->id)->count())->toBe(0);
});

test('the guard is consulted inside the transaction that inserts the record', function (): void {
    [$app, $collection] = recordQuotaFixture();

    $levelInsideGuard = null;
    // RefreshDatabase already holds a transaction, so "greater than zero" is true
    // wherever the guard is called. The question is whether `create()` opened one of
    // its own, which means comparing against the level outside the call.
    $levelOutside = DB::transactionLevel();

    $quota = Mockery::mock(QuotaServiceInterface::class);
    $quota->shouldReceive('guardRecordCreation')
        ->once()
        ->andReturnUsing(function () use (&$levelInsideGuard): ?array {
            // The whole correctness argument. Asked outside the inserting transaction,
            // the implementation's row lock is taken and released before the insert and
            // guarantees nothing at all.
            $levelInsideGuard = DB::transactionLevel();

            return null;
        });
    $quota->shouldReceive('checkQuota')->zeroOrMoreTimes()->andReturnNull();

    $usage = Mockery::mock(\App\Contracts\QuotaUsageTrackerInterface::class);
    $usage->shouldReceive('incrementRecordWriteCount')->once();

    app()->instance(QuotaServiceInterface::class, $quota);
    app()->instance(\App\Contracts\QuotaUsageTrackerInterface::class, $usage);

    app(RecordService::class)->create($app, $collection, ['data' => ['title' => 'ok']]);

    expect($levelInsideGuard)->toBeGreaterThan($levelOutside);
});

test('a self-hosted install refuses no record', function (): void {
    [$app] = recordQuotaFixture();

    expect((new NullQuotaService)->guardRecordCreation($app))->toBeNull();
});
