<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

class QuotaExceededException extends Exception
{
    public function __construct(
        public readonly string $metric,
        public readonly int $limit,
        public readonly int $current,
    ) {
        parent::__construct("Quota exceeded for {$metric}. Limit: {$limit}, Current: {$current}");
    }

    /**
     * Render the exception as an HTTP response.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Quota exceeded',
            'code' => 'QUOTA_EXCEEDED',
            'metric' => $this->metric,
            'limit' => $this->limit,
            'current' => $this->current,
        ], 429);
    }
}
