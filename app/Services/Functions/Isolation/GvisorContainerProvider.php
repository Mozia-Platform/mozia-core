<?php

namespace App\Services\Functions\Isolation;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs a function in a container under the gVisor (runsc) runtime — a kernel-isolation boundary, so
 * `isHostileCodeSafe()` is TRUE. The container is non-root, read-only rootfs with a noexec/nosuid tmpfs,
 * default-deny network, bounded CPU/memory/pids, all capabilities dropped, no new privileges, no Docker
 * socket, and NO host bind-mount (the artifact is copied in with `docker cp`). The stdin envelope
 * carries input + secrets so they never reach argv or the container environment.
 *
 * Requires a Linux host with Docker + the `runsc` runtime installed. On a host without runsc (e.g.
 * macOS) `healthCheck()` reports unavailable and the fail-closed gate refuses execution — this
 * provider's hostile-code containment is therefore qualified at the command-construction/unit level
 * here, and end-to-end on a Linux/gVisor host by the operator/CI (see the 1.6.0 contract §9).
 */
final class GvisorContainerProvider implements IsolationProvider
{
    /**
     * @param  array{runtime:string,image:string,docker_binary:string,cpus:string,seccomp_profile?:?string}  $cfg
     */
    public function __construct(
        private readonly array $cfg,
        private readonly string $bootstrapPath,
    ) {}

    public function name(): string
    {
        return 'gvisor-container';
    }

    public function isHostileCodeSafe(): bool
    {
        return true;
    }

    public function healthCheck(): ProviderHealth
    {
        try {
            $docker = $this->cfg['docker_binary'];
            $info = new Process([$docker, 'info', '--format', '{{json .Runtimes}}']);
            $info->setTimeout(10);
            $info->run();
            if (! $info->isSuccessful()) {
                return ProviderHealth::unavailable('docker not runnable: '.trim($info->getErrorOutput()));
            }
            if (! str_contains($info->getOutput(), $this->cfg['runtime'])) {
                return ProviderHealth::unavailable("gVisor runtime '{$this->cfg['runtime']}' not registered with Docker");
            }
            if (! is_file($this->bootstrapPath)) {
                return ProviderHealth::unavailable('bootstrap asset missing');
            }

            return ProviderHealth::ok('runsc present');
        } catch (Throwable $e) {
            return ProviderHealth::unavailable('gvisor health check failed: '.$e->getMessage());
        }
    }

    /**
     * The hardened `docker create` arguments. Pure + deterministic for unit qualification.
     *
     * @return array<int, string>
     */
    public function buildCreateArgs(ExecutionRequest $request, string $name): array
    {
        $args = [
            $this->cfg['docker_binary'], 'create',
            '--name', $name,
            '--runtime', $this->cfg['runtime'],   // gVisor kernel isolation
            '--interactive',                        // read the stdin envelope
            '--network', 'none',                    // default-deny network
            '--user', '65534:65534',                // nobody:nogroup — non-root
            '--read-only',                          // immutable rootfs
            // Stage the artifact into an EPHEMERAL anonymous volume at /fn: the rootfs stays read-only
            // (docker cp cannot write a read-only rootfs), while /fn holds the immutable artifact. The
            // function runs deno with --deny-write, so it cannot modify /fn; the volume is removed with
            // the container (docker rm -f -v). No host bind-mount is used.
            '--mount', 'type=volume,destination=/fn',
            '--tmpfs', '/tmp:rw,noexec,nosuid,size='.max(8, (int) ($request->limits->memoryMb / 4)).'m',
            '--pids-limit', (string) max(8, $request->limits->pids),
            '--memory', $request->limits->memoryMb.'m',
            '--memory-swap', $request->limits->memoryMb.'m', // no swap beyond memory
            '--cpus', $this->cfg['cpus'],
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--workdir', '/fn',
            // Override the image entrypoint to the deno binary so the command below is `<deno> run …`
            // regardless of the image's own ENTRYPOINT (e.g. denoland/deno:distroless wraps deno in
            // /tini -- /bin/deno; without this override the command would become `deno deno run …`).
            '--entrypoint', ($this->cfg['deno_entrypoint'] ?? 'deno'),
        ];

        // Seccomp: Docker applies its DEFAULT seccomp profile when no flag is given (and runsc
        // intercepts syscalls in userspace besides). An operator may pin a stricter profile.
        $seccomp = $this->cfg['seccomp_profile'] ?? null;
        if (is_string($seccomp) && $seccomp !== '') {
            $args[] = '--security-opt';
            $args[] = 'seccomp='.$seccomp;
        }

        // Scoped egress is enforced at Core (the token) + an operator-side egress proxy; the container
        // itself stays network=none in 1.6.0 unless the operator wires an allowlisted side-channel.
        // (allow_net with gVisor+none is intentionally conservative; documented in operations.)

        $args[] = $this->cfg['image'];
        // Command (the --entrypoint above is the deno binary): run deny-all against the staged bootstrap.
        $args[] = 'run';
        $args[] = '--no-prompt';
        foreach (['--deny-read', '--deny-write', '--deny-env', '--deny-run', '--deny-ffi', '--deny-sys', '--deny-net'] as $flag) {
            $args[] = $flag;
        }
        $args[] = '--v8-flags=--max-old-space-size='.max(16, $request->limits->memoryMb);
        $args[] = '/fn/_mozia_bootstrap.js';
        $args[] = basename($request->entrypoint);

        return $args;
    }

