<?php

return [

    'plugins' => [
        'path' => base_path('plugins'),

        /*
         * Payments (Stripe) is not part of Core 1.0: it needs stripe/stripe-php, which
         * Core does not ship, and it is loaded only when a deployment opts in (REL-06).
         * Without it, its routes do not exist and the Dashboard does not list it.
         */
        'enabled' => array_values(array_filter([
            \Plugins\Search\SearchPlugin::class,
            \Plugins\RateLimit\RateLimitPlugin::class,
            \Plugins\Analytics\AnalyticsPlugin::class,
            filter_var(env('MOZIA_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOL) ? \Plugins\Payments\PaymentsPlugin::class : null,
        ])),
    ],

    'payments' => [
        'enabled' => filter_var(env('MOZIA_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOL),
    ],

    /*
     * Push delivery is not available in Core 1.0 (REL-06): sending answers 501
     * PUSH_UNAVAILABLE and queues nothing. These credentials are read by no working
     * provider; `mozia:deployment-check` says so when they are set.
     */
    'push' => [
        // Since Core 1.3.0 (Push-02) provider CREDENTIALS are per-app and encrypted in
        // push_provider_configs — the providers no longer read any global key, so these legacy
        // env values are NOT a sending fallback. They remain only for the deployment-check probe
        // and are ignored by FcmProvider/ApnsProvider.
        'fcm' => [
            'server_key' => env('MOZIA_FCM_SERVER_KEY'), // legacy; unused for sending
        ],

        'apns' => [
            'team_id' => env('MOZIA_APNS_TEAM_ID'),   // legacy; unused for sending
            'key_id' => env('MOZIA_APNS_KEY_ID'),     // legacy; unused for sending
            'bundle_id' => env('MOZIA_APNS_BUNDLE_ID'),
            'sandbox' => env('MOZIA_APNS_SANDBOX', true),
        ],

        // Deployment-wide kill switch (REL-06). Since Core 1.3.0 push can deliver, so this is true
        // by default; set MOZIA_PUSH_AVAILABLE=false to turn push off for the whole deployment
        // (the Dashboard and nav then present it as unavailable and sends 501). Per-app
        // availability is separate -- see push_provider_configs and NotificationService::create.
        'available' => (bool) env('MOZIA_PUSH_AVAILABLE', true),

        // Operational settings (Push-04/05).
        'send_rate_per_minute' => (int) env('MOZIA_PUSH_SEND_RATE_PER_MINUTE', 120), // per-app
        'history_retention_days' => (int) env('MOZIA_PUSH_HISTORY_RETENTION_DAYS', 30),
        'dispatch_schedule' => (bool) env('MOZIA_PUSH_DISPATCH_SCHEDULE', true), // run the minutely reconciler
    ],

    /*
     * Webhooks (Core 1.4.0). Application-scoped outbound HTTPS notifications over a transactional
     * outbox. Destinations are external and user-supplied, so delivery is SSRF-hardened (see
     * App\Services\Webhooks\Transport). Set MOZIA_WEBHOOKS_AVAILABLE=false to disable the feature
     * for the whole deployment (the outbox binding becomes a no-op and the Dashboard hides it).
     */
    'webhooks' => [
        'available' => (bool) env('MOZIA_WEBHOOKS_AVAILABLE', true),
        'dispatch_schedule' => (bool) env('MOZIA_WEBHOOKS_DISPATCH_SCHEDULE', true), // minutely reconciler
        'history_retention_days' => (int) env('MOZIA_WEBHOOKS_HISTORY_RETENTION_DAYS', 30),
        'max_attempts' => (int) env('MOZIA_WEBHOOKS_MAX_ATTEMPTS', 8),
        'base_backoff' => (int) env('MOZIA_WEBHOOKS_BASE_BACKOFF', 15),   // seconds
        'max_backoff' => (int) env('MOZIA_WEBHOOKS_MAX_BACKOFF', 3600),
        'max_retry_after' => (int) env('MOZIA_WEBHOOKS_MAX_RETRY_AFTER', 3600), // cap a receiver's Retry-After
        'connect_timeout' => (int) env('MOZIA_WEBHOOKS_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('MOZIA_WEBHOOKS_TIMEOUT', 15),
        'max_response_bytes' => (int) env('MOZIA_WEBHOOKS_MAX_RESPONSE_BYTES', 2048),
        'max_payload_bytes' => (int) env('MOZIA_WEBHOOKS_MAX_PAYLOAD_BYTES', 1048576),
        'replay_window_seconds' => (int) env('MOZIA_WEBHOOKS_REPLAY_WINDOW', 300),
        'allowed_schemes' => ['https'],
        'allowed_ports' => [443],
        // Optional PEM CA bundle path for outbound TLS verification (CURLOPT_CAINFO). null (default)
        // = use the system trust store (production behavior). Setting it only NARROWS the trusted
        // roots; it never disables verification. Used by the gated TLS end-to-end test.
        'ca_bundle' => env('MOZIA_WEBHOOKS_CA_BUNDLE') ?: null,
        // Operator-controlled escape hatch for private-network integrations. NEVER user-settable
        // per subscription. allow_private lifts the private/loopback denial entirely; prefer the
        // narrow allow_destinations CIDR/host list instead.
        'allow_private' => (bool) env('MOZIA_WEBHOOKS_ALLOW_PRIVATE', false),
        'allow_destinations' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('MOZIA_WEBHOOKS_ALLOW_DESTINATIONS', ''))
        ))),
    ],

    // Lifecycle Hooks (Core 1.5.0): secure EXTERNAL HTTP hooks for record lifecycle events. The
    // SSRF transport + signer + IpAddressPolicy are REUSED from 'webhooks' above — there is no
    // separate SSRF surface; destination policy (allowed_schemes/ports, allow_private,
    // allow_destinations, ca_bundle) is the webhooks policy. Only the timing/retry knobs differ.
    'lifecycle_hooks' => [
        'available' => (bool) env('MOZIA_LIFECYCLE_HOOKS_AVAILABLE', true), // present; inert until an active hook exists
        'before' => [
            'connect_timeout' => (int) env('MOZIA_LIFECYCLE_BEFORE_CONNECT_TIMEOUT', 3), // s — short; on the request path
            'timeout' => (int) env('MOZIA_LIFECYCLE_BEFORE_TIMEOUT', 5),                 // s — bounded synchronous
            'max_response_bytes' => (int) env('MOZIA_LIFECYCLE_BEFORE_MAX_RESPONSE_BYTES', 65536), // room for a transform body
            'max_hooks_per_write' => (int) env('MOZIA_LIFECYCLE_MAX_HOOKS_PER_WRITE', 10), // bound the synchronous chain
            'max_depth' => (int) env('MOZIA_LIFECYCLE_MAX_DEPTH', 3),                    // recursion guard (hook→write→hook)
        ],
        'after' => [
            'dispatch_schedule' => (bool) env('MOZIA_LIFECYCLE_AFTER_DISPATCH_SCHEDULE', true),
            'max_attempts' => (int) env('MOZIA_LIFECYCLE_AFTER_MAX_ATTEMPTS', 8),
            'base_backoff' => (int) env('MOZIA_LIFECYCLE_AFTER_BASE_BACKOFF', 15),
            'max_backoff' => (int) env('MOZIA_LIFECYCLE_AFTER_MAX_BACKOFF', 3600),
            'max_retry_after' => (int) env('MOZIA_LIFECYCLE_AFTER_MAX_RETRY_AFTER', 3600),
            'connect_timeout' => (int) env('MOZIA_LIFECYCLE_AFTER_CONNECT_TIMEOUT', 5),
            'timeout' => (int) env('MOZIA_LIFECYCLE_AFTER_TIMEOUT', 15),
            'max_response_bytes' => (int) env('MOZIA_LIFECYCLE_AFTER_MAX_RESPONSE_BYTES', 2048),
        ],
        'history_retention_days' => (int) env('MOZIA_LIFECYCLE_HISTORY_RETENTION_DAYS', 30),
    ],

    // OSS Functions Runtime (Core 1.6.0, BETA). Executes JavaScript OUT-OF-PROCESS in an isolated
    // sandbox — never in the Laravel process. SEPARATE subsystem from the disabled in-process
    // 'cloud_code' below. FAIL-CLOSED by default: without a configured, healthy, hostile-code-safe
    // isolation provider the runtime refuses to execute. See docs/design/functions-runtime-1.6.0-contract.md.
    'functions' => [
        'available' => (bool) env('MOZIA_FUNCTIONS_AVAILABLE', false), // BETA: off by default
        // Require a provider whose isHostileCodeSafe() is true (gVisor/Firecracker). Default true.
        'require_hardened_isolation' => (bool) env('MOZIA_FUNCTIONS_REQUIRE_HARDENED_ISOLATION', true),
        // Second explicit opt-in to run a non-hostile-safe provider (trusted code / local dev only).
        'allow_unsafe_provider' => (bool) env('MOZIA_FUNCTIONS_ALLOW_UNSAFE_PROVIDER', false),
        'provider' => env('MOZIA_FUNCTIONS_PROVIDER', 'deno-subprocess'), // deno-subprocess|gvisor-container
        'deno_binary' => env('MOZIA_FUNCTIONS_DENO_BINARY', 'deno'),
        'gvisor' => [
            'runtime' => env('MOZIA_FUNCTIONS_GVISOR_RUNTIME', 'runsc'),
            'image' => env('MOZIA_FUNCTIONS_GVISOR_IMAGE', 'denoland/deno:distroless-2.7.11'),
            // The deno binary used as the container entrypoint (the image's own ENTRYPOINT is overridden
            // so the command is always `<deno> run …`). 'deno' resolves on PATH in the default image.
            'deno_entrypoint' => env('MOZIA_FUNCTIONS_GVISOR_DENO_ENTRYPOINT', 'deno'),
            'docker_binary' => env('MOZIA_FUNCTIONS_DOCKER_BINARY', 'docker'),
            'cpus' => env('MOZIA_FUNCTIONS_GVISOR_CPUS', '1'),
            // Optional stricter seccomp profile path/json; null = Docker's default profile (still applied).
            'seccomp_profile' => env('MOZIA_FUNCTIONS_GVISOR_SECCOMP_PROFILE'),
        ],
        'max_depth' => (int) env('MOZIA_FUNCTIONS_MAX_DEPTH', 3),       // recursion guard (fn→invoke→fn)
        'default_timeout_ms' => (int) env('MOZIA_FUNCTIONS_DEFAULT_TIMEOUT_MS', 5000),
        'max_timeout_ms' => (int) env('MOZIA_FUNCTIONS_MAX_TIMEOUT_MS', 60000),
        'default_memory_mb' => (int) env('MOZIA_FUNCTIONS_DEFAULT_MEMORY_MB', 128),
        'max_memory_mb' => (int) env('MOZIA_FUNCTIONS_MAX_MEMORY_MB', 512),
        'max_concurrency' => (int) env('MOZIA_FUNCTIONS_MAX_CONCURRENCY', 5),
        'max_output_bytes' => (int) env('MOZIA_FUNCTIONS_MAX_OUTPUT_BYTES', 262144),
        'max_log_bytes' => (int) env('MOZIA_FUNCTIONS_MAX_LOG_BYTES', 65536),
        'max_source_bytes' => (int) env('MOZIA_FUNCTIONS_MAX_SOURCE_BYTES', 1048576),
        'mozia_token_ttl' => (int) env('MOZIA_FUNCTIONS_MOZIA_TOKEN_TTL', 120), // s — scoped Core access
        // Per-invocation ceiling on function→Core broker (context.mozia) calls. Bounds the DB/worker
        // amplification one authorized invocation can drive; over-budget calls fail terminally.
        'max_broker_calls' => (int) env('MOZIA_FUNCTIONS_MAX_BROKER_CALLS', 200),
        // Cumulative broker response bytes per invocation (bounds DB read amplification).
        'max_broker_bytes' => (int) env('MOZIA_FUNCTIONS_MAX_BROKER_BYTES', 4194304), // 4 MiB
        // Min secret length so EVERY stored secret is redactable from logs (the redactor floors at 4).
        'min_secret_bytes' => (int) env('MOZIA_FUNCTIONS_MIN_SECRET_BYTES', 4),
        // Max function-target lifecycle hooks fanned out from one write (× max_depth bounds the chain).
        'max_lifecycle_fanout' => (int) env('MOZIA_FUNCTIONS_MAX_LIFECYCLE_FANOUT', 10),
        'sync_max_wait_ms' => (int) env('MOZIA_FUNCTIONS_SYNC_MAX_WAIT_MS', 30000),
        'dispatch_schedule' => (bool) env('MOZIA_FUNCTIONS_DISPATCH_SCHEDULE', true),
        'max_attempts' => (int) env('MOZIA_FUNCTIONS_MAX_ATTEMPTS', 3), // transient isolation errors only
        'base_backoff' => (int) env('MOZIA_FUNCTIONS_BASE_BACKOFF', 10),
        'max_backoff' => (int) env('MOZIA_FUNCTIONS_MAX_BACKOFF', 600),
        'history_retention_days' => (int) env('MOZIA_FUNCTIONS_HISTORY_RETENTION_DAYS', 30),
    ],

    'cloud_code' => [
        'default_timeout' => 30,
        'default_memory_limit' => 128,
        'max_timeout' => 300,
        'max_memory_limit' => 512,
    ],

    'devtools' => [
        'enabled' => (bool) env('MOZIA_DEVTOOLS_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Search
    |--------------------------------------------------------------------------
    |
    | The record ACL is applied after the SQL count, so an exact result total means
    | scanning every match. Above this many matches the endpoint reports a null total
    | rather than a count that includes records the caller may not read.
    |
    */
    /*
     * REL-09B / D3: bounds on `$regex` in record queries. A pattern longer than max_length,
     * or one outside the portable subset (backreferences among it), is refused with 422. A
     * read that carries a `$regex` runs under the engine's statement limit of timeout_ms
     * (statement_timeout, max_execution_time, max_statement_time) and answers 422 when it is
     * reached; the setting never outlives that read.
     */
    'query' => [
        'regex' => [
            'max_length' => (int) env('MOZIA_QUERY_REGEX_MAX_LENGTH', 256),
            'timeout_ms' => (int) env('MOZIA_QUERY_REGEX_TIMEOUT_MS', 2000),
        ],
    ],

    /*
     * Not read by anything since 1.1.2 (A1). Search used to stop counting above this many
     * matches; it now decides membership, the count and the page in one SQL query over
     * exactly what the caller may see, so `meta.total` is always exact and there is no
     * scan budget to configure. The key is kept so existing configuration keeps loading;
     * setting it has no effect.
     */
    'search' => [
        'max_exact_total' => env('MOZIA_SEARCH_MAX_EXACT_TOTAL', 1000),
    ],

    'realtime' => [
        /*
         * Whether this deployment claims realtime.
         *
         * null (the default) means "derive it": realtime is served when the broadcast
         * connection can actually reach a client, and refused with a clear reason when
         * it cannot. Set it to true on a deployment that is supposed to have realtime --
         * `php artisan mozia:deployment-check` then fails if the transport is missing,
         * rather than letting every client subscribe to silence. Set it to false to
         * state plainly that this install does not do realtime, which is the right
         * answer for shared hosting.
         */
        'enabled' => env('MOZIA_REALTIME_ENABLED') === null
            ? null
            : filter_var(env('MOZIA_REALTIME_ENABLED'), FILTER_VALIDATE_BOOL),

        'max_payload_bytes' => (int) env('MOZIA_REALTIME_MAX_PAYLOAD_BYTES', 102400), // 100KB
        'event_dedup_ttl' => (int) env('MOZIA_REALTIME_EVENT_DEDUP_TTL', 300), // seconds; outlasts queue retry_after (90) + job backoff (5+10+15)
        'max_subscriptions_per_connection' => (int) env('MOZIA_REALTIME_MAX_SUBSCRIPTIONS_PER_CONNECTION', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hosted Mode
    |--------------------------------------------------------------------------
    |
    | Set MOZIA_HOSTED=true for the multi-tenant hosted distribution. In hosted
    | mode the application refuses to boot unless the private cloud package is
    | installed and providing real quota enforcement and billing, so a build
    | that silently lost the private package fails closed instead of serving
    | tenants with no quota ceiling.
    |
    */

    'hosted' => (bool) env('MOZIA_HOSTED', false),

    /*
    |--------------------------------------------------------------------------
    | Dashboard registration (REL-05)
    |--------------------------------------------------------------------------
    |
    | Public sign-up for DASHBOARD accounts -- the people who operate this server and
    | create apps on it. Off unless a deployment turns it on: with it open, anyone who
    | can reach /register gets an account and the right to create apps here. The first
    | administrator is created with `php artisan mozia:bootstrap-admin`, and further
    | dashboard users by an administrator or with registration deliberately enabled.
    |
    | This has nothing to do with APP users (the end users of an app built on Mozia),
    | whose sign-up is governed per app by its keys and collection permissions.
    |
    */
    'registration' => [
        'enabled' => (bool) env('MOZIA_REGISTRATION_ENABLED', false),
        'per_minute' => (int) env('MOZIA_REGISTRATION_PER_MINUTE', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention (REL-07B)
    |--------------------------------------------------------------------------
    |
    | How long disposable rows are kept before `php artisan mozia:prune` may delete them.
    | Every period is UNSET by default: an unset category is never pruned. Nothing runs on
    | its own either -- `schedule` must be turned on, and then routes/console.php schedules
    | mozia:prune and Laravel's own pruning daily, without overlap. Record data, record
    | version history and analytics are not prunable here at all.
    |
    | See docs/operations/RETENTION.md for what each category holds and the recommended
    | periods awaiting owner approval.
    |
    */
    'retention' => [
        'schedule' => filter_var(env('MOZIA_RETENTION_SCHEDULE', false), FILTER_VALIDATE_BOOL),
        'batch_size' => (int) env('MOZIA_RETENTION_BATCH_SIZE', 1000),
        'max_batches' => (int) env('MOZIA_RETENTION_MAX_BATCHES', 100),

        // Operational request logs (method, path, status, timing, redacted bodies), by age.
        'api_request_logs_days' => env('MOZIA_RETENTION_API_REQUEST_LOGS_DAYS'),
        // App sessions, this long after they expired.
        'expired_app_sessions_grace_days' => env('MOZIA_RETENTION_EXPIRED_APP_SESSIONS_GRACE_DAYS'),
        // App email-verification and password-reset tokens, this long after they expired.
        'expired_app_tokens_grace_days' => env('MOZIA_RETENTION_EXPIRED_APP_TOKENS_GRACE_DAYS'),
        // Laravel's failed_jobs (queue:prune-failed) and expired Sanctum tokens
        // (sanctum:prune-expired), in hours. Only used by the schedule.
        'failed_jobs_hours' => env('MOZIA_RETENTION_FAILED_JOBS_HOURS'),
        'expired_sanctum_tokens_hours' => env('MOZIA_RETENTION_EXPIRED_SANCTUM_TOKENS_HOURS'),
    ],

    /*
     * REL-08: backup and restore. The client tools must match or be newer than the server's
     * version (PostgreSQL: its major; MySQL and MariaDB: its series); point these at their
     * directory when they are not on PATH. MySQL needs Oracle's mysqldump and mysql (MariaDB's
     * tools are not a supported MySQL client); MariaDB needs mariadb-dump and mariadb.
     */
    'backup' => [
        'pg_bin_dir' => env('MOZIA_PG_BIN_DIR', ''),
        'mysql_bin_dir' => env('MOZIA_MYSQL_BIN_DIR', ''),
        'mariadb_bin_dir' => env('MOZIA_MARIADB_BIN_DIR', ''),
    ],

    /*
     * Lifetime, in whole days (at least 1), of a token minted by `POST /api/cli/token`
     * for mozia-cli. It is set per token as `expires_at`, so the global
     * `sanctum.expiration` stays null and other Sanctum tokens are unaffected. Read
     * through App\Support\Security\CliTokens::ttlDays(), which refuses an invalid value.
     */
    'cli_token_ttl_days' => env('MOZIA_CLI_TOKEN_TTL_DAYS', 30),

    /*
     * F5: SDK rate limits for the app API (records, collections, files, realtime,
     * broadcasting auth, push, functions, hooks). See docs/operations/RATE_LIMITS.md.
     *
     * Authenticated requests are counted per verified principal and against an app-wide
     * ceiling. Requests that fail authentication are counted separately, per client
     * address, and never touch an app's authenticated budget.
     */
    'rate_limit' => [
        // Requests per minute for ONE verified principal of an app: an app user, a server
        // key, a dashboard user, or a public client key at one client address. Before F5
        // this was a single bucket for the whole app. Values below 1 fall back to 120.
        'sdk_requests_per_minute' => (int) env('MOZIA_RATE_LIMIT_SDK_REQUESTS', 120),
        // Requests per minute for all authenticated principals of one app together, so a
        // single app cannot monopolise the server. 0 (or less) disables the ceiling.
        'app_requests_per_minute' => (int) env('MOZIA_RATE_LIMIT_APP_REQUESTS', 6000),
        // Requests per minute that fail authentication (no or invalid credentials, unknown
        // app), per client address. It cannot be disabled; values below 1 fall back to 60.
        'unauthenticated_requests_per_minute' => (int) env('MOZIA_RATE_LIMIT_UNAUTHENTICATED_REQUESTS', 60),
        // IPv6 clients share one bucket per network of this prefix length, because an end
        // site is usually handed a whole /64 and could rotate addresses inside it. IPv4
        // clients are bucketed per address. Values outside 1-128 fall back to 64.
        'ipv6_prefix_length' => (int) env('MOZIA_RATE_LIMIT_IPV6_PREFIX', 64),
        'key_prefix' => 'mozia:rate',
    ],

    /*
     * F6 (1.1.1 default: on): an app user's relation to a record they cannot read (the
     * target collection's app-user `read` gate, then the record ACL) is refused exactly
     * like a relation to a missing record: 422 "The {field} relation references missing
     * records in {target}."
     *
     * COMPATIBILITY OVERRIDE -- turning this off REOPENS the vulnerability: an app user can
     * again tell an existing unreadable record from a missing one (identifier oracle) and
     * attach records to parents they cannot read (F3). Use it only as a temporary bridge
     * for an app whose clients must reference records they cannot read, and grant read on
     * the target instead as soon as possible. Per-relation policies belong to 1.2.0.
     *
     * Only "false", "0", "off" or "no" (any case) turns it off; unset, empty or anything
     * else leaves it on. Keys, dashboard users and relations to app_users are unaffected
     * either way. See docs/operations/IDENTIFIER_DISCLOSURE.md.
     */
    'records' => [
        'relation_require_readable' => ! in_array(
            is_string($requireReadable = env('MOZIA_RECORDS_RELATION_REQUIRE_READABLE', true))
                ? strtolower(trim($requireReadable))
                : $requireReadable,
            [false, '0', 'off', 'no'],
            true,
        ),
    ],

];
