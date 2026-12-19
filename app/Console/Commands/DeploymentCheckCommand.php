<?php

namespace App\Console\Commands;

use App\Models\CloudHook;
use App\Models\User;
use App\Services\Functions\FunctionRunner;
use App\Support\Database\Dialect\Capabilities;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\RequirementCheck;
use App\Support\Database\Dialect\SqlDialect;
use App\Support\Database\PartitionManager;
use App\Support\Realtime\RealtimeAvailability;
use App\Support\Retention\RetentionPruner;
use App\Support\Security\CliTokens;
use App\Support\Security\EncryptedDataProbe;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * What this deployment can actually do.
 *
 * Every capability Mozia claims depends on infrastructure that may or may not be there,
 * and the failure mode that matters is the quiet one: a queue connection nobody runs a
 * worker for, a disk whose credentials are wrong, a realtime feature configured on a
 * server with no transport. Each of those looks healthy until a user notices nothing
 * happened.
 *
 * This prints the state of each one and exits non-zero when a *claimed* capability
 * cannot be served. Run it after deploying, and in CI against a production-shaped
 * install.
 *
 * REL-06 adds the settings that make a deployment unsafe rather than incapable -- debug
 * mode, the application key, sample accounts, open registration, the database version --
 * and the features Core 1.0 does not serve. Each row carries a severity; only `critical`
 * fails the command, and an excluded feature is never critical merely for being absent.
 */
class DeploymentCheckCommand extends Command
{
    protected $signature = 'mozia:deployment-check
                            {--json : Machine-readable output}';

    protected $description = 'Report which Mozia capabilities this deployment can serve and whether it is configured safely; fail on a critical finding';

    protected bool $verbose = false;

    /** The default connection's dialect, once connected. */
    protected ?SqlDialect $dialect = null;

    /** @var array<int, array{capability: string, state: string, severity: string, detail: string}>|null */
    protected ?array $requirementRows = null;

