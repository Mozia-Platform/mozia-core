<?php

use App\Services\Functions\Isolation\ExecutionLimits;
use App\Services\Functions\Isolation\ExecutionRequest;
use App\Services\Functions\Isolation\GvisorContainerProvider;
use App\Services\Functions\Isolation\NetworkPolicy;

/**
 * Core 1.6.0 — GvisorContainerProvider hardened `docker create` args (pure/unit; no Docker). Locks the
 * container configuration the end-to-end gVisor qualification verified, including the two fixes found
 * there: the entrypoint override (so the command is `<deno> run …`, not `deno deno run …`) and the
 * artifact volume at /fn (so `docker cp` works against a read-only rootfs).
 */
function gvisorProvider(array $over = []): GvisorContainerProvider
{
    return new GvisorContainerProvider(array_merge([
        'runtime' => 'runsc', 'image' => 'denoland/deno:distroless-2.7.11',
        'docker_binary' => 'docker', 'cpus' => '1', 'deno_entrypoint' => 'deno', 'seccomp_profile' => null,
    ], $over), '/tmp/bootstrap.js');
}

function gvisorRequest(): ExecutionRequest
{
    return new ExecutionRequest(
        artifactDir: '/tmp/art', entrypoint: 'main.js', input: [], env: [], secrets: [],
        limits: new ExecutionLimits(timeoutMs: 5000, memoryMb: 128, maxOutputBytes: 262144, pids: 64),
        net: NetworkPolicy::denyAll(), moziaToken: null, correlationId: 'c', depth: 0,
    );
}

it('constructs the hardened docker create args (kernel isolation + least privilege)', function (): void {
    $args = gvisorProvider()->buildCreateArgs(gvisorRequest(), 'mozia-fn-test');
    $s = implode(' ', $args);

    expect($s)->toContain('--runtime runsc');            // gVisor kernel isolation
    expect($s)->toContain('--network none');             // default-deny network
    expect($s)->toContain('--user 65534:65534');         // non-root
    expect($s)->toContain('--read-only');                // immutable rootfs
    expect($s)->toContain('--cap-drop ALL');
    expect($s)->toContain('--security-opt no-new-privileges');
    expect($s)->toContain('--pids-limit 64');
    expect($s)->toContain('--memory 128m');
    expect($s)->toContain('--memory-swap 128m');         // no swap beyond memory
    expect($s)->toContain('--tmpfs /tmp:rw,noexec,nosuid');
    expect($s)->not->toContain('docker.sock');           // never the docker socket
});

it('stages the artifact in a volume at /fn (docker cp works against a read-only rootfs)', function (): void {
    $args = gvisorProvider()->buildCreateArgs(gvisorRequest(), 'n');
    expect(implode(' ', $args))->toContain('--mount type=volume,destination=/fn');
});

it('overrides the entrypoint to deno so the command is `deno run` (not `deno deno run`)', function (): void {
    $args = gvisorProvider()->buildCreateArgs(gvisorRequest(), 'n');
    // --entrypoint deno appears, and the command immediately after the image is `run`, not `deno`.
    $img = array_search('denoland/deno:distroless-2.7.11', $args, true);
    expect($args)->toContain('--entrypoint');
    expect($args[$img + 1] ?? null)->toBe('run');        // image is followed by `run`, never a stray `deno`
    expect($args)->toContain('--no-prompt');
    expect($args)->toContain('--deny-net');
});

it('appends a pinned seccomp profile when configured', function (): void {
    $args = gvisorProvider(['seccomp_profile' => '/etc/mozia/seccomp.json'])->buildCreateArgs(gvisorRequest(), 'n');
    expect(implode(' ', $args))->toContain('seccomp=/etc/mozia/seccomp.json');
});
