<?php

/*
|--------------------------------------------------------------------------
| Reverb (PROD-02)
|--------------------------------------------------------------------------
|
| Published into core so the WebSocket server's defaults are Mozia's, not the
| package's. Reverb ships `host => 0.0.0.0`, rate limiting off, no connection
| ceiling and `allowed_origins => ['*']` — sensible for local development, and not
| what should be the default on a server that is reachable.
|
| Realtime is still off unless `BROADCAST_CONNECTION` names a transport, and nothing
| here starts a process. Shared hosting is unaffected.
|
*/

return [

    'default' => env('REVERB_SERVER', 'reverb'),

    'servers' => [

        'reverb' => [
            /*
             * Loopback by default.
             *
             * Reverb terminates no TLS of its own, and the Pusher protocol carries the
             * app key and the channel auth signature. Binding it to every interface
             * publishes an unencrypted WebSocket to the network. Put it behind the same
             * proxy that terminates TLS for the application and let that proxy reach it
             * here; set REVERB_SERVER_HOST=0.0.0.0 only when something else (a container
             * network, a firewall) is doing the isolating.
             */
            'host' => env('REVERB_SERVER_HOST', '127.0.0.1'),
            'port' => env('REVERB_SERVER_PORT', 8080),
            'path' => env('REVERB_SERVER_PATH', ''),
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],
            ],
            'max_request_size' => env('REVERB_MAX_REQUEST_SIZE', 10_000),
            'scaling' => [
                /*
                 * More than one Reverb process needs this, and so does more than one web
                 * host: without it a subscription made against one process is invisible
                 * to the others, and events dispatched there are never delivered.
                 */
                'enabled' => env('REVERB_SCALING_ENABLED', false),
                'channel' => env('REVERB_SCALING_CHANNEL', 'reverb'),
                'server' => [
                    'url' => env('REDIS_URL'),
                    'host' => env('REDIS_HOST', '127.0.0.1'),
                    'port' => env('REDIS_PORT', '6379'),
                    'username' => env('REDIS_USERNAME'),
                    'password' => env('REDIS_PASSWORD'),
                    'database' => env('REDIS_DB', '0'),
                    'timeout' => env('REDIS_TIMEOUT', 60),
                ],
            ],
            'pulse_ingest_interval' => env('REVERB_PULSE_INGEST_INTERVAL', 15),
            'telescope_ingest_interval' => env('REVERB_TELESCOPE_INGEST_INTERVAL', 15),
        ],

    ],

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => env('REVERB_PORT', 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                ],

                /*
                 * Deliberately still '*', and this is the one default PROD-02 did NOT
                 * tighten.
                 *
                 * Reverb refuses a connection whose Origin does not match the list
                 * (Protocols/Pusher/Server::verifyOrigin), and a connection with *no*
                 * Origin header parses to null, which matches no pattern. Every native
                 * client sends no Origin: mozia-ios, mozia-android and mozia_flutter all
                 * would be refused, and so would any server-side consumer. Narrowing
                 * this by default would silently break them, which is the opposite of
                 * hardening.
                 *
                 * Narrow it on a browser-only deployment:
                 *   REVERB_APP_ALLOWED_ORIGINS="app.example.com,*.example.com"
                 * and understand that doing so excludes every non-browser client.
                 * Setting it to an empty string leaves no pattern at all and refuses
                 * every connection -- fail-closed, but it fails everything; blank it only
                 * if that is what you mean.
                 *
                 * The channel itself is not protected by this. A private channel is
                 * authorized by BroadcastAuthController, which checks the subscription,
                 * the connection id and the credential before signing.
                 */
                'allowed_origins' => array_values(array_filter(array_map(
                    'trim',
                    explode(',', (string) env('REVERB_APP_ALLOWED_ORIGINS', '*')),
                ))),

                'ping_interval' => env('REVERB_APP_PING_INTERVAL', 60),
                'activity_timeout' => env('REVERB_APP_ACTIVITY_TIMEOUT', 30),

                /*
                 * A ceiling, where the package ships none. An unbounded WebSocket server
                 * is a memory exhaustion away from taking the host with it.
                 */
                'max_connections' => env('REVERB_APP_MAX_CONNECTIONS', 1000),
                'max_message_size' => env('REVERB_APP_MAX_MESSAGE_SIZE', 10_000),

                /*
                 * Mozia's realtime is server-to-client: events come from record writes,
                 * after record and field ACL, never from a connected client.
                 *
                 * The value is 'none' and not null on purpose. Reverb reads this as
                 * `$app['accept_client_events_from'] ?? 'all'` (ConfigApplicationProvider),
                 * and `??` fires on null as well as on an absent key -- so leaving it null
                 * switches client events fully **on**. Anything outside ['all', 'members']
                 * disables them; 'none' is the value Reverb's own docblock names.
                 *
                 * With 'all', any socket holding the app key -- which ships inside the
                 * SDKs and in web page source -- could whisper a forged record event onto
                 * a channel it is not a member of, and Reverb would fan it out to the real
                 * subscribers.
                 */
                'accept_client_events_from' => env('REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM', 'none'),

                'rate_limiting' => [
                    // On by default. The package ships it off, which lets one connection
                    // issue unlimited subscribe attempts against the auth endpoint.
                    'enabled' => env('REVERB_APP_RATE_LIMITING_ENABLED', true),

                    /*
                     * The limiter counts *every* inbound frame, pusher:subscribe included,
                     * and terminates the socket rather than throttling it. So the ceiling
                     * has to clear the number of subscriptions Mozia itself grants a
                     * connection, or a conforming client that uses its whole budget --
                     * and again after each reconnect -- is disconnected for it.
                     *
                     * Derived from that budget rather than set independently: four frames
                     * of headroom per permitted subscription.
                     */
                    'max_attempts' => env(
                        'REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS',
                        4 * (int) env('MOZIA_REALTIME_MAX_SUBSCRIPTIONS_PER_CONNECTION', 50),
                    ),
                    'decay_seconds' => env('REVERB_APP_RATE_LIMIT_DECAY_SECONDS', 60),
                    'terminate_on_limit' => env('REVERB_APP_RATE_LIMIT_TERMINATE', true),
                ],
            ],
        ],

    ],

];
