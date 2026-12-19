<?php

use App\Services\Functions\FunctionRunner;
use Illuminate\Config\Repository;

/**
 * The reclaim floor couples every "this in-flight claim is abandoned" window to the operator-tunable
 * `max_timeout_ms`, so raising the ceiling can never make a still-running invocation look abandoned. All
 * three consumers — FunctionRunner's claim fence, mozia:function-invoke-dispatch (reconciler), and
 * mozia:function-prune-sandboxes — derive their window from FunctionRunner::reclaimFloorSeconds(), which
 * is `ceil(max_timeout_ms / 1000) + 60`. This locks the formula against non-default ceilings.
 */
it('derives the reclaim floor as ceil(max_timeout_ms/1000) + 60', function (int $maxTimeoutMs, int $expected): void {
    $config = new Repository(['mozia' => ['functions' => ['max_timeout_ms' => $maxTimeoutMs]]]);

    expect(FunctionRunner::reclaimFloorSeconds($config))->toBe($expected);
})->with([
    'shipped default (60s)' => [60000, 120],
    'raised to 120s' => [120000, 180],
    'raised to 5min' => [300000, 360],
    'raised to 6min' => [360000, 420],
    'raised to 10min' => [600000, 660],
    'sub-second ceiling rounds up' => [500, 61],
    'zero/negative is clamped' => [0, 60],
]);

it('never floors below the historical 300s stale window at the default ceiling', function (): void {
    // FunctionRunner's claim fence takes max(300, reclaimFloor). At the default 60s ceiling the floor is
    // 120s, so the fence stays at the shipped 300s; only a ceiling above 240s lifts it.
    $default = new Repository(['mozia' => ['functions' => ['max_timeout_ms' => 60000]]]);
    expect(max(300, FunctionRunner::reclaimFloorSeconds($default)))->toBe(300);

    $raised = new Repository(['mozia' => ['functions' => ['max_timeout_ms' => 600000]]]);
    expect(max(300, FunctionRunner::reclaimFloorSeconds($raised)))->toBe(660);
});
