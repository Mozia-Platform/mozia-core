<?php

/*
 * One request in a fresh PHP process, with its own PostgreSQL connection, for the
 * two-factor race tests (tests/Support/TwoFactorRace.php). Not a test itself.
 *
 *   argv[1] mode:   cli     POST /api/cli/token              (JSON API, no session)
 *                   web     POST /two-factor-challenge        (Dashboard challenge, session
 *                                                              holds the pre-auth login.id)
 *                   confirm POST /user/confirmed-two-factor-authentication (signed in,
 *                                                              password recently confirmed)
 *                   api     GET  /api/user with a bearer token
 *   argv[2] name:   the PostgreSQL application_name, so the test can watch this backend
 *   argv[3] start:  advisory-lock key to wait on before sending the request (0: none)
 *   argv[4] rendezvous: advisory-lock key to wait on at the hook (0: none)
 *   argv[5] hook:   user  -> wait at the first User model write (after the request has
 *                            read and checked what it is about to change)
 *                   token -> wait at the first personal access token insert
 *                   none
 *
 * The input (JSON) is read from STDIN, never argv: {"user_id": int, "body": {...},
 * "token": "..."}. Prints one JSON object: status, location, body, and for session modes
 * whether the web guard ended up authenticated and what the session still holds.
 */

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

require __DIR__.'/../../vendor/autoload.php';

[, $mode, $name, $start, $rendezvous, $hook] = $argv + [null, 'cli', 'race', '0', '0', 'none'];
$input = json_decode(stream_get_contents(STDIN), true) ?: [];

$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);

$server = ['REMOTE_ADDR' => '127.0.0.1'];
$body = $input['body'] ?? [];

$request = match ($mode) {
    'cli' => Request::create('/api/cli/token', 'POST', server: $server + [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode($body)),
    'web' => Request::create('/two-factor-challenge', 'POST', $body, server: $server + ['HTTP_ACCEPT' => 'text/html']),
    'confirm' => Request::create('/user/confirmed-two-factor-authentication', 'POST', $body, server: $server + [
        'HTTP_ACCEPT' => 'application/json',
    ]),
    'api' => Request::create('/api/user', 'GET', server: $server + [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.($input['token'] ?? ''),
    ]),
    default => throw new InvalidArgumentException("unknown mode {$mode}"),
};

// Boot fully before the barrier, so the processes it releases differ only by scheduling.
$app->instance('request', $request);
$kernel->bootstrap();
DB::connection()->getPdo();
DB::select("select set_config('application_name', ?, false)", [$name]);

if (in_array($mode, ['web', 'confirm'], true)) {
    // The session a browser would carry: the pre-auth challenge state after a correct
    // password (web), or a signed-in user who recently confirmed the password (confirm).
    $session = $app['session'];
    $session->start();

    if ($mode === 'web') {
        $session->put('login.id', (int) $input['user_id']);
        $session->put('login.remember', false);
    } else {
        $session->put(Auth::guard('web')->getName(), (int) $input['user_id']);
        $session->put('auth.password_confirmed_at', time());
    }
}

$waitOn = static function (int $key): void {
    if ($key !== 0) {
        DB::select('select pg_advisory_lock_shared(?)', [$key]);
        DB::select('select pg_advisory_unlock_shared(?)', [$key]);
    }
};

if ($hook !== 'none' && (int) $rendezvous !== 0) {
    $reached = false;
    $pause = static function () use (&$reached, $waitOn, $rendezvous): void {
        if (! $reached) {
            $reached = true;
            $waitOn((int) $rendezvous);
        }
    };

    match ($hook) {
        'user' => User::saving($pause),
        'token' => PersonalAccessToken::creating($pause),
    };
}

$waitOn((int) $start);

$response = $kernel->handle($request);

$result = [
    'status' => $response->getStatusCode(),
    'location' => $response->headers->get('Location'),
    'body' => json_decode((string) $response->getContent(), true),
];

if (in_array($mode, ['web', 'confirm'], true)) {
    $session = $request->session();
    $errors = $session->get('errors');

    $result += [
        'authenticated' => Auth::guard('web')->check(),
        'session_logged_in' => $session->has(Auth::guard('web')->getName()),
        'session_login_id' => $session->has('login.id'),
        'error_keys' => $errors ? array_keys($errors->getBag('default')->messages()) : [],
    ];
}

if ($mode === 'cli') {
    $result['authenticated'] = Auth::guard('web')->check();
}

fwrite(STDOUT, json_encode($result));

$kernel->terminate($request, $response);
