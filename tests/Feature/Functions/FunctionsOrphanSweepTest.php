<?php

use App\Services\Functions\Isolation\GvisorContainerProvider;

/**
 * Core 1.6.0 — worker-crash orphan recovery. GATED (needs a Docker daemon; set MOZIA_FUNCTIONS_DOCKER_E2E=true).
 * The provider removes its sandbox in execute()'s finally; a SIGKILLed worker skips that, leaving a
 * labeled container behind. pruneOrphans() reclaims such orphans (the scheduled sweep).
 */
beforeEach(function (): void {
    if (getenv('MOZIA_FUNCTIONS_DOCKER_E2E') !== 'true') {
        $this->markTestSkipped('orphan-sweep: set MOZIA_FUNCTIONS_DOCKER_E2E=true (needs docker).');
    }
});

it('reclaims orphaned labeled sandbox containers a crashed worker left behind', function (): void {
    $docker = getenv('MOZIA_FUNCTIONS_DOCKER_BINARY') ?: 'docker';
    $p = new GvisorContainerProvider(['runtime' => 'runsc', 'image' => 'alpine:3', 'docker_binary' => $docker, 'cpus' => '1', 'seccomp_profile' => null], '/tmp/b.js');
    $name = 'mozia-fn-orphan-'.bin2hex(random_bytes(4));
    // Simulate an orphan: a labeled container the provider's finally never removed.
    exec("$docker run -d --label mozia.sandbox=1 --name $name alpine:3 sh -c 'exit 0' 2>/dev/null");
    usleep(300000);
    expect((int) trim(shell_exec("$docker ps -aq --filter name=$name | wc -l")))->toBe(1);

    $removed = $p->pruneOrphans(0);

    expect($removed)->toBeGreaterThanOrEqual(1);
    expect((int) trim(shell_exec("$docker ps -aq --filter name=$name | wc -l")))->toBe(0);
});
