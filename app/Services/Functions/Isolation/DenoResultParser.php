<?php

namespace App\Services\Functions\Isolation;

/**
 * Shared interpretation of a Deno sandbox run (used by both the subprocess and gVisor providers): pull
 * the sentinel-framed result off stdout, classify OOM vs runtime fault vs function error, and bound the
 * logs. Pure/deterministic so it can be unit-qualified without a real sandbox.
 */
final class DenoResultParser
{
    public const SENTINEL = "\x01MOZIA_RESULT\x01";

    public function interpret(?int $exit, string $stdout, string $stderr, bool $truncated, int $durationMs, int $memoryMb, int $cap): ExecutionResult
    {
        [$frame, $residual] = $this->extractFrame($stdout);

        return $this->interpretFramed($exit, $frame, $residual.$stderr, $truncated, $durationMs, $memoryMb, $cap);
    }

    /**
     * Classify a run whose RESULT frame (if any) and combined logs were already separated by the
     * BrokerSession (Core 1.6.0 bidirectional transport). `$logs` is the full log text; OOM detection
     * runs against it when no frame was produced.
     *
     * @param  array<string,mixed>|null  $frame
     */
    public function interpretFramed(?int $exit, ?array $frame, string $logs, bool $truncated, int $durationMs, int $memoryMb, int $cap): ExecutionResult
    {
        $logs = $this->boundLogs($logs, $cap);

        if ($frame === null && $this->looksLikeOom($logs)) {
            return new ExecutionResult(ExecutionResult::OOM, $exit, null, $logs, $durationMs, $truncated,
                'FUNCTION_OOM', 'exceeded memory limit of '.$memoryMb.'MB');
        }

        if ($frame === null) {
            if ($exit !== null && $exit !== 0) {
                return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, $exit, null, $logs, $durationMs,
                    $truncated, 'RUNTIME_ERROR', 'sandbox produced no result (exit '.$exit.')');
            }

            return new ExecutionResult(ExecutionResult::FAILED, $exit, null, $logs, $durationMs, $truncated,
                'NO_RESULT', 'function returned no framed result');
        }

        if (($frame['ok'] ?? false) === true) {
            return new ExecutionResult(ExecutionResult::SUCCEEDED, $exit, $frame['result'] ?? null, $logs,
                $durationMs, $truncated);
        }

        $err = is_array($frame['error'] ?? null) ? $frame['error'] : [];

        return new ExecutionResult(ExecutionResult::FAILED, $exit, null, $logs, $durationMs, $truncated,
            is_string($err['code'] ?? null) ? $err['code'] : 'FUNCTION_ERROR',
            is_string($err['message'] ?? null) ? $err['message'] : 'function failed');
    }

    /** @return array{0: ?array<string,mixed>, 1: string} [decodedFrame|null, stdoutWithoutFrame] */
    public function extractFrame(string $stdout): array
    {
        $pos = strrpos($stdout, self::SENTINEL);
        if ($pos === false) {
            return [null, $stdout];
        }
        $jsonStart = $pos + strlen(self::SENTINEL);
        $end = strpos($stdout, "\n", $jsonStart);
        $json = $end === false ? substr($stdout, $jsonStart) : substr($stdout, $jsonStart, $end - $jsonStart);
        $decoded = json_decode(trim($json), true);
        $residual = substr($stdout, 0, $pos).($end === false ? '' : substr($stdout, $end + 1));

        return [is_array($decoded) ? $decoded : null, $residual];
    }

    public function looksLikeOom(string $stderr): bool
    {
        return str_contains($stderr, 'heap out of memory')
            || str_contains($stderr, 'Allocation failed')
            || str_contains($stderr, 'JavaScript heap out of memory');
    }

    public function boundLogs(string $logs, int $cap): string
    {
        $logs = trim($logs);
        $max = max(1024, $cap);

        return strlen($logs) > $max ? substr($logs, 0, $max)."\n…[truncated]" : $logs;
    }
}
