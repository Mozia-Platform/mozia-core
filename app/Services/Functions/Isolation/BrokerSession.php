<?php

namespace App\Services\Functions\Isolation;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * Host side of the sandbox's bidirectional stdio protocol (Core 1.6.0). It drives an already-configured
 * (but not yet started) Process whose child reads one JSON envelope line on STDIN and then speaks a
 * line-delimited protocol:
 *
 *   child -> host (STDOUT):  <RPC>{"id":n,"op":"records.get","args":{...}}        a broker call
 *   host  -> child (STDIN):  <RPC>{"id":n,"ok":true,"data":...}                   its reply
 *   child -> host (STDOUT):  <RESULT>{"ok":true,"result":...}                     the final frame
 *   child -> host (STDERR):  anything                                             logs
 *
 * This is the ONLY function->Core channel: it works identically under the Deno subprocess (--deny-net)
 * and under gVisor (--network none, no bind mount), so a function never needs raw network to reach
 * Core. The broker callable performs each op IN-PROCESS under the function's scoped capabilities; it is
 * optional (null = the function has no Core access, and every call is answered with an error).
 *
 * The loop enforces the same guarantees the one-shot providers had: a hard wall-clock timeout (the
 * caller sets it on the Process and we surface ProcessTimedOutException), and a byte cap on captured
 * output (logs + any non-protocol stdout) — protocol frames themselves never count toward the cap.
 */
final class BrokerSession
{
    /** Child->host and host->child control frames. Distinct from the result sentinel. */
    public const RPC = "\x02MZFN_RPC\x02";

    public const RESULT = "\x01MOZIA_RESULT\x01";

    private const POLL_US = 1500;

    /**
     * Run the session to completion (or timeout). Lets ProcessTimedOutException propagate so the
     * provider can map it to a TIMEOUT result exactly as before.
     *
     * @param  (callable(string $op, array<string,mixed> $args): array{ok:bool,data?:mixed,error?:array<string,mixed>})|null  $broker
     * @return array{exit:?int, frame:?array<string,mixed>, logs:string, truncated:bool}
     */
    public function run(Process $process, InputStream $input, string $envelope, ?callable $broker, int $maxOutputBytes): array
    {
        $cap = max(1024, $maxOutputBytes);
        // Per-invocation broker budgets: bound how much DB/worker load and I/O one invocation can drive.
        $budget = (int) config('mozia.functions.max_broker_calls', 200);
        $byteBudget = (int) config('mozia.functions.max_broker_bytes', 4194304);
        $calls = 0;
        $brokerBytes = 0;

        $process->start();
        $input->write($envelope."\n");

        $outBuf = '';          // unparsed stdout (line assembly)
        $logs = '';            // stderr + any non-protocol stdout, bounded by $cap
        $frame = null;         // the decoded RESULT frame
        $truncated = false;
        $done = false;

        while ($process->isRunning() && ! $done) {
            $process->checkTimeout(); // throws ProcessTimedOutException on expiry

            $outBuf .= $process->getIncrementalOutput();
            $err = $process->getIncrementalErrorOutput();
            if ($err !== '') {
                $logs = $this->appendBounded($logs, $err, $cap, $truncated);
            }

            while (($nl = strpos($outBuf, "\n")) !== false) {
                $line = substr($outBuf, 0, $nl);
                $outBuf = substr($outBuf, $nl + 1);
                if ($line === '') {
                    continue;
                }
                if (str_starts_with($line, self::RPC)) {
                    if (++$calls > $budget || $brokerBytes >= $byteBudget) {
                        $this->denyRpc($line, $input, 'FUNCTIONS_BROKER_BUDGET', 'broker call/byte budget exceeded for this invocation');

                        continue;
                    }
                    $brokerBytes += $this->handleRpc($line, $broker, $input);

                    continue;
                }
                if (str_starts_with($line, self::RESULT)) {
                    $decoded = json_decode(substr($line, strlen(self::RESULT)), true);
                    $frame = is_array($decoded) ? $decoded : null;
                    $done = true;
                    break;
                }
                // Non-protocol stdout line = logs.
                $logs = $this->appendBounded($logs, $line."\n", $cap, $truncated);
            }

            // Guard a flood with no newline (a single unbounded stdout line).
            if (strlen($outBuf) > $cap) {
                $truncated = true;
                $logs = $this->appendBounded($logs, substr($outBuf, 0, $cap), $cap, $truncated);
                $outBuf = '';
                $process->stop(0);
                break;
            }

            if ($truncated && $logs !== '' && strlen($logs) >= $cap) {
                // Output cap hit; stop flooding.
                $process->stop(0);
                break;
            }

            if (! $done) {
                usleep(self::POLL_US);
            }
        }

        // Signal EOF to the child and reap. Drain any remaining buffered output.
        try {
            $input->close();
        } catch (\Throwable) {
            /* already closed */
        }
        try {
            $process->wait();
        } catch (\Throwable) {
            /* timeout/kill already handled or process gone */
        }

        $tailOut = $process->getIncrementalOutput();
        if ($tailOut !== '') {
            $outBuf .= $tailOut;
            // Pull a trailing result frame if the child framed it right before exit.
            if ($frame === null) {
                [$frame, $residual] = $this->extractTrailingFrame($outBuf);
                if ($residual !== '') {
                    $logs = $this->appendBounded($logs, $residual, $cap, $truncated);
                }
            } else {
                $logs = $this->appendBounded($logs, $this->stripProtocol($outBuf), $cap, $truncated);
            }
        }
        $tailErr = $process->getIncrementalErrorOutput();
        if ($tailErr !== '') {
            $logs = $this->appendBounded($logs, $tailErr, $cap, $truncated);
        }

        return [
            'exit' => $process->getExitCode(),
            'frame' => $frame,
            'logs' => $logs,
            'truncated' => $truncated,
        ];
    }

