<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limits the maximum request body size for API endpoints.
 */
class LimitRequestSize
{
    protected int $maxSizeBytes = 10 * 1024 * 1024; // 10 MB

    public function handle(Request $request, Closure $next): Response
    {
        $contentLength = $request->header('Content-Length');

        if ($contentLength !== null && (int) $contentLength > $this->maxSizeBytes) {
            return response()->json([
                'success' => false,
                'message' => 'Request body too large. Maximum allowed: '.($this->maxSizeBytes / 1024 / 1024).' MB.',
                'code' => 'PAYLOAD_TOO_LARGE',
            ], 413);
        }

        return $next($request);
    }
}
