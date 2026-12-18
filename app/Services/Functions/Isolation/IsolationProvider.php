<?php

namespace App\Services\Functions\Isolation;

/**
 * The isolation boundary for the OSS Functions Runtime (Core 1.6.0). An implementation runs an
 * immutable function artifact OUT-OF-PROCESS under bounded CPU/memory/duration/output/pid limits with
 * default-deny network, non-root, and no host exposure. Core never executes function code itself; it
 * only orchestrates a provider.
 *
 * `isHostileCodeSafe()` is a declared, honest property: true ONLY for a kernel-isolated sandbox
 * (gVisor, Firecracker). A plain subprocess or plain Docker container returns false. The fail-closed
 * gate (FunctionIsolationGate) refuses execution unless a hostile-code-safe, healthy provider is
 * configured, unless the operator has explicitly opted into an unsafe provider for trusted code.
 */
interface IsolationProvider
{
    /** Stable provider id, e.g. 'deno-subprocess' or 'gvisor-container'. */
    public function name(): string;

    /** True only for a kernel-isolated sandbox that can contain hostile tenant code. */
    public function isHostileCodeSafe(): bool;

    /** Whether the provider can run right now (binary/runtime present and usable). */
    public function healthCheck(): ProviderHealth;

    /** Execute the artifact in the sandbox and return a bounded, redacted result. Must never throw for
     *  ordinary function failures (crash/timeout/oom) — those are returned as an ExecutionResult. */
    public function execute(ExecutionRequest $request): ExecutionResult;
}
