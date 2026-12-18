<?php

namespace App\Services\Functions\Isolation;

/**
 * Everything the sandbox needs to run one invocation. `artifactDir` holds the immutable artifact
 * (entrypoint module + any vendored deps) written by the caller; the provider must not mount anything
 * else from the host. `secrets` and `moziaToken` are sensitive — the provider injects them as env and
 * must never place them on an argv the OS process table would expose.
 *
 * @property array<string, mixed> $input
 * @property array<string, string> $env       non-secret declared env
 * @property array<string, string> $secrets   decrypted secrets (env names -> values)
 */
final readonly class ExecutionRequest
{
    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $env
     * @param  array<string, string>  $secrets
     */
    public function __construct(
        public string $artifactDir,
        public string $entrypoint,
        public array $input,
        public array $env,
        public array $secrets,
        public ExecutionLimits $limits,
        public NetworkPolicy $net,
        public ?string $moziaToken,
        public string $correlationId,
        public int $depth = 0,
    ) {}
}