    public function execute(ExecutionRequest $request): ExecutionResult
    {
        $started = microtime(true);
        $health = $this->healthCheck();
        if (! $health->ok) {
            return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, null, null, '', $this->ms($started),
                false, 'ISOLATION_UNAVAILABLE', $health->detail);
        }

        $docker = $this->cfg['docker_binary'];
        $name = 'mozia-fn-'.bin2hex(random_bytes(8));
        $bootstrap = $request->artifactDir.'/_mozia_bootstrap.js';
        @copy($this->bootstrapPath, $bootstrap);

        try {
            $create = new Process($this->buildCreateArgs($request, $name));
            $create->setTimeout(30);
            $create->run();
            if (! $create->isSuccessful()) {
                return $this->isoErr('container create failed: '.trim($create->getErrorOutput()), $started);
            }

            // Copy the artifact IN (no host bind-mount).
            $cp = new Process([$docker, 'cp', rtrim($request->artifactDir, '/').'/.', $name.':/fn']);
            $cp->setTimeout(30);
            $cp->run();
            if (! $cp->isSuccessful()) {
                return $this->isoErr('artifact copy failed: '.trim($cp->getErrorOutput()), $started);
            }

            $envelope = (string) json_encode([
                'input' => $request->input,
                'env' => $request->env,
                'secrets' => $request->secrets,
                'context' => [
                    'correlationId' => $request->correlationId,
                    'depth' => $request->depth,
                    // Core access travels over the stdio broker, never the (network=none) container net.
                    'mozia' => $request->broker !== null ? ['broker' => true] : null,
                ],
            ], JSON_UNESCAPED_SLASHES);

            $cap = max(1024, $request->limits->maxOutputBytes);
            $input = new InputStream;
            $run = new Process([$docker, 'start', '--attach', '--interactive', $name], null, null, $input);
            $run->setTimeout(max(1.0, ($request->limits->timeoutMs / 1000) + 2.0));

            try {
                $session = (new BrokerSession)->run(
                    $run, $input, $envelope,
                    is_callable($request->broker) ? $request->broker : null,
                    $cap,
                );
            } catch (ProcessTimedOutException) {
                return new ExecutionResult(ExecutionResult::TIMEOUT, null, null,
                    '', $this->ms($started), true,
                    'FUNCTION_TIMEOUT', 'execution exceeded '.$request->limits->timeoutMs.'ms');
            }

            return (new DenoResultParser)->interpretFramed(
                $session['exit'], $session['frame'], $session['logs'], $session['truncated'],
                $this->ms($started), $request->limits->memoryMb, $cap
            );
        } catch (Throwable $e) {
            return $this->isoErr('gvisor execute error: '.$e->getMessage(), $started);
        } finally {
            $rm = new Process([$docker, 'rm', '-f', '-v', $name]);
            $rm->setTimeout(15);
            try {
                $rm->run();
            } catch (Throwable) {
                /* best-effort cleanup */
            }
        }
    }

    private function isoErr(string $m, float $started): ExecutionResult
    {
        return new ExecutionResult(ExecutionResult::ISOLATION_ERROR, null, null, '', $this->ms($started),
            false, 'ISOLATION_ERROR', $m);
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
