<?php

use App\Models\User;
use App\Support\Retention\RetentionPruner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Services\AppEmailVerificationService;
use Modules\Apps\app\Services\AppPasswordResetService;
use Modules\Apps\app\Services\AppSessionService;

/**
 * REL-07B: retention deletes only what a configured policy names, only what has expired or
 * aged past it, only within the app it is told to, in bounded batches -- and never record
 * data, version history or analytics.
 */
function rpApp(): array
{
    $owner = User::factory()->create(['email' => 'owner-'.uniqid().'@mozia-rp.io']);
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    return [$owner, $app, $appUser];
}

function rpLog(App $app, CarbonImmutable $at, string $endpoint = 'api/apps/x/records'): void
{
    DB::table('api_request_logs')->insert([
        'app_id' => $app->id, 'method' => 'GET', 'endpoint' => $endpoint, 'status_code' => 200,
        'duration_ms' => 5, 'ip_address' => '203.0.113.77', 'created_at' => $at,
    ]);
}

function rpSession(App $app, AppUser $user, ?CarbonImmutable $expires): void
{
    DB::table('app_sessions')->insert([
        'app_id' => $app->id, 'app_user_id' => $user->id, 'token_hash' => hash('sha256', uniqid('', true)),
        'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function rpToken(string $table, AppUser $user, CarbonImmutable $expires): void
{
    DB::table($table)->insert([
        'app_user_id' => $user->id, 'token_hash' => hash('sha256', uniqid('', true)),
        'expires_at' => $expires, 'created_at' => now(),
    ]);
}

/** A representative data set for one app: old and recent of every category, plus data that must survive. */
function rpSeed(App $app, AppUser $user): void
{
    $now = CarbonImmutable::now();
    foreach ([40, 35, 31] as $days) {
        rpLog($app, $now->subDays($days));
    }
    rpLog($app, $now->subDays(5));
    rpSession($app, $user, $now->subDays(10));
    rpSession($app, $user, $now->subDays(9));
    rpSession($app, $user, $now->addDays(20));
    rpSession($app, $user, null);
    rpToken('app_email_verifications', $user, $now->subDays(3));
    rpToken('app_email_verifications', $user, $now->addHour());
    rpToken('app_password_resets', $user, $now->subDays(3));
    rpToken('app_password_resets', $user, $now->addHour());
    DB::table('record_versions')->insert([
        'record_id' => 1, 'collection_id' => 1, 'app_id' => $app->id, 'data' => json_encode(['v' => 1]),
        'operation' => 'updated', 'created_at' => $now->subYears(3),
    ]);
    DB::table('analytics')->insert(['app_id' => $app->id, 'event' => 'old', 'created_at' => $now->subYears(3), 'updated_at' => $now->subYears(3)]);
}

/** @return array<string, int> */
function rpCounts(App $app): array
{
    $users = DB::table('app_users')->where('app_id', $app->id)->pluck('id');

    return [
        'api_request_logs' => DB::table('api_request_logs')->where('app_id', $app->id)->count(),
        'app_sessions' => DB::table('app_sessions')->where('app_id', $app->id)->count(),
        'app_email_verifications' => DB::table('app_email_verifications')->whereIn('app_user_id', $users)->count(),
        'app_password_resets' => DB::table('app_password_resets')->whereIn('app_user_id', $users)->count(),
        'record_versions' => DB::table('record_versions')->where('app_id', $app->id)->count(),
        'analytics' => DB::table('analytics')->where('app_id', $app->id)->count(),
    ];
}

function rpPolicy(): void
{
    config([
        'mozia.retention.api_request_logs_days' => 30,
        'mozia.retention.expired_app_sessions_grace_days' => 7,
        'mozia.retention.expired_app_tokens_grace_days' => 1,
    ]);
}

const RP_SEEDED = ['api_request_logs' => 4, 'app_sessions' => 4, 'app_email_verifications' => 2, 'app_password_resets' => 2, 'record_versions' => 1, 'analytics' => 1];
const RP_PRUNED = ['api_request_logs' => 1, 'app_sessions' => 2, 'app_email_verifications' => 1, 'app_password_resets' => 1, 'record_versions' => 1, 'analytics' => 1];

// --- no policy, no schedule -------------------------------------------------------------

test('with no policy nothing is pruned and nothing is scheduled', function (): void {
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $this->artisan('mozia:prune', ['--force' => true])
        ->expectsOutputToContain('api_request_logs: no retention policy configured; kept.')
        ->expectsOutputToContain('Nothing to do')
        ->assertExitCode(0);

    expect(rpCounts($app))->toBe(RP_SEEDED);

    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);
    expect($commands->filter(fn (string $c): bool => str_contains($c, 'prune') || str_contains($c, 'clear-resets'))->all())->toBe([]);
});

test('turning the schedule on schedules every task without overlap, on one server', function (): void {
    config(['mozia.retention.schedule' => true, 'mozia.retention.failed_jobs_hours' => 168, 'mozia.retention.expired_sanctum_tokens_hours' => 24]);
    require base_path('routes/console.php');

    $events = collect(app(Schedule::class)->events())->keyBy(fn ($event) => preg_replace('/^.*artisan\'?\s+/', '', (string) $event->command));

    expect($events->keys()->all())->toContain('mozia:prune --force', 'auth:clear-resets', 'queue:prune-failed --hours=168', 'sanctum:prune-expired --hours=24')
        ->and($events['mozia:prune --force']->withoutOverlapping)->toBeTrue()
        ->and($events['mozia:prune --force']->onOneServer)->toBeTrue();
});

test('pruning is a console operation only: no HTTP route reaches it', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->filter(fn (string $uri): bool => str_contains($uri, 'prune') || str_contains($uri, 'retention'));

    expect($uris->all())->toBe([]);
});

// --- dry run and selection --------------------------------------------------------------

test('a dry run reports exact candidate counts and changes nothing', function (): void {
    rpPolicy();
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $this->artisan('mozia:prune', ['--dry-run' => true])
        ->expectsTable(['Category', 'Kind', 'Older than', 'Candidates'], [
            ['api_request_logs', 'operational log', CarbonImmutable::now()->subDays(30)->toDateTimeString(), 3],
            ['app_sessions', 'expired session', CarbonImmutable::now()->subDays(7)->toDateTimeString(), 2],
            ['app_email_verifications', 'expired one-time token', CarbonImmutable::now()->subDays(1)->toDateTimeString(), 1],
            ['app_password_resets', 'expired one-time token', CarbonImmutable::now()->subDays(1)->toDateTimeString(), 1],
        ])
        ->expectsOutputToContain('Dry run: nothing was deleted.')
        ->assertExitCode(0);

    expect(rpCounts($app))->toBe(RP_SEEDED);
})->freezeTime();

test('a run deletes only aged and expired rows, never version history or analytics', function (): void {
    rpPolicy();
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $this->artisan('mozia:prune', ['--force' => true])->assertExitCode(0);

    expect(rpCounts($app))->toBe(RP_PRUNED)
        // The survivors are the right ones: recent log, live and never-expiring sessions, live tokens.
        ->and(DB::table('api_request_logs')->where('app_id', $app->id)->where('created_at', '>', now()->subDays(30))->count())->toBe(1)
        ->and(DB::table('app_sessions')->where('app_id', $app->id)->whereNull('expires_at')->count())->toBe(1)
        ->and(DB::table('app_sessions')->where('app_id', $app->id)->where('expires_at', '>', now())->count())->toBe(1);
});

test('a run limited to one app leaves every other app\'s rows alone', function (): void {
    rpPolicy();
    [, $mine, $myUser] = rpApp();
    [, $theirs, $theirUser] = rpApp();
    rpSeed($mine, $myUser);
    rpSeed($theirs, $theirUser);

    $this->artisan('mozia:prune', ['--force' => true, '--app' => $mine->id])->assertExitCode(0);

    expect(rpCounts($mine))->toBe(RP_PRUNED)
        ->and(rpCounts($theirs))->toBe(RP_SEEDED);
});

test('a category filter prunes only that category', function (): void {
    rpPolicy();
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $this->artisan('mozia:prune', ['--force' => true, '--category' => ['app_sessions']])->assertExitCode(0);

    expect(rpCounts($app))->toBe(array_merge(RP_SEEDED, ['app_sessions' => 2]));
});

test('an empty database is a clean no-op', function (): void {
    rpPolicy();

    $this->artisan('mozia:prune', ['--force' => true])
        ->expectsOutputToContain('Nothing is eligible. Nothing was deleted.')
        ->assertExitCode(0);
});

// --- bounds, interruption, idempotency --------------------------------------------------

test('a run is bounded by batch size and batch count, and the next run continues', function (): void {
    config(['mozia.retention.api_request_logs_days' => 30]);
    [, $app] = rpApp();
    foreach (range(1, 7) as $i) {
        rpLog($app, CarbonImmutable::now()->subDays(40 + $i));
    }

    $this->artisan('mozia:prune', ['--force' => true, '--batch' => 2, '--max-batches' => 2])
        ->expectsOutputToContain('api_request_logs: deleted 4, still eligible 3.')
        ->expectsOutputToContain('the rest is deleted by the next run')
        ->assertExitCode(0);
    expect(DB::table('api_request_logs')->where('app_id', $app->id)->count())->toBe(3);

    $this->artisan('mozia:prune', ['--force' => true, '--batch' => 2, '--max-batches' => 2])->assertExitCode(0);
    expect(DB::table('api_request_logs')->where('app_id', $app->id)->count())->toBe(0);

    // Idempotent: a further run has nothing to do.
    $this->artisan('mozia:prune', ['--force' => true])
        ->expectsOutputToContain('Nothing is eligible')
        ->assertExitCode(0);
});

test('an interrupted run keeps its committed batches, releases its lock, and is finished by the next run', function (): void {
    config(['mozia.retention.api_request_logs_days' => 30]);
    [, $app] = rpApp();
    foreach (range(1, 6) as $i) {
        rpLog($app, CarbonImmutable::now()->subDays(40 + $i));
    }
    rpLog($app, CarbonImmutable::now()->subDay());

    // Dies on its second batch, as a killed worker or a lost connection would.
    app()->instance(RetentionPruner::class, new class extends RetentionPruner
    {
        public int $calls = 0;

        public function pruneBatch(string $category, int $appId, CarbonImmutable $cutoff, int $limit): int
        {
            if (++$this->calls === 2) {
                throw new RuntimeException('simulated interruption');
            }

            return parent::pruneBatch($category, $appId, $cutoff, $limit);
        }
    });

    expect(fn () => Artisan::call('mozia:prune', ['--force' => true, '--batch' => 2]))
        ->toThrow(RuntimeException::class, 'simulated interruption');

    // Exactly the first batch went; no batch was half-applied.
    expect(DB::table('api_request_logs')->where('app_id', $app->id)->count())->toBe(5)
        ->and(Cache::lock('mozia:prune', 10)->get())->toBeTrue('the interrupted run did not release its lock');
    Cache::lock('mozia:prune')->forceRelease();

    app()->forgetInstance(RetentionPruner::class);
    $this->artisan('mozia:prune', ['--force' => true, '--batch' => 2])->assertExitCode(0);

    expect(DB::table('api_request_logs')->where('app_id', $app->id)->count())->toBe(1);
});

test('a second run cannot start while one holds the lock', function (): void {
    rpPolicy();
    [, $app, $user] = rpApp();
    rpSeed($app, $user);
    $held = Cache::lock('mozia:prune', 60);
    $held->get();

    $this->artisan('mozia:prune', ['--force' => true])
        ->expectsOutputToContain('Another mozia:prune run holds the lock. Nothing was deleted.')
        ->assertExitCode(1);

    expect(rpCounts($app))->toBe(RP_SEEDED);
    $held->release();
});

// --- refusals and confidentiality -------------------------------------------------------

test('an unusable policy is refused before anything is deleted', function (string $value): void {
    config(['mozia.retention.api_request_logs_days' => $value]);
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $this->artisan('mozia:prune', ['--force' => true])
        ->expectsOutputToContain('must be a whole number of days, at least 1')
        ->assertExitCode(1);

    expect(rpCounts($app))->toBe(RP_SEEDED);
})->with(['zero would mean everything' => '0', 'negative' => '-5', 'not a number' => 'thirty']);

test('deletion needs confirmation unless forced', function (): void {
    rpPolicy();
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $this->artisan('mozia:prune')
        ->expectsConfirmation('Delete these rows? They cannot be recovered except from a backup.', 'no')
        ->assertExitCode(1);

    expect(rpCounts($app))->toBe(RP_SEEDED);
});

test('output and the audit log carry counts, never row contents', function (): void {
    Log::spy();
    rpPolicy();
    [, $app, $user] = rpApp();
    rpLog($app, CarbonImmutable::now()->subDays(60), 'api/apps/secret-endpoint-marker');

    Artisan::call('mozia:prune', ['--force' => true]);
    $output = Artisan::output();

    expect(str_contains($output, 'secret-endpoint-marker'))->toBeFalse('row content printed')
        ->and(str_contains($output, '203.0.113.77'))->toBeFalse('ip address printed');
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'mozia:prune finished.'
        && $context['deleted']['api_request_logs'] === 1
        && ! str_contains(json_encode($context), 'secret-endpoint-marker'));
});

