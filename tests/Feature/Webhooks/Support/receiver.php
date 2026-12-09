<?php

/*
 * Controlled local webhook receiver for the §20 end-to-end delivery test. NOT a public service:
 * it binds to 127.0.0.1 only and is started/stopped by the harness. It records every request it
 * receives (one JSON line per request) and verifies the Mozia HMAC signature over the EXACT raw
 * body, exactly as the documented receiver contract prescribes — so the test proves both that Core
 * sent a correctly-signed request AND that an independent verifier accepts it.
 *
 * Response is scripted by path:
 *   /ok        -> 200
 *   /fail      -> 500 (always retryable)
 *   /flaky     -> 500 until a counter file reaches a threshold, then 200
 *   /redirect  -> 302 Location: /ok  (the transport must NOT follow it)
 *   /big       -> 200 with a body far larger than max_response_bytes (bounded read)
 *   /slow      -> sleeps longer than the delivery timeout, then 200
 */

$logFile = getenv('E2E_LOG') ?: (__DIR__.'/requests.jsonl');
$secretHex = getenv('E2E_SECRET') ?: '';
$replayWindow = 300;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$raw = file_get_contents('php://input') ?: '';

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
        $headers[$name] = $v;
    }
}

$sig = $headers['Mozia-Webhook-Signature'] ?? '';
$ts = (int) ($headers['Mozia-Webhook-Timestamp'] ?? 0);
$eventId = $headers['Mozia-Webhook-Event-Id'] ?? '';
$deliveryId = $headers['Mozia-Webhook-Id'] ?? '';

// Independent verification over the raw body (constant-time), plus a replay-window check.
$expected = 'v1='.hash_hmac('sha256', $ts.'.'.$raw, hex2bin($secretHex) ?: '');
$sigOk = $sig !== '' && hash_equals($expected, $sig);
$freshOk = $ts > 0 && abs(time() - $ts) <= $replayWindow;

$record = [
    'at' => microtime(true),
    'path' => $path,
    'event_id' => $eventId,
    'delivery_id' => $deliveryId,
    'content_type' => $headers['Content-Type'] ?? '',
    'user_agent' => $headers['User-Agent'] ?? '',
    'sig_present' => $sig !== '',
    'sig_ok' => $sigOk,
    'fresh_ok' => $freshOk,
    'body_sha' => hash('sha256', $raw),
    'body_len' => strlen($raw),
];
file_put_contents($logFile, json_encode($record).PHP_EOL, FILE_APPEND | LOCK_EX);

switch ($path) {
    case '/fail':
        http_response_code(500);
        echo 'err';
        break;
    case '/flaky':
        $counterFile = $logFile.'.flaky';
        $n = (int) @file_get_contents($counterFile);
        @file_put_contents($counterFile, (string) ($n + 1), LOCK_EX);
        if ($n + 1 >= (int) (getenv('E2E_FLAKY_SUCCEED_ON') ?: 3)) {
            http_response_code(200);
            echo 'ok-after-retries';
        } else {
            http_response_code(500);
            echo 'flaky-still-failing';
        }
        break;
    case '/redirect':
        header('Location: /ok', true, 302);
        echo 'redirecting';
        break;
    case '/big':
        http_response_code(200);
        echo str_repeat('X', 1024 * 64); // 64KB, far beyond max_response_bytes
        break;
    case '/slow':
        sleep((int) (getenv('E2E_SLOW_SECONDS') ?: 20));
        http_response_code(200);
        echo 'slow-ok';
        break;
    default: // /ok
        http_response_code(200);
        echo 'ok';
}
