<?php

/*
 * One POST /api/cli/token in a fresh PHP process, with its own database connection.
 * Used by tests/Feature/Api/CliRecoveryCodeConcurrencyTest.php; not a test itself.
 *
 * The JSON body is read from STDIN (never argv). argv[1] is a PostgreSQL advisory-lock
 * key to wait on after booting, so several processes send their request at the same
 * moment, or 0 for none. Prints {"status": <int>, "body": <decoded JSON>}.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);

$request = Request::create('/api/cli/token', 'POST', server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'REMOTE_ADDR' => '127.0.0.1',
], content: stream_get_contents(STDIN));

// Boot fully before the barrier, so the processes it releases differ only by scheduling.
$app->instance('request', $request);
$kernel->bootstrap();
DB::connection()->getPdo();

$barrier = (int) ($argv[1] ?? 0);

if ($barrier !== 0) {
    // Blocks until the test releases its exclusive hold on the key.
    DB::select('select pg_advisory_lock_shared(?)', [$barrier]);
    DB::select('select pg_advisory_unlock_shared(?)', [$barrier]);
}

$response = $kernel->handle($request);

fwrite(STDOUT, json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getContent(), true),
]));

$kernel->terminate($request, $response);