// --- what remains is still served -------------------------------------------------------

test('after pruning, retained logs are still listed and live sessions still authenticate', function (): void {
    rpPolicy();
    config(['mozia.devtools.enabled' => true]);
    [$owner, $app, $user] = rpApp();
    rpLog($app, CarbonImmutable::now()->subDays(60), 'api/old');
    rpLog($app, CarbonImmutable::now()->subDays(2), 'api/recent');
    $live = app(AppSessionService::class)->create($app, $user, [], 'rp-live-token-'.uniqid());
    rpSession($app, $user, CarbonImmutable::now()->subDays(30));

    $this->artisan('mozia:prune', ['--force' => true])->assertExitCode(0);

    $endpoints = collect($this->actingAs($owner, 'sanctum')->getJson("/api/apps/{$app->id}/devtools/api-logs")->json('data'))->pluck('endpoint');
    expect($endpoints)->toContain('api/recent')->not->toContain('api/old')
        ->and(DB::table('app_sessions')->where('id', $live->id)->exists())->toBeTrue();
});

test('the existing cleanExpired helpers now prune per app, in batches', function (): void {
    [, $mine, $myUser] = rpApp();
    [, $theirs, $theirUser] = rpApp();
    rpSession($mine, $myUser, CarbonImmutable::now()->subMinute());
    rpSession($mine, $myUser, CarbonImmutable::now()->addDay());
    rpSession($theirs, $theirUser, CarbonImmutable::now()->subMinute());

    expect(app(AppSessionService::class)->cleanExpired($mine))->toBe(1)
        ->and(DB::table('app_sessions')->where('app_id', $mine->id)->count())->toBe(1)
        ->and(DB::table('app_sessions')->where('app_id', $theirs->id)->count())->toBe(1);
});

