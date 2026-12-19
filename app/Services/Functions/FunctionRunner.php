<?php

namespace App\Services\Functions;

use App\Enums\FunctionInvocationStatus;
use App\Models\FunctionInvocation;
use App\Models\MoziaFunction;
use App\Services\Functions\Isolation\ExecutionResult;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Claim-fenced execution + recording of one function_invocation (Core 1.6.0), mirroring the lifecycle
 * delivery worker. Carries only the invocation id; atomically claims the row with a per-run fence token
 * (stale-guard enables abandoned-job recovery), runs it through the FunctionInvoker (out-of-process),
 * then records a bounded, secret-redacted result under the same fence so a superseded worker can never
 * clobber a newer one. At-least-once: a crash between claim and record is recovered by the reconciler;
 * duplicate execution is possible and documented.
 */
final class FunctionRunner
{
    private const STALE_SECONDS = 300;

    public function __construct(
        private readonly FunctionInvoker $invoker,
        private readonly Config $config,
    ) {}

    /**
     * The floor, in seconds, for any "this in-flight claim is abandoned" window — the reconciler
     * stale window, THIS claim's stale window, and the sandbox prune grace. It must always exceed the
     * longest possible execution, or a still-running invocation gets re-claimed (silent DOUBLE run of
     * non-idempotent code) and its live sandbox container gets `docker rm -f`'d mid-run. `max_timeout_ms`
     * is operator-tunable with no hard ceiling, so the windows DERIVE a safe floor from it (+60s for
     * sandbox startup/teardown + queue latency) rather than trusting three independently-set constants.
     * At the default 60s timeout this returns 120s, so the shipped windows (120/300) are unchanged.
     */
    public static function reclaimFloorSeconds(?Config $config = null): int
    {
        $maxTimeoutMs = (int) ($config
            ? $config->get('mozia.functions.max_timeout_ms', 60000)
            : config('mozia.functions.max_timeout_ms', 60000));

        return (int) ceil(max(0, $maxTimeoutMs) / 1000) + 60;
    }

    private function staleSeconds(): int
    {
        return max(self::STALE_SECONDS, self::reclaimFloorSeconds($this->config));
    }

    public function run(int $invocationId): void
    {
        $token = 'fn:'.gethostname().':'.getmypid().':'.Str::uuid();
        $now = Carbon::now();

        $claimed = FunctionInvocation::query()
            ->whereKey($invocationId)
            ->whereIn('status', [
                FunctionInvocationStatus::Queued->value,
                FunctionInvocationStatus::Processing->value,
            ])
            ->where(function ($q) use ($now): void {
                $q->where('status', '!=', FunctionInvocationStatus::Processing->value)
                    ->orWhereNull('claimed_at')
                    ->orWhere('claimed_at', '<=', $now->copy()->subSeconds($this->staleSeconds()));
            })
            ->update([
                'status' => FunctionInvocationStatus::Processing->value,
                'attempts' => DB::raw('attempts + 1'),
                'claimed_at' => $now,
                'claimed_by' => $token,
                'started_at' => DB::raw('COALESCE(started_at, '.$this->nowExpr().')'),
            ]);

        if ($claimed === 0) {
            return; // someone else owns it, or it is already terminal
        }

        $invocation = FunctionInvocation::query()->find($invocationId);
        if ($invocation === null) {
            return;
        }

        // Persistent attempt limit across worker crashes. The claim above incremented `attempts`. If it
        // now EXCEEDS the budget, earlier attempts were abandoned — a worker killed between claim and
        // the fenced record write (queue:work --timeout SIGALRM, OOM, SIGKILL) — and the reconciler kept
        // re-dispatching the stale Processing row. Terminalize under our own fence instead of executing
        // again, so an invocation that reliably kills its worker cannot be re-dispatched without bound.
        // The outcome of the abandoned attempt(s) is UNKNOWN: the sandbox may already have run and
        // produced broker side effects (at-least-once; duplicate execution is possible and documented),
        // so this is recorded as RETRY_EXHAUSTED, distinct from a confirmed clean failure — never as
        // exactly-once or duplicate-free. Only the fence holder terminalizes; the reconciler never does,
        // so a still-active (non-stale) attempt is untouched.
        $maxAttempts = max(1, (int) $this->config->get('mozia.functions.max_attempts', 3));
        if ((int) $invocation->attempts > $maxAttempts) {
            $this->finish($invocationId, $token, FunctionInvocationStatus::Failed, null,
                'RETRY_EXHAUSTED', 'retry budget exhausted after abandoned attempt(s); outcome unknown', '', null, 0);

            return;
        }

        $function = MoziaFunction::query()->find($invocation->function_id);
        if ($function === null || ! $function->active) {
            $this->finish($invocationId, $token, FunctionInvocationStatus::Rejected, null,
                'FUNCTION_INACTIVE', 'the function is inactive or removed', '', null, 0);

            return;
        }

        $maxDepth = (int) $this->config->get('mozia.functions.max_depth', 3);
        if ((int) $invocation->depth >= $maxDepth) {
            $this->finish($invocationId, $token, FunctionInvocationStatus::Rejected, null,
                'FUNCTIONS_MAX_DEPTH', 'recursion depth limit reached', '', null, 0);

            return;
        }

        $revision = $function->activeRevision()->first();
        if ($revision === null) {
            $this->finish($invocationId, $token, FunctionInvocationStatus::Rejected, null,
                'NO_ACTIVE_REVISION', 'the function has no active revision', '', null, 0);

            return;
        }

        $result = $this->invoker->execute($function, $revision, $invocation);
        $this->record($invocation, $token, $function, $result);
    }

