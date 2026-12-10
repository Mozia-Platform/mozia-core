<?php

/*
 * Controlled local HTTPS receiver for the gated TLS/timeout end-to-end tests (§5/§6). NOT a public
 * service: it binds 127.0.0.1 only, presents a disposable test certificate supplied by the harness,
 * and is started/stopped per test. It is deliberately minimal and single-threaded.
 *
 * Env:
 *   TLS_PORT   listen port on 127.0.0.1
 *   TLS_CERT   path to a combined PEM (leaf certificate followed by its private key)
 *   TLS_MODE   ok | slow | big | redirect   (default ok)
 *   TLS_SLEEP  seconds to sleep before responding in slow mode (default 3)
 *   TLS_LOG    optional jsonl path; one line per fully-received request
 *
 * Responses by mode:
 *   ok        -> 200 "ok"
 *   slow      -> sleep TLS_SLEEP, then 200 (drives the overall request timeout)
 *   big       -> 200 with a 64KB body (drives the response-size cap)
 *   redirect  -> 302 Location: /ok (the transport must NOT follow it, over TLS)
 */

$port = (int) (getenv('TLS_PORT') ?: 0);
$certPem = getenv('TLS_CERT') ?: '';
$mode = getenv('TLS_MODE') ?: 'ok';
$sleep = (int) (getenv('TLS_SLEEP') ?: 3);
$logFile = getenv('TLS_LOG') ?: '';

$ctx = stream_context_create(['ssl' => [
    'local_cert' => $certPem,
    'verify_peer' => false,
    'verify_peer_name' => false,
    'allow_self_signed' => true,
    // Present a modern floor; the client drives verification.
    'ciphers' => 'HIGH:!aNULL:!MD5',
]]);

$srv = @stream_socket_server(
    "ssl://127.0.0.1:$port",
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $ctx
);
if ($srv === false) {
    fwrite(STDERR, "BIND_FAILED: $errstr\n");
    exit(1);
}
fwrite(STDERR, "LISTENING\n");

while (true) {
    $conn = @stream_socket_accept($srv, 30);
    if ($conn === false) {
        continue;
    }

    stream_set_timeout($conn, 5);

    // Read request headers.
    $data = '';
    while (($line = @fgets($conn, 8192)) !== false) {
        $data .= $line;
        if (str_contains($data, "\r\n\r\n")) {
            break;
        }
    }

    // Read the body by Content-Length (best effort).
    $raw = '';
    if (preg_match('/Content-Length:\s*(\d+)/i', $data, $m)) {
        $need = (int) $m[1];
        $bodyStart = strpos($data, "\r\n\r\n");
        if ($bodyStart !== false) {
            $raw = substr($data, $bodyStart + 4);
        }
        while (strlen($raw) < $need) {
            $chunk = @fread($conn, $need - strlen($raw));
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $raw .= $chunk;
        }
    }

    if ($logFile !== '') {
        $path = '/';
        if (preg_match('#^[A-Z]+\s+(\S+)\s+HTTP/#', $data, $rm)) {
            $path = parse_url($rm[1], PHP_URL_PATH) ?: '/';
        }
        @file_put_contents($logFile, json_encode([
            'at' => microtime(true),
            'mode' => $mode,
            'path' => $path,
            'body_len' => strlen($raw),
            'body_sha' => hash('sha256', $raw),
        ]).PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    if ($mode === 'slow') {
        sleep($sleep);
    }

    if ($mode === 'redirect') {
        $resp = "HTTP/1.1 302 Found\r\nLocation: /ok\r\nContent-Length: 3\r\nConnection: close\r\n\r\nbye";
    } elseif ($mode === 'big') {
        $big = str_repeat('X', 64 * 1024);
        $resp = "HTTP/1.1 200 OK\r\nContent-Length: ".strlen($big)."\r\nConnection: close\r\n\r\n".$big;
    } else {
        $body = 'ok';
        $resp = "HTTP/1.1 200 OK\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body;
    }

    // The client may already have aborted (e.g. after rejecting the certificate); ignore a broken pipe.
    @fwrite($conn, $resp);
    @fclose($conn);
}