    public function handle(RealtimeAvailability $realtime): int
    {
        // CI logs are public and this command runs precisely when something failed.
        // A driver exception carries internal hostnames, private addresses, database
        // usernames and, from the AWS SDK, the access key id -- so the raw message is
        // behind -v and the default says only what kind of failure it was.
        $this->verbose = $this->output->isVerbose();

        $database = $this->checkDatabase();
        $databaseUp = $database['state'] !== 'FAIL';

        $checks = [
            $this->checkEnvironment(),
            $this->checkDebug(),
            $this->checkAppKey(),
            $database,
            ...$this->checkEngine(),
            $this->checkEncryptedData($databaseUp),
            $this->checkPartitions($databaseUp),
            $this->checkWritablePaths(),
            $this->checkCache(),
            $this->checkQueue(),
            $this->checkScheduler(),
            $this->checkRetention(),
            $this->checkStorage(),
            $this->checkRegistration(),
            $this->checkCliTokens(),
            $this->checkSampleAccounts($databaseUp),
            $this->checkRealtime($realtime),
            $this->checkPush(),
            $this->checkFunctions(),
            $this->checkCloudCode($databaseUp),
            $this->checkPayments(),
            $this->checkBilling(),
            $this->checkDevtools(),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($checks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(
                ['Capability', 'State', 'Severity', 'Detail'],
                array_map(static fn (array $c): array => [$c['capability'], $c['state'], $c['severity'], $c['detail']], $checks),
            );
        }

        $failed = array_values(array_filter($checks, static fn (array $c): bool => $c['state'] === 'FAIL'));

        if ($failed !== []) {
            foreach ($failed as $check) {
                $this->say("{$check['capability']}: {$check['detail']}", 'error');
            }

            return self::FAILURE;
        }

        $degraded = array_filter($checks, static fn (array $c): bool => $c['state'] === 'UNAVAILABLE');

        if ($degraded !== []) {
            $this->say('Some capabilities are unavailable. That is a supported deployment mode; it is reported, not assumed.', 'comment');
        }

        return self::SUCCESS;
    }

    /**
     * A human-facing line that must not corrupt `--json`.
     *
     * `$this->error()` and `$this->warn()` write to standard output, so under `--json`
     * they appended prose after the document and every consumer's `json_decode()`
     * returned null -- including the CI step written to assert on it. In JSON mode these
     * go to standard error instead, where an operator still sees them and a parser does
     * not.
     */
    protected function say(string $message, string $style): void
    {
        if ($this->option('json')) {
            $this->output->getErrorStyle()->writeln("<{$style}>{$message}</{$style}>");

            return;
        }

        $this->line($message, $style);
    }

    /**
     * The cause of a failure, in a form safe for a public log unless -v was asked for.
     */
    protected function cause(Throwable $e): string
    {
        return $this->verbose
            ? get_class($e).': '.$e->getMessage()
            : get_class($e).' (run with -v for the driver message, which may contain hostnames and usernames).';
    }

    /**
     * REL-06: every state maps to one severity, so automation can act on it without knowing
     * each capability. Only `critical` makes the command exit non-zero.
     *
     *  - critical: FAIL -- unsafe, or a claimed capability that cannot be served.
     *  - warning:  WARN, DEGRADED, UNAVAILABLE -- works, but not the way production should,
     *              or a conditional feature this deployment cannot serve.
     *  - info:     OK, INFO, DISABLED -- as intended; DISABLED is a feature Core 1.0 does
     *              not include, refused with a documented error.
     */
    protected const SEVERITY = [
        'FAIL' => 'critical',
        'WARN' => 'warning',
        'DEGRADED' => 'warning',
        'UNAVAILABLE' => 'warning',
        'OK' => 'info',
        'INFO' => 'info',
        'DISABLED' => 'info',
    ];

    /** The PostgreSQL major version Core 1.0 is released against. */
    public const SUPPORTED_POSTGRES_MAJOR = 16;

    /**
     * @return array{capability: string, state: string, severity: string, detail: string}
     */
    protected function check(string $capability, string $state, string $detail): array
    {
        return ['capability' => $capability, 'state' => $state, 'severity' => self::SEVERITY[$state], 'detail' => $detail];
    }

    protected function isProduction(): bool
    {
        return app()->environment('production');
    }

    protected function checkEnvironment(): array
    {
        $env = (string) app()->environment();

        return $this->isProduction()
            ? $this->check('environment', 'OK', "APP_ENV is 'production'.")
            : $this->check('environment', 'WARN', "APP_ENV is '{$env}', not 'production': development defaults apply and the production checks below are relaxed.");
    }

    protected function checkDebug(): array
    {
        if (! config('app.debug')) {
            return $this->check('debug', 'OK', 'APP_DEBUG is off: errors are answered without internals.');
        }

        // An exception page shows the stack, the query and its bindings, and the request to
        // whoever triggered it.
        return $this->isProduction()
            ? $this->check('debug', 'FAIL', 'APP_DEBUG is true in production: error responses expose stack traces, SQL and configuration to any caller. Set APP_DEBUG=false.')
            : $this->check('debug', 'WARN', 'APP_DEBUG is true. Never in production.');
    }

    /**
     * Shape only. The key itself is never printed, hashed, or compared with anything.
     */
    protected function checkAppKey(): array
    {
        $key = (string) config('app.key');
        $cipher = (string) config('app.cipher');

        if ($key === '') {
            return $this->check('app_key', 'FAIL', 'APP_KEY is not set. Generate one with `php artisan key:generate --show` and keep it with your backups.');
        }

        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        if ($raw === false || ! Encrypter::supported($raw, $cipher)) {
            return $this->check('app_key', 'FAIL', "APP_KEY is not a valid key for the '{$cipher}' cipher. Encrypted columns and sessions cannot be used.");
        }

        return $this->check('app_key', 'OK', "APP_KEY is set and valid for '{$cipher}'.");
    }

    /**
     * REL-08: a database restored under another APP_KEY passes every other check and fails
     * only when someone opens a plugin's settings or signs in with two-factor. Decrypt a
     * sample now. Counts only, never a value.
     */
    protected function checkEncryptedData(bool $databaseUp): array
    {
        if (! $databaseUp || (string) config('app.key') === '') {
            return $this->check('encryption', 'INFO', 'Not checked: needs the database and an APP_KEY.');
        }

        try {
            ['checked' => $checked, 'failed' => $failed] = app(EncryptedDataProbe::class)->probe();
        } catch (Throwable $e) {
            return $this->check('encryption', 'WARN', 'Could not be checked. '.$this->cause($e));
        }

        return match (true) {
            $failed > 0 => $this->check('encryption', 'FAIL', "{$failed} of {$checked} sampled encrypted value(s) cannot be decrypted with this APP_KEY: the data was encrypted with another key (a restore under the wrong key?). Restore the original key from your secrets backup."),
            $checked === 0 => $this->check('encryption', 'OK', 'No encrypted data stored yet.'),
            default => $this->check('encryption', 'OK', "{$checked} sampled encrypted value(s) decrypt with this APP_KEY."),
        };
    }

    /**
     * Records are LIST-partitioned by collection on PostgreSQL. A collection without its own
     * partition still works (its rows live in records_default); say how many there are
     * rather than let partition creation fail unseen. Counts only.
     */
    protected function checkPartitions(bool $databaseUp): array
    {
        if (! $databaseUp) {
            return $this->check('partitions', 'INFO', 'Not checked: needs the database.');
        }

        try {
            $missing = app(PartitionManager::class)->collectionsWithoutPartition();
        } catch (Throwable $e) {
            return $this->check('partitions', 'WARN', 'Could not be checked. '.$this->cause($e));
        }

        return match (true) {
            $missing === null && $this->dialect?->engine()->isMySqlFamily() => $this->check('partitions', 'INFO', 'Records are not partitioned on MySQL/MariaDB (capability difference, D7).'),
            $missing === null => $this->check('partitions', 'INFO', 'Not PostgreSQL: records are not partitioned.'),
            $missing === 0 => $this->check('partitions', 'OK', 'Every collection has its own records partition.'),
            default => $this->check('partitions', 'WARN', "{$missing} collection(s) have no partition of their own; their records live in records_default and stay readable and writable. See the log for why each was not created."),
        };
    }

    protected function checkWritablePaths(): array
    {
        $paths = [
            storage_path('app'),
            storage_path('framework/cache'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
            base_path('bootstrap/cache'),
        ];

        $unwritable = array_values(array_filter($paths, static fn (string $path): bool => ! is_dir($path) || ! is_writable($path)));

        if ($unwritable !== []) {
            $relative = array_map(static fn (string $path): string => ltrim(str_replace(base_path(), '', $path), '/') ?: $path, $unwritable);

            return $this->check('writable_paths', 'FAIL', 'Missing or not writable by this user: '.implode(', ', $relative).'.');
        }

        return $this->check('writable_paths', 'OK', 'storage/ and bootstrap/cache/ are writable.');
    }

    protected function checkScheduler(): array
    {
        $count = count(app(Schedule::class)->events());

        // Whether cron runs `schedule:run` cannot be seen from here; the count can.
        return $count === 0
            ? $this->check('scheduler', 'INFO', 'No scheduled tasks are defined. Keep `php artisan schedule:run` in cron every minute so future ones run.')
            : $this->check('scheduler', 'INFO', "{$count} scheduled task(s). `php artisan schedule:run` must run every minute from cron.");
    }

    /**
     * REL-07B: say whether anything is pruned, rather than let a command's existence imply it.
     */
    protected function checkRetention(): array
    {
        $pruner = app(RetentionPruner::class);
        $configured = [];

        foreach (array_keys(RetentionPruner::CATEGORIES) as $category) {
            try {
                if (($period = $pruner->period($category)) !== null) {
                    $configured[] = "{$category} ({$period} d)";
                }
            } catch (\InvalidArgumentException $e) {
                return $this->check('retention', 'FAIL', $e->getMessage().' mozia:prune refuses to run with it.');
            }
        }

        $scheduled = (bool) config('mozia.retention.schedule');

        return match (true) {
            $scheduled && $configured !== [] => $this->check('retention', 'OK', 'Scheduled daily: '.implode(', ', $configured).'. Requires `schedule:run` in cron.'),
            $scheduled => $this->check('retention', 'WARN', 'MOZIA_RETENTION_SCHEDULE is true but no retention period is set, so mozia:prune deletes nothing.'),
            $configured !== [] => $this->check('retention', 'INFO', 'Periods set ('.implode(', ', $configured).') but not scheduled: nothing is pruned unless `mozia:prune` is run.'),
            default => $this->check('retention', 'INFO', 'No retention policy: request logs and expired sessions and tokens are kept indefinitely. See docs/operations/RETENTION.md.'),
        };
    }

    /**
     * CLOSURE-03: a CLI token lifetime the endpoint would refuse is reported before a user hits it.
     */
    protected function checkCliTokens(): array
    {
        try {
            $days = CliTokens::ttlDays();
        } catch (\InvalidArgumentException $e) {
            return $this->check('cli_tokens', 'FAIL', $e->getMessage().' CLI login (POST /api/cli/token) answers 503 until it is fixed.');
        }

        return $this->check('cli_tokens', 'OK', "mozia-cli tokens expire {$days} day(s) after login and are revoked on password change or reset.");
    }

    protected function checkRegistration(): array
    {
        if (! config('mozia.registration.enabled')) {
            return $this->check('registration', 'OK', 'Public Dashboard registration is closed; /register answers 404.');
        }

        // Possibly deliberate (REL-05 makes it an opt-in), so it is stated, not failed.
        return $this->isProduction()
            ? $this->check('registration', 'WARN', 'Public Dashboard registration is OPEN (MOZIA_REGISTRATION_ENABLED=true): anyone who reaches /register gets an account that can create apps. Close it unless that is intended.')
            : $this->check('registration', 'INFO', 'Public Dashboard registration is open (MOZIA_REGISTRATION_ENABLED=true).');
    }

    /**
     * Dashboard accounts on reserved sample domains -- what the development seeder creates.
     * Counted, never listed: the addresses are not secret, but there is no need to print them.
     */
    protected function checkSampleAccounts(bool $databaseUp): array
    {
        if (! $databaseUp) {
            return $this->check('sample_accounts', 'INFO', 'Not checked: the database is unreachable.');
        }

        try {
            $count = User::query()
                ->where(function ($query): void {
                    foreach (['%@example.com', '%.example.com', '%@example.net', '%.example.net', '%@example.org', '%.example.org', '%.test', '%.example', '%.invalid', '%.localhost', '%@localhost'] as $pattern) {
                        $query->orWhereRaw('LOWER(email) LIKE ?', [$pattern]);
                    }
                })
                ->pluck('email')
                ->filter(static fn (string $email): bool => BootstrapAdmin::isSampleAddress($email))
                ->count();
        } catch (Throwable $e) {
            return $this->check('sample_accounts', 'WARN', 'Could not be checked. '.$this->cause($e));
        }

        if ($count === 0) {
            return $this->check('sample_accounts', 'OK', 'No Dashboard account uses a sample address.');
        }

        return $this->isProduction()
            ? $this->check('sample_accounts', 'FAIL', "{$count} Dashboard account(s) use a sample address (example.com, .test, ...), as the development seeder creates -- typically with a known password. Remove them.")
            : $this->check('sample_accounts', 'INFO', "{$count} development account(s) with sample addresses (expected outside production).");
    }

    protected function checkPush(): array
    {
        $configured = array_filter([
            config('mozia.push.fcm.server_key'),
            config('mozia.push.apns.team_id'),
            config('mozia.push.apns.key_id'),
        ]);

        // Only whether they are set, never what they are.
        return $configured !== []
            ? $this->check('push', 'WARN', 'Push credentials are set, but push delivery is not available in Core 1.0 and nothing uses them. Sending answers 501 PUSH_UNAVAILABLE.')
            : $this->check('push', 'DISABLED', 'Not included in Core 1.0. Sending answers 501 PUSH_UNAVAILABLE; device installations are still stored.');
    }

    /**
     * Functions Runtime (BETA) timeout invariant.
     *
     * An async invocation runs under three independent clocks: the function's own wall-clock budget
     * (`max_timeout_ms`, operator-tunable with no ceiling), the queue's re-reservation window
     * (`retry_after`), and the worker's own `--timeout` (a CLI flag, not config). FunctionRunner floors
     * its claim fence and the reconciler/prune windows at `reclaimFloorSeconds()` so a still-running
     * invocation is never re-claimed (no silent double execution) — that part is internal and always
     * consistent. What Core cannot enforce is the two operator-owned clocks: if `retry_after` is not
     * greater than the max execution time the queue re-dispatches a running job (thrash; the fence still
     * blocks a second execution), and if the worker `--timeout` is below it the worker is killed
     * mid-invocation so it can never succeed. This states the invariant and fails only when a running
     * deployment has `retry_after` set below the ceiling.
     */
    protected function checkFunctions(): array
    {
        if (! config('mozia.functions.available')) {
            return $this->check('functions', 'DISABLED', 'Functions Runtime is off (BETA; MOZIA_FUNCTIONS_AVAILABLE=false). No invocation runs.');
        }

        $maxExecSec = (int) ceil(max(0, (int) config('mozia.functions.max_timeout_ms', 60000)) / 1000);
        $floor = FunctionRunner::reclaimFloorSeconds();
        $connection = (string) config('queue.default');

        if ($connection === 'sync') {
            return $this->check('functions', 'WARN', "Functions Runtime is on but the queue is 'sync': async invocations run inline in the request path and a long one (up to {$maxExecSec}s) blocks it. Use a real queue connection and a worker for async functions.");
        }

        // sqs has no retry_after (it uses the queue's visibility timeout at AWS, not readable here).
        $retryAfter = config("queue.connections.{$connection}.retry_after");

        if (is_int($retryAfter) && $retryAfter <= $maxExecSec) {
            $detail = "queue '{$connection}' retry_after is {$retryAfter}s but a function may run up to {$maxExecSec}s (MOZIA_FUNCTIONS_MAX_TIMEOUT_MS). Raise retry_after and `queue:work --timeout` above {$maxExecSec}s. The claim fence ({$floor}s) prevents a second execution, but a retry_after at or below the execution time thrashes the queue and a worker --timeout below it kills the invocation mid-run so it can never succeed.";

            return $this->isProduction()
                ? $this->check('functions', 'FAIL', $detail)
                : $this->check('functions', 'WARN', $detail);
        }

        $retryText = is_int($retryAfter) ? "queue '{$connection}' retry_after {$retryAfter}s" : "queue '{$connection}' (driver visibility timeout)";

        return $this->check('functions', 'OK', "Functions Runtime is on (BETA). Max execution {$maxExecSec}s; {$retryText} and the reclaim floor {$floor}s exceed it. Ensure `queue:work --timeout` ≥ {$maxExecSec}s and that the scheduler runs for mozia:function-invoke-dispatch and mozia:function-prune-sandboxes.");
    }

    protected function checkCloudCode(bool $databaseUp): array
    {
        if (! $databaseUp) {
            return $this->check('cloud_code', 'DISABLED', 'Not included in Core 1.0. Active hooks not checked: the database is unreachable.');
        }

        try {
            $blocking = CloudHook::query()
                ->join('collections', 'collections.id', '=', 'cloud_hooks.collection_id')
                ->whereColumn('collections.app_id', 'cloud_hooks.app_id')
                ->where('cloud_hooks.active', true);
            $hooks = (clone $blocking)->count();
            $collections = (clone $blocking)->distinct()->count('cloud_hooks.collection_id');
        } catch (Throwable $e) {
            return $this->check('cloud_code', 'WARN', 'Active hooks could not be checked. '.$this->cause($e));
        }

        return $hooks === 0
            ? $this->check('cloud_code', 'DISABLED', 'Not included in Core 1.0. Functions and hooks cannot be created or run (503 CLOUD_CODE_DISABLED); no active hook blocks writes.')
            : $this->check('cloud_code', 'WARN', "{$hooks} active hook(s) refuse writes to {$collections} collection(s) with 503 CLOUD_CODE_DISABLED. Review them with `php artisan mozia:cloud-code-hooks`.");
    }

    protected function checkPayments(): array
    {
        if (! config('mozia.payments.enabled')) {
            return $this->check('payments', 'DISABLED', 'Not included in Core 1.0. The Payments plugin is not loaded; its routes do not exist.');
        }

        if (! class_exists(\Stripe\Stripe::class)) {
            return $this->check('payments', 'FAIL', 'MOZIA_PAYMENTS_ENABLED is true but stripe/stripe-php is not installed: every payment request answers 501 PAYMENTS_UNAVAILABLE.');
        }

        return $this->check('payments', 'WARN', 'The Payments plugin is enabled. It is not part of the Core 1.0 release and is not covered by its tests.');
    }

    protected function checkBilling(): array
    {
        $provider = array_key_exists('MoziaPlatform\\MoziaCloud\\MoziaCloudServiceProvider', app()->getLoadedProviders());

        if (config('billing.enabled') === true && ! $provider) {
            return $this->check('billing', 'FAIL', 'BILLING_ENABLED is true but no billing provider is installed: nothing enforces or records billing.');
        }

        return $provider
            ? $this->check('billing', 'INFO', 'Billing is provided by an installed extension, outside Core.')
            : $this->check('billing', 'DISABLED', 'Not included in Core. No billing routes exist and nothing is charged.');
    }

    protected function checkDevtools(): array
    {
        if (! config('mozia.devtools.enabled')) {
            return $this->check('devtools', 'DISABLED', 'DevTools are off; their pages and API answer 404.');
        }

        return $this->isProduction()
            ? $this->check('devtools', 'WARN', 'DevTools are enabled in production (MOZIA_DEVTOOLS_ENABLED=true): members with the devtools permissions can read request logs, record history and query plans (redacted). Turn them off unless you are debugging.')
            : $this->check('devtools', 'INFO', 'DevTools are enabled.');
    }

    protected function checkDatabase(): array
    {
        try {
            $connection = DB::connection();
            $connection->getPdo();
            $this->dialect = app(DialectResolver::class)->for($connection);
            $engine = $this->dialect->engine();

            if ($engine === Engine::Postgres) {
                return $this->postgresVersionCheck((int) DB::selectOne('SHOW server_version_num')->server_version_num);
            }

            if (! $engine->isSupported()) {
                return $this->unsupportedEngineCheck($engine);
            }

            // MySQL and MariaDB: the version row is one of the engine's own checks.
            foreach ($this->requirementRows($this->dialect) as $row) {
                if ($row['capability'] === 'database') {
                    return $row;
                }
            }

            return $this->check('database', 'FAIL', "Connected ({$engine->label()}), but its version was not checked.");
        } catch (Throwable $e) {
            // The database is not optional. Nothing works without it.
            return $this->check('database', 'FAIL', 'Cannot connect. '.$this->cause($e));
        }
    }

    /**
     * Core 1.2.0 runs on PostgreSQL, MySQL and MariaDB. Any other driver (SQLite in unit
     * tests) keeps working outside production, but no security path runs as SQL there, so
     * production refuses it.
     */
    protected function unsupportedEngineCheck(Engine $engine): array
    {
        return $this->isProduction()
            ? $this->check('database', 'FAIL', "Connected ({$engine->label()}): Core 1.2.0 does not support this database in production. Use PostgreSQL 16, MySQL 8.4 or MariaDB 10.11 / 11.4.")
            : $this->check('database', 'WARN', "Connected ({$engine->label()}). Core 1.2.0 supports PostgreSQL, MySQL and MariaDB; this database is refused in production.");
    }

    /**
     * The engine's own lines (contract 4.6), after the `database` row: session settings,
     * schema shape and capability notes from EngineRequirements, plus the security-path
     * line. Nothing when the database is down; its row already fails.
     *
     * @return array<int, array{capability: string, state: string, severity: string, detail: string}>
     */
    protected function checkEngine(): array
    {
        return $this->dialect === null ? [] : $this->engineChecks($this->dialect);
    }

    /**
     * @return array<int, array{capability: string, state: string, severity: string, detail: string}>
     */
    protected function engineChecks(SqlDialect $dialect): array
    {
        $engine = $dialect->engine();

        // The `database` row already refuses (production) or warns about this engine.
        if (! $engine->isSupported()) {
            return [];
        }

        $rows = array_values(array_filter(
            $this->requirementRows($dialect),
            static fn (array $row): bool => $row['capability'] !== 'database',
        ));

        $capabilities = $dialect->capabilities();

        // PostgreSQL's output keeps its shape: it gets this line only if it ever failed.
        if ($engine->isMySqlFamily() || ! $capabilities->securityPathsInSql()) {
            $rows[] = $this->securityPathsCheck($engine, $capabilities);
        }

        return $rows;
    }

    /**
     * Owner decision: the record read ACL, search and the A2 reference check run as SQL on
     * every engine, with no in-memory fallback. Where one has no SQL yet, Core refuses those
     * requests, so the deployment must not serve traffic: FAIL, in every environment.
     */
    protected function securityPathsCheck(Engine $engine, Capabilities $capabilities): array
    {
        $missing = array_keys(array_filter([
            'record read ACL' => ! $capabilities->sqlRecordAcl,
            'search' => ! $capabilities->sqlSearch,
            'relation reference check' => ! $capabilities->sqlRelationReferences,
        ]));

        return $missing === []
            ? $this->check('database_security_paths', 'OK', "The record read ACL, search and the relation reference check run as SQL on {$engine->label()}.")
            : $this->check('database_security_paths', 'FAIL', 'Not every security path runs as SQL on '.$engine->label().': '.implode(', ', $missing).' has no SQL translation in this build. Core refuses those requests rather than filter in PHP, so this deployment must not serve traffic.');
    }

    /**
     * EngineRequirements::checks() as rows, read once per dialect.
     *
     * @return array<int, array{capability: string, state: string, severity: string, detail: string}>
     */
    protected function requirementRows(SqlDialect $dialect): array
    {
        if ($dialect === $this->dialect && $this->requirementRows !== null) {
            return $this->requirementRows;
        }

        try {
            $rows = array_map(
                fn (RequirementCheck $c): array => $this->check($c->capability, $c->state, $c->detail),
                $dialect->requirements()->checks(),
            );
        } catch (Throwable $e) {
            $rows = [$this->check('database_requirements', 'FAIL', 'The engine requirements could not be checked. '.$this->cause($e))];
        }

        if ($dialect === $this->dialect) {
            $this->requirementRows = $rows;
        }

        return $rows;
    }

    /**
     * REL-06: the release contract names one PostgreSQL major. Older is refused; newer is
     * very likely fine but is not the release target, and says so.
     *
     * REL-11B: this is a runtime compatibility check. Whether a release has been qualified
     * on a version is decided by its release process, not by comparing version numbers, so
     * the message never claims certification. It names the server's exact version.
     */
    protected function postgresVersionCheck(int $versionNum): array
    {
        $major = intdiv($versionNum, 10000);
        $version = "PostgreSQL {$major}.".($versionNum % 10000);
        $target = self::SUPPORTED_POSTGRES_MAJOR;

        return match (true) {
            $major < $target => $this->check('database', 'FAIL', "Connected ({$version}). Core 1.0 requires PostgreSQL {$target} or newer."),
            $major > $target => $this->check('database', 'WARN', "Connected ({$version}). Newer than the Core 1.0 target, PostgreSQL {$target}; this release has not been qualified on {$major}."),
            default => $this->check('database', 'OK', "Connected ({$version}), the Core 1.0 target major. This is a runtime compatibility check, not release certification."),
        };
    }

    protected function checkCache(): array
    {
        try {
            $store = (string) config('cache.default');
            $key = 'mozia:deployment-check:'.bin2hex(random_bytes(4));
            cache()->put($key, 'ok', 10);
            $round = cache()->get($key);
            cache()->forget($key);

            return $round === 'ok'
                ? $this->check('cache', 'OK', "Store '{$store}' reads back what it writes.")
                : $this->check('cache', 'FAIL', "Store '{$store}' did not return what was written.");
        } catch (Throwable $e) {
            return $this->check('cache', 'FAIL', 'Cache unusable. '.$this->cause($e));
        }
    }

    protected function checkQueue(): array
    {
        $connection = (string) config('queue.default');

        if ($connection === 'sync') {
            // Legitimate on shared hosting, and worth stating: realtime fan-out and
            // post-write hooks then run inside the request that triggered them.
            return $this->check('queue', 'DEGRADED', "Connection 'sync': jobs run inline, in the request. No worker needed, slower writes.");
        }

        try {
            Queue::connection()->size();

            return $this->check('queue', 'OK', "Connection '{$connection}' is reachable. A worker must be running for queued work to happen.");
        } catch (Throwable $e) {
            return $this->check('queue', 'FAIL', "Connection '{$connection}' is unreachable. ".$this->cause($e));
        }
    }

    protected function checkStorage(): array
    {
        $disk = (string) config('filesystems.default');

        try {
            $path = 'deployment-check/'.bin2hex(random_bytes(6)).'.txt';
            Storage::disk($disk)->put($path, 'ok');
            $round = Storage::disk($disk)->get($path);
            Storage::disk($disk)->delete($path);

            return $round === 'ok'
                ? $this->check('storage', 'OK', "Disk '{$disk}' accepted a write and returned it.")
                : $this->check('storage', 'FAIL', "Disk '{$disk}' did not return what was written.");
        } catch (Throwable $e) {
            return $this->check('storage', 'FAIL', "Disk '{$disk}' is unusable. ".$this->cause($e));
        }
    }

    protected function checkRealtime(RealtimeAvailability $realtime): array
    {
        $reason = $realtime->unavailableReason();

        if ($reason === null) {
            return $this->check('realtime', 'OK', 'A broadcast transport is configured. A WebSocket server must be running and reachable by clients.');
        }

        // Claimed but undeliverable is the one that fails the command: the operator
        // believes it works and every client receives silence.
        if ($realtime->isExplicitlyEnabled()) {
            return $this->check('realtime', 'FAIL', 'MOZIA_REALTIME_ENABLED is true but '.lcfirst($reason));
        }

        return $this->check('realtime', 'UNAVAILABLE', $reason.' Subscriptions are refused with 503 REALTIME_UNAVAILABLE.');
    }
}
