<?php

/*
 * Local webhook RECEIVER for scripts/perf/concurrent-workers.sh. Run under the PHP built-in server:
 *   PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8099 scripts/perf/webhook-receiver.php
 * It logs one line per request (append + exclusive lock, so concurrent worker PROCESSES can't
 * interleave a half line) and optionally sleeps, so a worker can be killed while provably mid-send.
 * It is a plain 200-returning endpoint — NOT application code and never loaded by the framework.
 */
$logFile = getenv('SK_RECEIVER_LOG') ?: (sys_get_temp_dir().'/sk-receiver.log');
$sleepMs = (int) (getenv('SK_RECEIVER_SLEEP_MS') ?: 0);

if ($sleepMs > 0) {
    usleep($sleepMs * 1000);
}

$delivery = $_SERVER['HTTP_MOZIA_DELIVERY'] ?? ($_SERVER['HTTP_X_MOZIA_DELIVERY_ID'] ?? '');
$sig = isset($_SERVER['HTTP_MOZIA_SIGNATURE']) ? 'sig' : 'nosig';
$line = sprintf("%.6f\tpid=%d\turi=%s\t%s\tdelivery=%s\n",
    microtime(true), getmypid(), $_SERVER['REQUEST_URI'] ?? '', $sig, $delivery);

$fh = fopen($logFile, 'a');
if ($fh !== false) {
    flock($fh, LOCK_EX);
    fwrite($fh, $line);
    flock($fh, LOCK_UN);
    fclose($fh);
}

http_response_code(200);
header('Content-Type: text/plain');
echo 'ok';