test('the token cleanExpired helpers prune expired tokens of every app and keep live ones', function (): void {
    [, $mine, $myUser] = rpApp();
    [, $theirs, $theirUser] = rpApp();

    foreach (['app_email_verifications', 'app_password_resets'] as $table) {
        rpToken($table, $myUser, CarbonImmutable::now()->subMinute());
        rpToken($table, $myUser, CarbonImmutable::now()->addHour());
        rpToken($table, $theirUser, CarbonImmutable::now()->subMinute());
    }

    expect(app(AppEmailVerificationService::class)->cleanExpired())->toBe(2)
        ->and(app(AppPasswordResetService::class)->cleanExpired())->toBe(2)
        ->and(DB::table('app_email_verifications')->pluck('app_user_id')->all())->toBe([$myUser->id])
        ->and(DB::table('app_password_resets')->pluck('app_user_id')->all())->toBe([$myUser->id]);
});

// --- portable SQL (Core 1.2.0, P1) ------------------------------------------------------

test('a batch deletes the oldest eligible ids up to its bound, and only that app\'s', function (): void {
    [, $mine] = rpApp();
    [, $theirs] = rpApp();
    $cutoff = CarbonImmutable::now()->subDays(30);

    foreach (range(1, 5) as $i) {
        rpLog($mine, CarbonImmutable::now()->subDays(40 + $i));
        rpLog($theirs, CarbonImmutable::now()->subDays(40 + $i));
    }
    rpLog($mine, CarbonImmutable::now()->subDay());

    $before = DB::table('api_request_logs')->where('app_id', $mine->id)->orderBy('id')->pluck('id')->all();

    expect(app(RetentionPruner::class)->pruneBatch('api_request_logs', $mine->id, $cutoff, 2))->toBe(2)
        ->and(DB::table('api_request_logs')->where('app_id', $mine->id)->orderBy('id')->pluck('id')->all())->toBe(array_slice($before, 2))
        ->and(DB::table('api_request_logs')->where('app_id', $theirs->id)->count())->toBe(5)
        ->and(app(RetentionPruner::class)->pruneBatch('api_request_logs', $mine->id, $cutoff, 10))->toBe(3)
        ->and(app(RetentionPruner::class)->pruneBatch('api_request_logs', $mine->id, $cutoff, 10))->toBe(0)
        ->and(DB::table('api_request_logs')->where('app_id', $mine->id)->count())->toBe(1);
});

