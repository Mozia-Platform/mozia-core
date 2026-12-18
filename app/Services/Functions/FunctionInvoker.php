<?php

namespace App\Services\Functions;

use App\Models\FunctionInvocation;
use App\Models\FunctionRevision;
use App\Models\MoziaFunction;
use App\Services\Functions\Broker\FunctionCoreBroker;
use App\Services\Functions\Isolation\ExecutionLimits;
use App\Services\Functions\Isolation\ExecutionRequest;
use App\Services\Functions\Isolation\ExecutionResult;
use App\Services\Functions\Isolation\FunctionIsolationGate;
use App\Services\Functions\Isolation\NetworkPolicy;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orchestrates ONE execution (Core 1.6.0): consult the fail-closed isolation gate, stage the immutable
 * artifact in an ephemeral directory, resolve the (decrypted) env + secrets, mint a short-lived scoped
 * Mozia token when the function opts into Core access, run through the provider under the function's
 * limits, and always tear the staging directory down. It performs NO database writes to the invocation
 * row — the caller (FunctionRunner) records the result under its claim fence. Core never runs code here;
 * it only drives a provider.
 */
final class FunctionInvoker
{
    public function __construct(
        private readonly FunctionIsolationGate $gate,
        private readonly ScopedMoziaTokenMinter $tokens,
        private readonly FunctionCoreBroker $broker,
        private readonly Config $config,
    ) {}

    public function execute(MoziaFunction $function, FunctionRevision $revision, FunctionInvocation $invocation): ExecutionResult
    {
        $decision = $this->gate->decide();
        if (! $decision->allowed) {
            return new ExecutionResult(ExecutionResult::REJECTED, null, null, '', 0, false,
                $decision->reasonCode, $decision->reason);
        }

        $dir = $this->makeStagingDir();
        if ($dir === null) {
            return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, null, null, '', 0, false,
                'STAGING_ERROR', 'could not create a staging directory');
        }

        try {
            $entrypoint = basename($revision->entrypoint ?: 'main.js');
            if (@file_put_contents($dir.'/'.$entrypoint, (string) $revision->source) === false) {
                return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, null, null, '', 0, false,
                    'STAGING_ERROR', 'could not write the function artifact');
            }

            $limits = new ExecutionLimits(
                timeoutMs: $this->clampTimeout((int) $function->timeout_ms),
                memoryMb: $this->clampMemory((int) $function->memory_mb),
                maxOutputBytes: (int) $this->config->get('mozia.functions.max_output_bytes', 262144),
                pids: 64,
            );

            [$net, $env, $token, $broker] = $this->buildAccess($function, $invocation);

            $request = new ExecutionRequest(
                artifactDir: $dir,
                entrypoint: $entrypoint,
                input: $this->decodeInput($invocation),
                env: $env,
                secrets: $this->resolveSecrets($function),
                limits: $limits,
                net: $net,
                moziaToken: $token,
                correlationId: (string) $invocation->correlation_id,
                depth: (int) $invocation->depth,
                broker: $broker,
            );

            return $decision->provider->execute($request);
        } catch (Throwable $e) {
            Log::error('functions: invoker fault', ['function_id' => $function->id, 'error' => $e->getMessage()]);

            return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, null, null, '', 0, false,
                'INVOKER_ERROR', 'internal error preparing the execution');
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * Resolve the function's non-secret env plus, when it opts into scoped Core access, the in-process
     * broker that gives it record read/write for its own app. Core access travels over the stdio broker,
     * NOT the network: the sandbox stays default-deny on the network under every provider (contract §7;
     * `allow_net=true` is the 1.6.0 opt-in for scoped Core access, not raw internet egress). A short-lived
     * scoped token is still minted and threaded for audit/redaction, but the broker is the channel.
     *
     * @return array{0: NetworkPolicy, 1: array<string,string>, 2: ?string, 3: ?callable}
     */
    private function buildAccess(MoziaFunction $function, FunctionInvocation $invocation): array
    {
        $env = [];
        foreach ((array) ($function->env ?? []) as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $env[$k] = (string) $v;
            }
        }

        if (! $function->allow_net) {
            return [NetworkPolicy::denyAll(), $env, null, null];
        }

        $token = $this->tokens->mint($function, $invocation);
        // The broker derives its execution identity (caller-scoped vs service-scoped) from the function
        // config + the recorded caller; it returns null when there is no identity to act as.
        $broker = $this->broker->for($function, $invocation);

        // Network stays fully denied; the function reaches Core only through the broker.
        return [NetworkPolicy::denyAll(), $env, $token, $broker];
    }

    /** @return array<string, string> */
    private function resolveSecrets(MoziaFunction $function): array
    {
        $secrets = [];
        foreach ($function->secrets()->get() as $secret) {
            $value = $secret->value; // decrypted by the 'encrypted' cast, in-worker only
            if (is_string($value) && $value !== '') {
                $secrets[$secret->name] = $value;
            }
        }

        return $secrets;
    }

    private function decodeInput(FunctionInvocation $invocation): mixed
    {
        $raw = $invocation->input;
        if (is_string($raw) && $raw !== '') {
            return json_decode($raw, true);
        }

        return null;
    }

    private function clampTimeout(int $ms): int
    {
        $max = (int) $this->config->get('mozia.functions.max_timeout_ms', 60000);

        return max(100, min($ms > 0 ? $ms : (int) $this->config->get('mozia.functions.default_timeout_ms', 5000), $max));
    }

    private function clampMemory(int $mb): int
    {
        $max = (int) $this->config->get('mozia.functions.max_memory_mb', 512);

        return max(16, min($mb > 0 ? $mb : (int) $this->config->get('mozia.functions.default_memory_mb', 128), $max));
    }

    private function makeStagingDir(): ?string
    {
        $base = sys_get_temp_dir().'/mozia-fn-'.bin2hex(random_bytes(10));
        if (! @mkdir($base, 0700, true) && ! is_dir($base)) {
            return null;
        }

        return $base;
    }

    private function removeDir(?string $dir): void
    {
        if ($dir === null || ! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
