<?php

namespace App\Http\Traits;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

trait ApiResponse
{
    /**
     * Return a success response with data.
     *
     * @param  array<string, mixed>|null  $meta
     */
    protected function successResponse(mixed $data, ?array $meta = null, int $status = 200): JsonResponse
    {
        $response = [
            'success' => true,
            'data' => $data,
        ];

        if ($meta !== null) {
            $response['meta'] = $meta;
        }

        return response()->json($response, $status);
    }

    /**
     * Return a paginated list response with standardized meta.
     * Uses skip (Parse-style) consistently across the API.
     * When $total is null (include_total=false), meta omits total for performance.
     *
     * @param  array<string, mixed>  $extraMeta
     */
    protected function paginatedResponse(
        ResourceCollection|JsonResource $resource,
        ?int $total,
        int $limit,
        int $skip,
        array $extraMeta = [],
    ): JsonResponse {
        $meta = [
            'limit' => $limit,
            'skip' => $skip,
            ...$extraMeta,
        ];
        if ($total !== null) {
            $meta['total'] = $total;
        }

        return response()->json([
            'success' => true,
            'data' => $resource->resolve(),
            'meta' => $meta,
        ]);
    }

    /**
     * Return a single resource response.
     */
    protected function resourceResponse(JsonResource $resource, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $resource->resolve(),
        ], $status);
    }

    /**
     * Return a created response for a single resource.
     */
    protected function createdResponse(JsonResource $resource): JsonResponse
    {
        return $this->resourceResponse($resource, 201);
    }

    /**
     * Return a success response for a delete operation.
     */
    protected function deletedResponse(string $message = 'Resource deleted successfully.'): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
        ]);
    }

    /**
     * Return an error response.
     * Format: { success, message, code, errors? }
     *
     * @param  array<string, mixed>  $errors
     */
    protected function errorResponse(string $message, array $errors = [], int $status = 400, ?string $code = null): JsonResponse
    {
        $response = [
            'success' => false,
            'message' => $message,
            'code' => $code ?? $this->statusToCode($status),
        ];

        if (! empty($errors)) {
            $response['errors'] = $errors;
        }

        return response()->json($response, $status);
    }

    protected function statusToCode(int $status): string
    {
        return match ($status) {
            400 => 'BAD_REQUEST',
            401 => 'UNAUTHENTICATED',
            403 => 'FORBIDDEN',
            404 => 'NOT_FOUND',
            409 => 'CONFLICT',
            422 => 'VALIDATION_ERROR',
            413 => 'PAYLOAD_TOO_LARGE',
            500 => 'SERVER_ERROR',
            503 => 'SERVICE_UNAVAILABLE',
            default => 'ERROR',
        };
    }

    /**
     * Return a not found error response.
     */
    protected function notFoundResponse(string $message = 'Resource not found.'): JsonResponse
    {
        return $this->errorResponse($message, status: 404);
    }

    /**
     * Return a forbidden error response.
     */
    protected function forbiddenResponse(string $message = 'You do not have permission to perform this action.'): JsonResponse
    {
        return $this->errorResponse($message, status: 403);
    }

    /**
     * Return an unauthorized error response.
     */
    protected function unauthorizedResponse(string $message = 'Unauthenticated.'): JsonResponse
    {
        return $this->errorResponse($message, status: 401);
    }
}
