<?php

namespace App\Services\Functions\Isolation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs a function as a Deno subprocess with the capability model set to DEFAULT-DENY
 * (--deny-net/read/write/env/run/ffi/sys, --no-prompt), selectively granting only --allow-net=<host>
 * when the function declares scoped Core access. Memory is bounded via the V8 old-space flag, wall-clock
 * via a hard process timeout (SIGKILL), and output via an incremental byte cap. The input envelope
 * (including secrets) is fed on STDIN so it never reaches argv or the process environment.
 *
 * `isHostileCodeSafe()` is FALSE: a subprocess is not a kernel-isolation boundary. This provider is for
 * LOCAL qualification and for operators running TRUSTED function authors; the fail-closed gate refuses
 * it for untrusted/hostile code unless the operator sets two explicit opt-ins.
 */
final class DenoSubprocessProvider implements IsolationProvider
{
    public function __construct(
        private readonly string $denoBinary,
        private readonly string $bootstrapPath,
    ) {}

    public function name(): string
    {
        return 'deno-subprocess';
    }

    public function isHostileCodeSafe(): bool
    {
        return false;
    }

    public function healthCheck(): ProviderHealth
    {
        try {
            $p = new Process([$this->denoBinary, '--version']);
            $p->setTimeout(10);
            $p->run();
            if (! $p->isSuccessful()) {
                return ProviderHealth::unavailable('deno binary not runnable: '.trim($p->getErrorOutput()));
            }
            if (! is_file($this->bootstrapPath)) {
                return ProviderHealth::unavailable('bootstrap asset missing: '.$this->bootstrapPath);
            }

            return ProviderHealth::ok('deno '.trim(explode("\n", $p->getOutput())[0] ?? ''));
        } catch (Throwable $e) {
            return ProviderHealth::unavailable('deno health check failed: '.$e->getMessage());
        }
    }

    public function execute(ExecutionRequest $request): ExecutionResult
    {
        $started = microtime(true);

        // Stage the immutable bootstrap next to the (already-written) entrypoint.
        $bootstrap = $request->artifactDir.'/_mozia_bootstrap.js';
        if (! @copy($this->bootstrapPath, $bootstrap)) {
            return $this->isolationError('could not stage bootstrap', $started);
        }

        $cmd = $this->buildCommand($request);

        $envelope = json_encode([
            'input' => $request->input,
            'env' => $request->env,
            'secrets' => $request->secrets,
            'context' => [
                'correlationId' => $request->correlationId,
                'depth' => $request->depth,
                'mozia' => $request->moziaToken !== null
                    ? ['token' => $request->moziaToken, 'apiBase' => $request->env['MOZIA_API_BASE'] ?? null]
                    : null,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $process = new Process($cmd, $request->artifactDir, $this->sanitizedProcessEnv(), $envelope);
        // Hard wall-clock ceiling; add a small grace over the function's own budget.
        $process->setTimeout(max(1.0, ($request->limits->timeoutMs / 1000) + 1.0));

        $cap = max(1024, $request->limits->maxOutputBytes);
        $stdout = '';
        $stderr = '';
        $truncated = false;

        try {
            $process->run(function (string $type, string $buffer) use (&$stdout, &$stderr, &$truncated, $cap, $process): void {
                if ($type === Process::OUT) {
                    $stdout .= $buffer;
                } else {
                    $stderr .= $buffer;
                }
                if (strlen($stdout) + strlen($stderr) > $cap) {
                    $truncated = true;
                    $process->stop(0); // SIGKILL — do not let a function flood output
                }
            });
        } catch (ProcessTimedOutException) {
            return new ExecutionResult(
                status: ExecutionResult::TIMEOUT,
                exitCode: null,
                result: null,
                logs: $this->boundLogs($stderr.$stdout, $cap),
                durationMs: $this->ms($started),
                truncated: $truncated,
                errorCode: 'FUNCTION_TIMEOUT',
                errorMessage: 'execution exceeded '.$request->limits->timeoutMs.'ms',
            );
        } catch (Throwable $e) {
            return $this->isolationError('process error: '.$e->getMessage(), $started);
        }

        return $this->interpret($process, $stdout, $stderr, $truncated, $started, $request);
    }

    /** @return array<int, string> */
    private function buildCommand(ExecutionRequest $request): array
    {
        $cmd = [
            $this->denoBinary, 'run',
            '--no-prompt',
            '--deny-read', '--deny-write', '--deny-env', '--deny-run', '--deny-ffi', '--deny-sys',
        ];

        if ($request->net->denyAll && $request->net->allowHosts === []) {
            $cmd[] = '--deny-net';
        } else {
            $hosts = array_values(array_filter($request->net->allowHosts));
            $cmd[] = $hosts === [] ? '--deny-net' : '--allow-net='.implode(',', $hosts);
        }

        // Bound the V8 heap; an over-allocation crashes the isolate (detected as OOM below).
        $cmd[] = '--v8-flags=--max-old-space-size='.max(16, $request->limits->memoryMb);

        $cmd[] = '_mozia_bootstrap.js';
        $cmd[] = basename($request->entrypoint);

        return $cmd;
    }

    /** A minimal, scrubbed environment — the function gets env/secrets via the stdin envelope, not here. */
    private function sanitizedProcessEnv(): array
    {
        // Deno needs a HOME/TMPDIR for its own cache dirs; keep PATH for the binary. Nothing app-sensitive.
        return [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'HOME' => sys_get_temp_dir(),
            'TMPDIR' => sys_get_temp_dir(),
            'NO_COLOR' => '1',
            'DENO_NO_UPDATE_CHECK' => '1',
        ];
    }

    private function interpret(Process $process, string $stdout, string $stderr, bool $truncated, float $started, ExecutionRequest $request): ExecutionResult
    {
        return (new DenoResultParser)->interpret(
            $process->getExitCode(), $stdout, $stderr, $truncated, $this->ms($started),
            $request->limits->memoryMb, $request->limits->maxOutputBytes,
        );
    }

    private function boundLogs(string $logs, int $cap): string
    {
        $logs = trim($logs);
        $max = max(1024, $cap);

        return strlen($logs) > $max ? substr($logs, 0, $max)."\n…[truncated]" : $logs;
    }

    private function isolationError(string $message, float $started): ExecutionResult
    {
        return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, null, null, '', $this->ms($started),
            false, 'ISOLATION_ERROR', $message);
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
