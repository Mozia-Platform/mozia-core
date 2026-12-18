export type CloudFunction = {
    id: number;
    app_id: number;
    name: string;
    runtime: string;
    code: string;
    active: boolean;
    timeout: number;
    memory_limit: number;
    created_at: string;
    updated_at: string;
};

export type CloudHook = {
    id: number;
    app_id: number;
    collection_id: number;
    event_type: 'beforeSave' | 'afterSave' | 'beforeDelete' | 'afterDelete';
    function_name: string;
    active: boolean;
    created_at: string;
    updated_at: string;
};

export type AppUser = {
    id: number;
    app_id: number;
    name: string;
    email: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
};

export type PushPayload = {
    title: string;
    body: string;
    data?: Record<string, unknown>;
    // Targeting is explicit: choose exactly one of these, or set `broadcast`. `user_ids` is the
    // legacy alias for `app_user_ids`.
    installation_ids?: number[];
    app_user_ids?: number[];
    user_ids?: number[];
    channels?: string[];
    /** Send to every device in the app. Required for a broadcast; cannot be combined with a target. */
    broadcast?: boolean;
    // Scheduling + duplicate-submit protection.
    scheduled_at?: string | null;
    idempotency_key?: string;
};

/** Push-02 provider configuration as the API returns it: presence + non-secret metadata only. */
export type PushProviderConfig = {
    id: number;
    provider: 'fcm' | 'apns';
    environment: 'sandbox' | 'production';
    enabled: boolean;
    version: number;
    configured: boolean;
    metadata: Record<string, string>;
    validated_at: string | null;
};

/** One device installation as the masked InstallationResource returns it (no raw token). */
export type PushInstallation = {
    id: number;
    app_id: number;
    device_token_suffix: string | null;
    device_type: string;
    app_user_id: number | null;
    app_user?: { id: number; name: string; email?: string } | null;
    app_version: string | null;
    locale: string | null;
    push_type: 'fcm' | 'apns' | null;
    created_at: string;
    updated_at: string;
};

export type PushNotificationSummary = {
    id: number;
    title: string;
    status: string;
    scheduled_at: string | null;
    created_at: string | null;
    delivery_status_counts?: Record<string, number>;
};

export type PushProviderAvailability = {
    fcm: { configured: boolean; enabled: boolean };
    apns: { configured: boolean; enabled: boolean };
};

export type PushStats = {
    installations_total: number;
    installations_by_push_type: Record<string, number>;
    provider_availability: PushProviderAvailability;
    dispatch_schedule_enabled: boolean;
    delivery_status_counts?: Record<string, number>;
    oldest_pending_at?: string | null;
};

export type PushCan = {
    manageProviders: boolean;
    viewInstallations: boolean;
    manageInstallations: boolean;
    sendPush: boolean;
    viewPush: boolean;
};

// ---------------------------------------------------------------------------
// Webhooks (Core 1.4.0)
// ---------------------------------------------------------------------------

/** A webhook subscription as safeMetadata() returns it — never includes the signing secret. */
export type WebhookSubscription = {
    id: number;
    name: string | null;
    url: string;
    events: string[];
    collection_id: number | null;
    enabled: boolean;
    secret_version: number;
    created_at: string | null;
    updated_at: string | null;
};

/** One delivery attempt record as safeFields() returns it — bounded, redacted, no secret. */
export type WebhookDelivery = {
    id: number;
    event_id: string;
    subscription_id: number;
    status: string;
    attempts: number;
    last_status_code: number | null;
    last_error_code: string | null;
    response_summary: string | null;
    next_attempt_at: string | null;
    last_attempt_at: string | null;
    delivered_at: string | null;
    created_at: string | null;
};

export type WebhookCollectionOption = {
    id: number;
    name: string;
};

export type WebhookCan = {
    manage: boolean;
    read: boolean;
};

// ---------------------------------------------------------------------------
// Lifecycle Hooks (Core 1.5.0)
// ---------------------------------------------------------------------------

/** A lifecycle hook as safeMetadata() returns it — never includes the signing secret. */
export type LifecycleHook = {
    id: number;
    app_id: number;
    collection_id: number | null;
    event: string;
    phase: string;
    url: string;
    active: boolean;
    priority: number;
    timeout_ms: number | null;
    transform_allowed: boolean;
    description: string | null;
    secret_version: number;
    created_at: string | null;
    updated_at: string | null;
};

/** One execution (diagnostics) record — bounded, redacted, no secret or full body. */
export type LifecycleHookExecution = {
    id: number;
    hook_id: number;
    event: string;
    phase: string;
    url: string;
    record_id: number | null;
    outcome: string;
    status_code: number | null;
    duration_ms: number | null;
    attempt: number | null;
    error_reason: string | null;
    correlation_id: string | null;
    created_at: string | null;
};

/** The outcome of a synthetic signed test request (never writes a record). */
export type LifecycleHookTestResult = {
    outcome: string;
    status_code: number | null;
    duration_ms: number | null;
    correlation_id: string | null;
    error_reason: string | null;
    execution_id: number | null;
};

export type LifecycleHookCollectionOption = {
    id: number;
    name: string;
};

export type LifecycleHookCan = {
    manage: boolean;
    read: boolean;
};

// ---------------------------------------------------------------------------
// OSS Functions Runtime (Core 1.6.0)
// ---------------------------------------------------------------------------

/** A function as safeMetadata() returns it — never includes source or secret values. */
export type MoziaFunction = {
    id: number;
    name: string;
    runtime: string;
    description: string | null;
    active: boolean;
    active_revision_id: number | null;
    timeout_ms: number;
    memory_mb: number;
    max_concurrency: number;
    invoke_auth: string[];
    allow_net: boolean;
    allow_env: string[];
    created_at: string | null;
    updated_at: string | null;
};

/** One immutable revision's metadata — never includes the source bytes. */
export type FunctionRevision = {
    id: number;
    revision: number;
    digest: string;
    entrypoint: string;
    size_bytes: number;
    created_at: string | null;
};

/** An invocation summary — bounded, redacted; body (result/logs/error) only in the detail view. */
export type FunctionInvocation = {
    id: number;
    function_id: number;
    revision_id: number | null;
    correlation_id: string;
    mode: string;
    trigger: string;
    status: string;
    attempts: number;
    depth: number;
    duration_ms: number | null;
    exit_code: number | null;
    error_code: string | null;
    truncated: boolean;
    started_at: string | null;
    finished_at: string | null;
    created_at: string | null;
    // Present only in the per-invocation detail (safeView(true)): bounded + redacted.
    result?: unknown;
    logs?: string | null;
    error_message?: string | null;
};

export type FunctionCan = {
    manage: boolean;
    invoke: boolean;
    read: boolean;
};

export type AppOverviewStats = {
    collections_count: number;
    records_count: number;
    files_count: number;
    app_users_count: number;
    installations_count: number;
    cloud_functions_count: number;
};
