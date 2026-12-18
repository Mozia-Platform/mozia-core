<?php

namespace App\Services\Functions\Isolation;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;

/**
 * The fail-closed isolation policy (Core 1.6.0 contract §2.3). Builds the configured IsolationProvider
 * and decides whether execution is permitted RIGHT NOW:
 *
 *  - If `functions.require_hardened_isolation` is true (the default) the provider must be
 *    hostile-code-safe (gVisor/Firecracker) AND healthy, or execution is REFUSED.
 *  - A non-hostile-safe provider (e.g. the Deno subprocess) runs ONLY when the operator has set BOTH
 *    `require_hardened_isolation=false` AND `allow_unsafe_provider=true` — two explicit opt-ins, logged.
 *  - If the feature is unavailable, or no provider is healthy, execution is REFUSED.
 *
 * There is NO path by which hostile code runs without a hostile-code-safe provider unless the operator
 * has deliberately downgraded the policy for trusted code. The default deployment (and the test
 * environment) is fail-closed.
 */
final class FunctionIsolationGate
{
    public function __construct(private readonly Config $config) {}

    public function decide(): GateDecision
    {
        if (! (bool) $this->config->get('mozia.functions.available', false)) {
            return GateDecision::refuse('FUNCTIONS_UNAVAILABLE', 'The Functions Runtime is disabled on this deployment.');
        }

        $provider = $this->buildProvider();
        if ($provider === null) {
            return GateDecision::refuse('FUNCTIONS_NO_PROVIDER', 'No isolation provider is configured.');
        }

        $requireHardened = (bool) $this->config->get('mozia.functions.require_hardened_isolation', true);
        $allowUnsafe = (bool) $this->config->get('mozia.functions.allow_unsafe_provider', false);

        if (! $provider->isHostileCodeSafe()) {
            if ($requireHardened || ! $allowUnsafe) {
                return GateDecision::refuse(
                    'FUNCTIONS_ISOLATION_UNAVAILABLE',
                    "Provider '{$provider->name()}' is not hostile-code-safe and the deployment requires hardened "
                    .'isolation. Configure gVisor/Firecracker, or (for trusted code only) set '
                    .'require_hardened_isolation=false AND allow_unsafe_provider=true.'
                );
            }
            // Downgraded for trusted code — record it so the posture is never silent.
            Log::warning('functions: running the non-hostile-safe isolation provider (operator opt-in)', [
                'provider' => $provider->name(),
            ]);
        }

        $health = $provider->healthCheck();
        if (! $health->ok) {
            return GateDecision::refuse('FUNCTIONS_ISOLATION_UNAVAILABLE', 'Isolation provider unavailable: '.$health->detail);
        }

        return GateDecision::allow($provider);
    }

    private function buildProvider(): ?IsolationProvider
    {
        $bootstrap = resource_path('functions-runtime/deno-bootstrap.js');
        $name = (string) $this->config->get('mozia.functions.provider', 'deno-subprocess');

        return match ($name) {
            'deno-subprocess' => new DenoSubprocessProvider(
                (string) $this->config->get('mozia.functions.deno_binary', 'deno'),
                $bootstrap,
            ),
            'gvisor-container' => new GvisorContainerProvider(
                [
                    'runtime' => (string) $this->config->get('mozia.functions.gvisor.runtime', 'runsc'),
                    'image' => (string) $this->config->get('mozia.functions.gvisor.image', 'denoland/deno:distroless-2.7.11'),
                    'docker_binary' => (string) $this->config->get('mozia.functions.gvisor.docker_binary', 'docker'),
                    'cpus' => (string) $this->config->get('mozia.functions.gvisor.cpus', '1'),
                    'seccomp_profile' => $this->config->get('mozia.functions.gvisor.seccomp_profile'),
                ],
                $bootstrap,
            ),
            default => null,
        };
    }
}
