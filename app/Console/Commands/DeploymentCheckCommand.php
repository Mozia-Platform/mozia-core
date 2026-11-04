<?php

namespace App\Console\Commands;

use App\Support\Realtime\RealtimeAvailability;
use Illuminate\Console\Command;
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
 */
class DeploymentCheckCommand extends Command
{
    protected $signature = 'mozia:deployment-check
                            {--json : Machine-readable output}';

    protected $description = 'Report which Mozia capabilities this deployment can serve, and fail if a claimed one cannot';

    protected bool $verbose = false;

    public function handle(RealtimeAvailability $realtime): int
    {
        // CI logs are public and this command runs precisely when something failed.
        // A driver exception carries internal hostnames, private addresses, database
        // usernames and, from the AWS SDK, the access key id -- so the raw message is
        // behind -v and the default says only what kind of failure it was.
        $this->verbose = $this->output->isVerbose();

        $checks = [
            $this->checkDatabase(),
            $this->checkCache(),
            $this->checkQueue(),
            $this->checkStorage(),
            $this->checkRealtime($realtime),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($checks, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(
                ['Capability', 'State', 'Detail'],
                array_map(static fn (array $c): array => [$c['capability'], $c['state'], $c['detail']], $checks),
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
     * @return array{capability: string, state: string, detail: string}
     */
    protected function check(string $capability, string $state, string $detail): array
    {
        return ['capability' => $capability, 'state' => $state, 'detail' => $detail];
    }

    protected function checkDatabase(): array
    {
        try {
            DB::connection()->getPdo();
            $driver = DB::connection()->getDriverName();

            // PostgreSQL is the engine every suite runs against; anything else is
            // unverified rather than forbidden, and should say so.
            $state = $driver === 'pgsql' ? 'OK' : 'WARN';
            $detail = $driver === 'pgsql'
                ? 'Connected (pgsql, the verified engine).'
                : "Connected ({$driver}). Only pgsql is covered by the test suites.";

            return $this->check('database', $state, $detail);
        } catch (Throwable $e) {
            // The database is not optional. Nothing works without it.
            return $this->check('database', 'FAIL', 'Cannot connect. '.$this->cause($e));
        }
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
