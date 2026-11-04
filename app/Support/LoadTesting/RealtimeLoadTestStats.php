<?php

namespace App\Support\LoadTesting;

class RealtimeLoadTestStats
{
    /**
     * @param  array<int, float|int>  $samples
     */
    public static function average(array $samples): float
    {
        if ($samples === []) {
            return 0.0;
        }

        return array_sum($samples) / count($samples);
    }

    /**
     * @param  array<int, float|int>  $samples
     */
    public static function percentile(array $samples, float $percentile): float
    {
        if ($samples === []) {
            return 0.0;
        }

        sort($samples, SORT_NUMERIC);

        $index = (int) ceil((max(0.0, min(100.0, $percentile)) / 100) * count($samples)) - 1;
        $index = max(0, min($index, count($samples) - 1));

        return (float) $samples[$index];
    }
}
