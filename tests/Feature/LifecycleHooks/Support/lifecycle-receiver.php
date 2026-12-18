<?php

/*
 * Controlled local lifecycle-hook receiver for the real-HTTP end-to-end test (Core 1.5.0). Binds
 * 127.0.0.1 only; started/stopped by the harness. Verifies the Mozia-Hook HMAC signature over the
 * EXACT raw body and records every request (one JSON line each), then responds by path with a hook
 * decision, so the test proves Core sends a correctly-signed request AND an independent verifier
 * accepts it.
 *
 *   /allow     -> 200 {"decision":"allow"}
 *   /reject    -> 200 {"decision":"reject","reason":"blocked by receiver"}
 *   /transform -> 200 {"decision":"allow","data":{"name":"CLEAN","added":true}}
 *   /ok        -> 200 "ok"                 (after-hook delivery)
 *   /fail      -> 500                       (before: fail-closed; after: retryable)
 *   /flaky     -> 500 until a counter reaches a threshold, then 200
 *   /redirect  -> 302 Location: /allow      (must NOT be followed)
 *   /big       -> 200 with a body far beyond max_response_bytes
 *   /slow      -> sleeps beyond the timeout, then 200
 *   /malformed -> 200 "not json at all"     (before: fail-closed, unparseable)
 */

$logFile = getenv('E2E_LOG') ?: (__DIR__.'/lifecycle-requests.jsonl');
$secretHex = getenv('E2E_SECRET') ?: '';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$raw = file_get_contents('php://input') ?: '';

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
        $headers[$name] = $v;
    }
}

$sig = $headers['Mozia-Hook-Signature'] ?? '';
$ts = (int) ($headers['Mozia-Hook-Timestamp'] ?? 0);
$expected = 'v1='.hash_hmac('sha256', $ts.'.'.$raw, hex2bin($secretHex) ?: '');
$sigOk = $sig !== '' && hash_equals($expected, $sig);

file_put_contents($logFile, json_encode([
    'at' => microtime(true),
    'path' => $path,
    'event' => $headers['Mozia-Hook-Event'] ?? '',
    'phase' => $headers['Mozia-Hook-Phase'] ?? '',
    'correlation' => $headers['Mozia-Hook-Correlation-Id'] ?? '',
    'depth_present' => isset($headers['Mozia-Hook-Depth']),
    'content_type' => $headers['Content-Type'] ?? '',
    'sig_present' => $sig !== '',
    'sig_ok' => $sigOk,
    'body_sha' => hash('sha256', $raw),
    'body_len' => strlen($raw),
]).PHP_EOL, FILE_APPEND | LOCK_EX);

header('Content-Type: application/json');
switch ($path) {
    case '/reject':
        echo json_encode(['decision' => 'reject', 'reason' => 'blocked by receiver']);
        break;
    case '/transform':
        echo json_encode(['decision' => 'allow', 'data' => ['name' => 'CLEAN', 'added' => true]]);
        break;
    case '/fail':
        http_response_code(500);
        echo json_encode(['decision' => 'allow']); // body ignored on 500
        break;
    case '/flaky':
        $counterFile = $logFile.'.flaky';
        $n = (int) @file_get_contents($counterFile);
        @file_put_contents($counterFile, (string) ($n + 1), LOCK_EX);
        if ($n + 1 >= (int) (getenv('E2E_FLAKY_SUCCEED_ON') ?: 2)) {
            echo 'ok-after-retries';
        } else {
            http_response_code(500);
            echo 'still-failing';
        }
        break;
    case '/redirect':
        header('Location: /allow', true, 302);
        echo 'redirecting';
        break;
    case '/big':
        echo str_repeat('X', 1024 * 128);
        break;
    case '/slow':
        sleep((int) (getenv('E2E_SLOW_SECONDS') ?: 20));
        echo json_encode(['decision' => 'allow']);
        break;
    case '/malformed':
        echo 'not json at all {';
        break;
    case '/ok':
        echo 'ok';
        break;
    default: // /allow
        echo json_encode(['decision' => 'allow']);
}
