<?php

use App\Support\LoadTesting\RealtimeLoadTestStats;

test('percentile sorts samples before computing p95', function (): void {
    $samples = [30, 10, 20, 40, 50];

    expect(RealtimeLoadTestStats::percentile($samples, 95))->toBe(50.0)
        ->and(RealtimeLoadTestStats::percentile($samples, 50))->toBe(30.0);
});

test('average returns zero for empty samples', function (): void {
    expect(RealtimeLoadTestStats::average([]))->toBe(0.0);
});