    private function record(FunctionInvocation $invocation, string $token, MoziaFunction $function, ExecutionResult $result): void
    {
        // Retry ONLY a transient isolation fault, bounded by max_attempts (floored at 1 so an empty
        // operator override cannot disable execution — mirrors the claim-time guard above).
        $maxAttempts = max(1, (int) $this->config->get('mozia.functions.max_attempts', 3));
        if ($result->isRetryable() && (int) $invocation->attempts < $maxAttempts) {
            $delay = $this->backoffSeconds((int) $invocation->attempts);
            $this->fencedUpdate($invocation->id, $token, [
                'status' => FunctionInvocationStatus::Queued->value,
                'next_attempt_at' => Carbon::now()->addSeconds($delay),
                'claimed_at' => null,
                'claimed_by' => null,
                'error_code' => $result->errorCode,
                'error_message' => $this->redact($result->errorMessage, $function),
            ]);

            return;
        }

        $status = match ($result->status) {
            ExecutionResult::SUCCEEDED => FunctionInvocationStatus::Succeeded,
            ExecutionResult::TIMEOUT => FunctionInvocationStatus::Timeout,
            ExecutionResult::OOM => FunctionInvocationStatus::Oom,
            ExecutionResult::REJECTED => FunctionInvocationStatus::Rejected,
            default => FunctionInvocationStatus::Failed,
        };

        $resultJson = null;
        if ($status === FunctionInvocationStatus::Succeeded) {
            $encoded = json_encode($result->result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $cap = (int) $this->config->get('mozia.functions.max_output_bytes', 262144);
            $resultJson = is_string($encoded) && strlen($encoded) > $cap ? substr($encoded, 0, $cap) : ($encoded ?: null);
        }

        $this->finish(
            $invocation->id, $token, $status, $result->exitCode,
            $result->errorCode, $this->redact($result->errorMessage, $function),
            $this->redact($result->logs, $function), $resultJson, $result->durationMs,
            $result->truncated,
        );
    }

    private function finish(int $id, string $token, FunctionInvocationStatus $status, ?int $exit, ?string $errorCode, ?string $errorMessage, string $logs, ?string $resultJson, int $durationMs, bool $truncated = false): void
    {
        $this->fencedUpdate($id, $token, [
            'status' => $status->value,
            'finished_at' => Carbon::now(),
            'duration_ms' => $durationMs,
            'exit_code' => $exit,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'logs' => $this->boundLog($logs),
            'result' => $resultJson,
            'truncated' => $truncated,
            'next_attempt_at' => null,
            'claimed_at' => null,
            'claimed_by' => null,
        ]);
    }

    private function fencedUpdate(int $id, string $token, array $attrs): void
    {
        FunctionInvocation::query()->whereKey($id)->where('claimed_by', $token)->update($attrs);
    }

    /** Replace any secret VALUE that leaked into text with a marker (secrets never belong in output). */
    private function redact(?string $text, MoziaFunction $function): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        foreach ($function->secrets()->get() as $secret) {
            $value = is_string($secret->value) ? $secret->value : null;
            if (is_string($value) && strlen($value) >= 4) {
                $text = str_replace($value, '[REDACTED:'.$secret->name.']', $text);
            }
        }

        return $text;
    }

    private function boundLog(string $logs): string
    {
        $cap = (int) $this->config->get('mozia.functions.max_log_bytes', 65536);

        return strlen($logs) > $cap ? substr($logs, 0, $cap)."\n…[truncated]" : $logs;
    }

    private function backoffSeconds(int $attempt): int
    {
        $base = (int) $this->config->get('mozia.functions.base_backoff', 10);
        $max = (int) $this->config->get('mozia.functions.max_backoff', 600);

        return (int) min($max, $base * (2 ** max(0, $attempt))) + random_int(0, max(1, (int) ($base / 2)));
    }

    private function nowExpr(): string
    {
        return "'".Carbon::now()->toDateTimeString()."'";
    }
}