test('a batch never deletes through a LIMIT subquery or a subquery on the table it deletes from', function (string $category): void {
    rpPolicy();
    [, $app, $user] = rpApp();
    rpSeed($app, $user);

    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    $pruner = app(RetentionPruner::class);
    $table = RetentionPruner::CATEGORIES[$category]['table'];
    $deleted = $pruner->pruneBatch($category, $app->id, $pruner->cutoff($pruner->period($category), CarbonImmutable::now()), 1000);

    $deletes = array_values(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'delete')));

    // MySQL and MariaDB refuse both forms (1235, 1093); the ids are selected first instead.
    expect($deleted)->toBe(RP_SEEDED[$category] - RP_PRUNED[$category])
        ->and($deletes)->toHaveCount(1)
        ->and($deletes[0])->not->toContain(' limit ')
        ->and(preg_match('/\(\s*select\b[^)]*\bfrom\s+[`"]?'.$table.'[`"]?/', $deletes[0]))->toBe(0);
})->with(array_keys(RetentionPruner::CATEGORIES));

// --- deployment check -------------------------------------------------------------------

test('the deployment check says whether anything is pruned', function (): void {
    $state = function (): array {
        Artisan::call('mozia:deployment-check', ['--json' => true]);
        $raw = Artisan::output();
        $checks = array_column(json_decode(substr($raw, 0, strpos($raw, "\n]") + 2), true), null, 'capability');

        return [$checks['retention']['state'], $checks['retention']['detail']];
    };

    expect($state())->toBe(['INFO', 'No retention policy: request logs and expired sessions and tokens are kept indefinitely. See docs/operations/RETENTION.md.']);

    config(['mozia.retention.schedule' => true]);
    expect($state()[0])->toBe('WARN');

    rpPolicy();
    expect($state()[0])->toBe('OK');

    config(['mozia.retention.api_request_logs_days' => '0']);
    expect($state()[0])->toBe('FAIL');
});
