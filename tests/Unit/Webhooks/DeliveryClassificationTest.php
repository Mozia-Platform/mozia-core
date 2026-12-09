<?php

/*
 * Retry classification table for one transport response → delivery outcome, plus the Retry-After
 * cap. Exercises SendWebhookDeliveryJob::classify() directly (pure, no DB, no queue).
 * WRITTEN, NOT EXECUTED in this phase.
 */

use App\Jobs\SendWebhookDeliveryJob;
use App\Services\Webhooks\Transport\WebhookTransportResponse;
use App\Services\Webhooks\WebhookDeliveryOutcome;

const MAX_RETRY_AFTER = 3600;

it('classifies 2xx as Delivered', function (int $status) {
    $r = SendWebhookDeliveryJob::classify(WebhookTransportResponse::http($status, 'ok'), MAX_RETRY_AFTER);

    expect($r->outcome)->toBe(WebhookDeliveryOutcome::Delivered)
        ->and($r->statusCode)->toBe($status);
})->with([200, 201, 202, 204, 299]);

it('classifies 429 and 5xx as Retryable', function (int $status) {
    $r = SendWebhookDeliveryJob::classify(WebhookTransportResponse::http($status, 'nope'), MAX_RETRY_AFTER);

    expect($r->outcome)->toBe(WebhookDeliveryOutcome::Retryable)
        ->and($r->outcome->isRetryable())->toBeTrue();
})->with([429, 500, 502, 503, 599]);

it('classifies 3xx and other 4xx as Permanent', function (int $status) {
    $r = SendWebhookDeliveryJob::classify(WebhookTransportResponse::http($status, ''), MAX_RETRY_AFTER);

    expect($r->outcome)->toBe(WebhookDeliveryOutcome::Permanent)
        ->and($r->outcome->isPermanent())->toBeTrue();
})->with([301, 302, 400, 401, 403, 404, 410, 422]);

it('honours a Retry-After but caps it at max_retry_after', function () {
    $within = SendWebhookDeliveryJob::classify(
        WebhookTransportResponse::http(503, '', 120),
        MAX_RETRY_AFTER,
    );
    expect($within->retryAfterSeconds)->toBe(120);

    $over = SendWebhookDeliveryJob::classify(
        WebhookTransportResponse::http(429, '', 99999),
        MAX_RETRY_AFTER,
    );
    expect($over->retryAfterSeconds)->toBe(MAX_RETRY_AFTER);
});

it('classifies a plain connection error as Retryable', function () {
    $r = SendWebhookDeliveryJob::classify(WebhookTransportResponse::failure('connect_failed'), MAX_RETRY_AFTER);

    expect($r->outcome)->toBe(WebhookDeliveryOutcome::Retryable)
        ->and($r->reason)->toBe('connect_failed');
});

it('classifies an ambiguous timeout as Unknown (retried within bounds, receiver dedupes)', function () {
    $r = SendWebhookDeliveryJob::classify(WebhookTransportResponse::failure('timeout'), MAX_RETRY_AFTER);

    expect($r->outcome)->toBe(WebhookDeliveryOutcome::Unknown)
        ->and($r->outcome->isRetryable())->toBeTrue();
});

it('never carries a status code when the connection failed', function () {
    $r = SendWebhookDeliveryJob::classify(WebhookTransportResponse::failure('tls_error'), MAX_RETRY_AFTER);

    expect($r->statusCode)->toBeNull();
});
