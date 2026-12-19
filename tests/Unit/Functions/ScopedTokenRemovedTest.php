<?php

use App\Services\Functions\FunctionInvoker;
use App\Services\Functions\Isolation\ExecutionRequest;

/**
 * Core 1.6.1 removed ScopedMoziaTokenMinter: the `mzfn_` bearer token it minted was never delivered to
 * the sandbox and never verified, so it protected nothing. The in-process stdio broker is — and always
 * was — the sole function→Core channel. These assertions keep a dead, over-scoped token path from being
 * reintroduced: a minter that stamps fixed broad caps (`records.read`/`records.write`) and is then wired
 * to a verifier would be a latent privilege-escalation footgun.
 */
it('has no scoped-token minter class', function (): void {
    expect(class_exists('App\\Services\\Functions\\ScopedMoziaTokenMinter'))->toBeFalse();
});

it('does not carry a bearer token on the execution request', function (): void {
    $params = array_map(
        static fn (ReflectionParameter $p): string => $p->getName(),
        (new ReflectionClass(ExecutionRequest::class))->getConstructor()->getParameters(),
    );

    expect($params)->not->toContain('moziaToken');
    // The broker is the only Core-access carrier on the request.
    expect($params)->toContain('broker');
});

it('builds the invoker without a token minter dependency', function (): void {
    $deps = array_map(
        static fn (ReflectionParameter $p): ?string => $p->getType() instanceof ReflectionNamedType ? $p->getType()->getName() : null,
        (new ReflectionClass(FunctionInvoker::class))->getConstructor()->getParameters(),
    );

    expect($deps)->not->toContain('App\\Services\\Functions\\ScopedMoziaTokenMinter');
});
