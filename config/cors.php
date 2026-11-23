<?php

/*
|--------------------------------------------------------------------------
| Cross-Origin Resource Sharing (REL-05)
|--------------------------------------------------------------------------
|
| CORS decides which browser pages may READ responses from the app API. It is not
| authentication: every request is still authenticated by its key, session token or
| dashboard session, and a server-side client (no Origin header) is not affected at all.
|
| - Only the app API (`api/*`). The Dashboard is same-origin and needs no CORS.
| - Credentials are never allowed cross-origin. Browser SDKs authenticate with headers
|   (X-Mozia-App-Key, X-Mozia-Session-Token), not cookies, so they do not need them; and
|   with credentials off, a foreign page cannot read anything using the Dashboard session
|   cookie. Do not set this to true: with a wildcard origin the CORS library would then
|   reflect any origin, cookies included.
| - Origins default to `*` so that browser apps built on Mozia work from their own
|   domains. A deployment that knows its client origins lists them, comma-separated, in
|   MOZIA_CORS_ALLOWED_ORIGINS; any other origin then receives no CORS grant.
|
| A master or secret key is a server-side credential whatever this says: CORS cannot keep
| a key secret, and a key shipped to a browser must be a public client key.
|
*/

$origins = array_values(array_filter(array_map(
    'trim',
    explode(',', (string) env('MOZIA_CORS_ALLOWED_ORIGINS', '*')),
)));

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $origins === [] ? ['*'] : $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    // Browser SDKs read these on a 429 to know when to retry; without exposing them a
    // cross-origin page sees the status but not the headers (N1).
    'exposed_headers' => ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'],

    'max_age' => (int) env('MOZIA_CORS_MAX_AGE', 600),

    'supports_credentials' => false,

];
