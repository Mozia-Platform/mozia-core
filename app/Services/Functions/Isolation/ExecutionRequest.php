<?php

namespace App\Services\Functions\Isolation;

/**
 * Everything the sandbox needs to run one invocation. `artifactDir` holds the immutable artifact
 * (entrypoint module + any vendored deps) written by the caller; the provider must not mount anything
 * else from the host. `secrets` are sensitive — the provider injects them through the STDIN envelope
 * and must never place them on an argv the OS process table would expose. Core access, when the function
 * opts in, travels over the in-process `broker` below; there is no bearer token.
 *
 * @property array<string, mixed> $input
 * @property array<string, string> $env non-secret declared env
 * @property array<string, string> $secrets decrypted secrets (env names -> values)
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
        public string $correlationId,
        public int $depth = 0,
        /**
         * The in-process function->Core broker for this invocation, or null when the function has no
         * scoped Core access. Signature: fn(string $op, array $args): array{ok:bool,data?:mixed,
         * error?:array}. The provider hands it to the BrokerSession; it never reaches the sandbox.
         *
         * @var (callable(string, array<string,mixed>): array{ok:bool,data?:mixed,error?:array<string,mixed>})|null
         */
        public mixed $broker = null,
    ) {}
}
