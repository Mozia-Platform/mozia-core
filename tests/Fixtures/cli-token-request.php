<?php

/*
 * One POST /api/cli/token in a fresh PHP process, with its own database connection.
 * Used by tests/Feature/Api/CliRecoveryCodeConcurrencyTest.php; not a test itself.
 *
 * The JSON body is read from STDIN (never argv). argv[1] is a barrier key
 * (Tests\Support\RaceLocks) to wait on after booting, so several processes send their
 * request at the same moment, or 0 for none. Prints {"status": <int>, "body": <decoded
 * JSON>}.
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceLocks;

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

// Blocks until the test releases its hold on the key.
RaceLocks::waitOn(DB::connection(), (int) ($argv[1] ?? 0));

$response = $kernel->handle($request);

fwrite(STDOUT, json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getContent(), true),
]));

$kernel->terminate($request, $response);