    /**
     * @param  (callable(string, array<string,mixed>): array{ok:bool,data?:mixed,error?:array<string,mixed>})|null  $broker
     */
    /** @return int bytes of the response payload written back (for the cumulative byte budget) */
    private function handleRpc(string $line, ?callable $broker, InputStream $input): int
    {
        $msg = json_decode(substr($line, strlen(self::RPC)), true);
        if (! is_array($msg) || ! isset($msg['id'])) {
            return 0;
        }
        $id = $msg['id'];
        $op = is_string($msg['op'] ?? null) ? $msg['op'] : '';
        $args = is_array($msg['args'] ?? null) ? $msg['args'] : [];

        if ($broker === null) {
            $resp = ['id' => $id, 'ok' => false, 'error' => ['code' => 'FUNCTIONS_CORE_ACCESS_DISABLED', 'message' => 'this function is not granted Core access']];
        } else {
            try {
                $res = $broker($op, $args);
                $resp = ['id' => $id] + (is_array($res) ? $res : ['ok' => false, 'error' => ['code' => 'BROKER_ERROR', 'message' => 'invalid broker result']]);
            } catch (\Throwable $e) {
                $resp = ['id' => $id, 'ok' => false, 'error' => ['code' => 'BROKER_ERROR', 'message' => 'broker op failed']];
            }
        }

        $payload = self::RPC.json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        try {
            $input->write($payload);
        } catch (\Throwable) {
            /* child gone */
        }

        return strlen($payload);
    }

    /** Answer an over-budget RPC with a terminal error without invoking the broker. */
    private function denyRpc(string $line, InputStream $input, string $code, string $message): void
    {
        $msg = json_decode(substr($line, strlen(self::RPC)), true);
        $id = is_array($msg) ? ($msg['id'] ?? null) : null;
        if ($id === null) {
            return;
        }
        try {
            $input->write(self::RPC.json_encode([
                'id' => $id, 'ok' => false, 'error' => ['code' => $code, 'message' => $message],
            ], JSON_UNESCAPED_SLASHES)."\n");
        } catch (\Throwable) {
            /* child gone */
        }
    }

    private function appendBounded(string $acc, string $add, int $cap, bool &$truncated): string
    {
        if (strlen($acc) >= $cap) {
            $truncated = true;

            return $acc;
        }
        $room = $cap - strlen($acc);
        if (strlen($add) > $room) {
            $truncated = true;

            return $acc.substr($add, 0, $room);
        }

        return $acc.$add;
    }

    /** @return array{0: ?array<string,mixed>, 1: string} */
    private function extractTrailingFrame(string $buf): array
    {
        $pos = strrpos($buf, self::RESULT);
        if ($pos === false) {
            return [null, $this->stripProtocol($buf)];
        }
        $start = $pos + strlen(self::RESULT);
        $end = strpos($buf, "\n", $start);
        $json = $end === false ? substr($buf, $start) : substr($buf, $start, $end - $start);
        $decoded = json_decode(trim($json), true);
        $residual = substr($buf, 0, $pos).($end === false ? '' : substr($buf, $end + 1));

        return [is_array($decoded) ? $decoded : null, $this->stripProtocol($residual)];
    }

    /** Drop any leftover RPC protocol lines from a buffer that is about to be treated as logs. */
    private function stripProtocol(string $buf): string
    {
        if (! str_contains($buf, self::RPC)) {
            return $buf;
        }
        $kept = [];
        foreach (explode("\n", $buf) as $l) {
            if (! str_starts_with($l, self::RPC)) {
                $kept[] = $l;
            }
        }

        return implode("\n", $kept);
    }
}
