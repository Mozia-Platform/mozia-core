import { toast } from 'sonner';
import type {
    ApiRequestLog,
    AppOverviewStats,
    CloudFunction,
    CloudHook,
    Collection,
    FunctionInvocation,
    FunctionRevision,
    Installation,
    IssuedAppKey,
    LifecycleHook,
    LifecycleHookExecution,
    LifecycleHookTestResult,
    MoziaApp,
    MoziaFile,
    MoziaFunction,
    PaginatedResponse,
    PushNotificationSummary,
    PushPayload,
    PushProviderConfig,
    QueryExplainResult,
    QueryParams,
    Record as MoziaRecord,
    RecordVersion,
    WebhookDelivery,
    WebhookSubscription,
} from '@/types';

/** Extracts the XSRF token from cookies for CSRF-protected requests. */
function getCsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/** API error with status code and optional validation errors. */
export class ApiError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors?: Record<string, string[]>,
    ) {
        super(message);
        this.name = 'ApiError';
    }
}

/**
 * Core fetch wrapper with CSRF, JSON handling, and error normalization.
 * All API methods delegate to this function.
 */
async function request<T>(
    url: string,
    options: RequestInit = {},
    showErrorToast = true,
): Promise<T> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-XSRF-TOKEN': getCsrfToken(),
        ...(options.headers as Record<string, string>),
    };

    if (
        options.body &&
        typeof options.body === 'string' &&
        !headers['Content-Type']
    ) {
        headers['Content-Type'] = 'application/json';
    }

    const res = await fetch(url, {
        ...options,
        headers,
        credentials: 'same-origin',
    });

    if (!res.ok) {
        const body = await res.json().catch(() => ({}));
        const message = body.message || `Request failed: ${res.status}`;
        const error = new ApiError(message, res.status, body.errors);

        if (showErrorToast) {
            toast.error(message);
        }

        throw error;
    }

    if (res.status === 204) {
        return undefined as T;
    }

    return res.json();
}

/** Builds an app-scoped API URL. */
function apiUrl(appId: number, path: string): string {
    return `/api/apps/${appId}${path}`;
}

// ---------------------------------------------------------------------------
// Apps
// ---------------------------------------------------------------------------

export const appsApi = {
    /** List all apps for the authenticated user. */
    list: () => request<{ data: MoziaApp[] }>('/api/apps'),

    /** Get a single app by ID. */
    get: (id: number) => request<{ data: MoziaApp }>(`/api/apps/${id}`),

    /**
     * Create a new app. The response carries the app's initial keys with their
     * one-time raw values: a public "Default client key", plus a secret
     * "Server key" only when `with_server_key` is true.
     */
    create: (data: {
        name: string;
        description?: string;
        with_server_key?: boolean;
    }) =>
        request<{ data: MoziaApp & { initial_keys: IssuedAppKey[] } }>(
            '/api/apps',
            {
                method: 'POST',
                body: JSON.stringify(data),
            },
        ),
};

// ---------------------------------------------------------------------------
// App Keys
// ---------------------------------------------------------------------------

/** Response for create/rotate: the raw value is present in this response only. */
type IssuedAppKeyResponse = {
    success?: boolean;
    data: IssuedAppKey & { warning: string };
};

/**
 * Key management. There is deliberately no read/reveal call: a key's value is
 * only ever returned by `create` and `regenerate`, once. Callers render errors
 * inline, so these requests do not raise toasts.
 */
export const appKeysApi = {
    /** Generate a new key. Returns raw_key only once. */
    create: (
        appId: number,
        data: { key_type: string; name?: string; expires_at?: string },
    ) =>
        request<IssuedAppKeyResponse>(
            apiUrl(appId, '/keys'),
            {
                method: 'POST',
                body: JSON.stringify(data),
            },
            false,
        ),

    /** Replace a key: the old one is revoked and the new raw_key returned once. */
    regenerate: (appId: number, keyId: number) =>
        request<IssuedAppKeyResponse>(
            apiUrl(appId, `/keys/${keyId}/regenerate`),
            { method: 'POST' },
            false,
        ),

    /** Revoke a key immediately. */
    revoke: (appId: number, keyId: number) =>
        request<unknown>(
            apiUrl(appId, `/keys/${keyId}/revoke`),
            { method: 'POST' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// App users
// ---------------------------------------------------------------------------

export const appUsersApi = {
    /**
     * Sign an app user out everywhere: revoke every session they hold on the
     * app. They can sign in again. Callers render errors inline.
     */
    revokeSessions: (appId: number, appUserId: number) =>
        request<{
            success: boolean;
            data: { app_user_id: number; revoked_sessions: number };
        }>(
            apiUrl(appId, `/app-users/${appUserId}/sessions/revoke`),
            { method: 'POST' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// Collections
// ---------------------------------------------------------------------------

export const collectionsApi = {
    /** List all collections in an app. */
    list: (appId: number) =>
        request<{ data: Collection[] }>(apiUrl(appId, '/collections')),

    /** Get a single collection. */
    get: (appId: number, id: number) =>
        request<{ data: Collection }>(apiUrl(appId, `/collections/${id}`)),

    /** Create a new collection. */
    create: (appId: number, data: { name: string; schema?: unknown }) =>
        request<{ data: Collection }>(apiUrl(appId, '/collections'), {
            method: 'POST',
            body: JSON.stringify(data),
        }),

    /** Update a collection. */
    update: (appId: number, id: number, data: Partial<Collection>) =>
        request<{ data: Collection }>(apiUrl(appId, `/collections/${id}`), {
            method: 'PUT',
            body: JSON.stringify(data),
        }),
};

// ---------------------------------------------------------------------------
// Records
// ---------------------------------------------------------------------------

export const recordsApi = {
    /**
     * Query records with cursor pagination support.
     * Builds URL search params from a QueryParams object.
     */
    query: (appId: number, collectionId: number, params: QueryParams = {}) => {
        const qs = new URLSearchParams();
        if (params.where) qs.set('where', JSON.stringify(params.where));
        if (params.order) qs.set('order', params.order);
        if (params.limit) qs.set('limit', String(params.limit));
        if (params.skip) qs.set('skip', String(params.skip));
        if (params.cursor) qs.set('cursor', params.cursor);
        const cursorDirection =
            params.cursorDirection ?? params.cursor_direction;
        if (cursorDirection) qs.set('cursorDirection', cursorDirection);
        const includeTotal = params.includeTotal ?? params.include_total;
        if (includeTotal === false) qs.set('includeTotal', 'false');
        const query = qs.toString();
        return request<PaginatedResponse<MoziaRecord>>(
            apiUrl(
                appId,
                `/collections/${collectionId}/records${query ? `?${query}` : ''}`,
            ),
        );
    },

    /** Create a new record in a collection. */
    create: (
        appId: number,
        collectionId: number,
        data: Record<string, unknown>,
    ) =>
        request<{ data: MoziaRecord }>(
            apiUrl(appId, `/collections/${collectionId}/records`),
            {
                method: 'POST',
                body: JSON.stringify({ data }),
            },
        ),

    /** Update a record (PATCH for partial update). */
    patch: (
        appId: number,
        collectionId: number,
        recordId: number,
        data: Record<string, unknown>,
    ) =>
        request<{ data: MoziaRecord }>(
            apiUrl(appId, `/collections/${collectionId}/records/${recordId}`),
            {
                method: 'PATCH',
                body: JSON.stringify({ data }),
            },
        ),

    /** Delete a record. */
    delete: (appId: number, collectionId: number, recordId: number) =>
        request<void>(
            apiUrl(appId, `/collections/${collectionId}/records/${recordId}`),
            { method: 'DELETE' },
        ),
};

// ---------------------------------------------------------------------------
// Files
// ---------------------------------------------------------------------------

export const filesApi = {
    /** List all files for an app. */
    list: (appId: number) =>
        request<{ data: MoziaFile[] }>(apiUrl(appId, '/files')),

    /** Delete a file. */
    delete: (appId: number, fileId: number) =>
        request<void>(apiUrl(appId, `/files/${fileId}`), { method: 'DELETE' }),
};

// ---------------------------------------------------------------------------
// Installations
// ---------------------------------------------------------------------------

export const installationsApi = {
    /** List all push installations. */
    list: (appId: number) =>
        request<{ data: Installation[] }>(apiUrl(appId, '/installations')),

    /** Remove an installation. Callers render errors inline: no toast. */
    remove: (appId: number, installationId: number) =>
        request<unknown>(
            apiUrl(appId, `/installations/${installationId}`),
            { method: 'DELETE' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// App Sessions
// ---------------------------------------------------------------------------

export const appSessionsApi = {
    /** Revoke a session; its user is signed out. Callers render errors inline. */
    revoke: (appId: number, sessionId: number) =>
        request<unknown>(
            apiUrl(appId, `/sessions/${sessionId}/revoke`),
            { method: 'POST' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// Realtime
// ---------------------------------------------------------------------------

export const realtimeApi = {
    /** Create a live-query subscription. */
    subscribe: (
        appId: number,
        collection: string,
        where?: Record<string, unknown>,
        order?: string,
    ) =>
        request<{
            data: {
                subscription_id: string;
                channel: string;
                collection: string;
            };
        }>(apiUrl(appId, '/realtime/subscribe'), {
            method: 'POST',
            body: JSON.stringify({ collection, where, order }),
        }),

    /** Remove a live-query subscription. */
    unsubscribe: (appId: number, collection: string, subscriptionId: string) =>
        request<void>(apiUrl(appId, '/realtime/unsubscribe'), {
            method: 'POST',
            body: JSON.stringify({
                collection,
                subscription_id: subscriptionId,
            }),
        }),
};

// ---------------------------------------------------------------------------
// Push Notifications
// ---------------------------------------------------------------------------

export const pushApi = {
    /** Send a push notification. Errors are shown inline by the compose form, not a toast. */
    send: (appId: number, payload: PushPayload) =>
        request<{
            data: {
                notification_id: number;
                status: string;
                scheduled_at: string | null;
                deliveries: number;
            };
        }>(
            apiUrl(appId, '/push/send'),
            {
                method: 'POST',
                body: JSON.stringify(payload),
            },
            false,
        ),

    /** List recent notifications (history). */
    listNotifications: (appId: number, limit = 25) =>
        request<{ data: PushNotificationSummary[] }>(
            apiUrl(appId, `/push/notifications?limit=${limit}`),
        ),

    /** Fetch one notification with its per-status delivery counts. */
    showNotification: (appId: number, notificationId: number) =>
        request<{ data: PushNotificationSummary }>(
            apiUrl(appId, `/push/notifications/${notificationId}`),
        ),

    /** Cancel a scheduled or in-flight notification's pending deliveries. */
    cancelNotification: (appId: number, notificationId: number) =>
        request<{ data: { cancelled_deliveries: number } }>(
            apiUrl(appId, `/push/notifications/${notificationId}`),
            { method: 'DELETE' },
            false,
        ),

    /** Requeue the failed / ambiguous deliveries of a notification. */
    retryNotification: (appId: number, notificationId: number) =>
        request<{ data: { requeued_deliveries: number } }>(
            apiUrl(appId, `/push/notifications/${notificationId}/retry`),
            { method: 'POST' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// Push provider configuration (Push-02) — write-only secrets
// ---------------------------------------------------------------------------

export const pushProvidersApi = {
    /** List configured providers (presence + non-secret metadata only). */
    list: (appId: number) =>
        request<{ data: PushProviderConfig[] }>(
            apiUrl(appId, '/push/providers'),
        ),

    /**
     * Create or replace a provider configuration. `credentials` is write-only: it is sent here and
     * never returned by any endpoint. Callers render validation errors inline.
     */
    save: (
        appId: number,
        payload: {
            provider: 'fcm' | 'apns';
            environment?: 'sandbox' | 'production';
            metadata: Record<string, string>;
            credentials: Record<string, string>;
        },
    ) =>
        request<{ data: PushProviderConfig }>(
            apiUrl(appId, '/push/providers'),
            { method: 'POST', body: JSON.stringify(payload) },
            false,
        ),

    /** Enable or disable a configured provider. */
    setEnabled: (appId: number, configId: number, enabled: boolean) =>
        request<{ data: PushProviderConfig }>(
            apiUrl(appId, `/push/providers/${configId}`),
            { method: 'PUT', body: JSON.stringify({ enabled }) },
            false,
        ),

    /** Validate a provider's stored credentials (shape / signing only). */
    validate: (appId: number, configId: number) =>
        request<{ data: { validated: boolean; config: PushProviderConfig } }>(
            apiUrl(appId, `/push/providers/${configId}/validate`),
            { method: 'POST' },
            false,
        ),

    /** Remove a provider configuration (and its encrypted credentials). */
    remove: (appId: number, configId: number) =>
        request<{ data: { deleted: boolean } }>(
            apiUrl(appId, `/push/providers/${configId}`),
            { method: 'DELETE' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// Webhooks (Core 1.4.0) — signing secret is revealed once, on create/rotate
// ---------------------------------------------------------------------------

export const webhooksApi = {
    /** List subscriptions (safe metadata only — never the signing secret). */
    list: (appId: number, limit = 100) =>
        request<{ data: WebhookSubscription[]; meta: unknown }>(
            apiUrl(appId, `/webhooks?limit=${limit}`),
        ),

    /**
     * Create a subscription. The response carries the signing secret ONCE — show it to the user
     * immediately and never request it again. Errors are rendered inline by the form.
     */
    create: (
        appId: number,
        payload: {
            name?: string | null;
            url: string;
            events: string[];
            collection_id?: number | null;
        },
    ) =>
        request<{
            data: { subscription: WebhookSubscription; signing_secret: string };
        }>(
            apiUrl(appId, '/webhooks'),
            { method: 'POST', body: JSON.stringify(payload) },
            false,
        ),

    /** Update a subscription's mutable fields (never the secret). */
    update: (
        appId: number,
        webhookId: number,
        payload: Partial<{
            name: string | null;
            url: string;
            events: string[];
            collection_id: number | null;
            enabled: boolean;
        }>,
    ) =>
        request<{ data: WebhookSubscription }>(
            apiUrl(appId, `/webhooks/${webhookId}`),
            { method: 'PATCH', body: JSON.stringify(payload) },
            false,
        ),

    enable: (appId: number, webhookId: number) =>
        request<{ data: WebhookSubscription }>(
            apiUrl(appId, `/webhooks/${webhookId}/enable`),
            { method: 'POST' },
            false,
        ),

    disable: (appId: number, webhookId: number) =>
        request<{ data: WebhookSubscription }>(
            apiUrl(appId, `/webhooks/${webhookId}/disable`),
            { method: 'POST' },
            false,
        ),

    /** Rotate the signing secret. The response carries the new secret ONCE. */
    rotateSecret: (appId: number, webhookId: number) =>
        request<{ data: { signing_secret: string; secret_version: number } }>(
            apiUrl(appId, `/webhooks/${webhookId}/rotate-secret`),
            { method: 'POST' },
            false,
        ),

    remove: (appId: number, webhookId: number) =>
        request<{ success: boolean; message: string }>(
            apiUrl(appId, `/webhooks/${webhookId}`),
            { method: 'DELETE' },
            false,
        ),

    /** Delivery history for a subscription (safe fields only). */
    deliveries: (appId: number, webhookId: number, limit = 50) =>
        request<{ data: WebhookDelivery[]; meta: unknown }>(
            apiUrl(appId, `/webhooks/${webhookId}/deliveries?limit=${limit}`),
        ),

    /** Manually re-queue a failed delivery. */
    retryDelivery: (appId: number, webhookId: number, deliveryId: number) =>
        request<{ data: WebhookDelivery }>(
            apiUrl(
                appId,
                `/webhooks/${webhookId}/deliveries/${deliveryId}/retry`,
            ),
            { method: 'POST' },
            false,
        ),

    /** Send a synthetic, SSRF-checked, signed test delivery. */
    test: (appId: number, webhookId: number) =>
        request<{ data: { delivery: WebhookDelivery } }>(
            apiUrl(appId, `/webhooks/${webhookId}/test`),
            { method: 'POST' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// Lifecycle Hooks (Core 1.5.0) — signing secret is revealed once, on create/rotate
// ---------------------------------------------------------------------------

type LifecycleHookPayload = {
    url: string;
    event: string;
    collection_id?: number | null;
    priority?: number;
    timeout_ms?: number | null;
    transform_allowed?: boolean;
    active?: boolean;
    description?: string | null;
};

export const lifecycleHooksApi = {
    /** List hooks (flat safeMetadata only — never the signing secret). */
    list: (appId: number, limit = 100) =>
        request<{ data: LifecycleHook[]; meta: unknown }>(
            apiUrl(appId, `/lifecycle-hooks?limit=${limit}`),
        ),

    /**
     * Create a hook. The response carries the signing secret ONCE — show it to the user immediately
     * and never request it again. Errors are rendered inline by the form.
     */
    create: (appId: number, payload: LifecycleHookPayload) =>
        request<{ data: { hook: LifecycleHook; secret: string } }>(
            apiUrl(appId, '/lifecycle-hooks'),
            { method: 'POST', body: JSON.stringify(payload) },
            false,
        ),

    /** Update a hook's mutable fields (never the event, never the secret). */
    update: (
        appId: number,
        hookId: number,
        payload: Partial<Omit<LifecycleHookPayload, 'event'>>,
    ) =>
        request<{ data: LifecycleHook }>(
            apiUrl(appId, `/lifecycle-hooks/${hookId}`),
            { method: 'PATCH', body: JSON.stringify(payload) },
            false,
        ),

    activate: (appId: number, hookId: number) =>
        request<{ data: LifecycleHook }>(
            apiUrl(appId, `/lifecycle-hooks/${hookId}/activate`),
            { method: 'POST' },
            false,
        ),

    deactivate: (appId: number, hookId: number) =>
        request<{ data: LifecycleHook }>(
            apiUrl(appId, `/lifecycle-hooks/${hookId}/deactivate`),
            { method: 'POST' },
            false,
        ),

    /** Rotate the signing secret. The response carries the new secret ONCE. */
    rotateSecret: (appId: number, hookId: number) =>
        request<{ data: { secret: string; secret_version: number } }>(
            apiUrl(appId, `/lifecycle-hooks/${hookId}/rotate-secret`),
            { method: 'POST' },
            false,
        ),

    remove: (appId: number, hookId: number) =>
        request<{ success: boolean; message: string }>(
            apiUrl(appId, `/lifecycle-hooks/${hookId}`),
            { method: 'DELETE' },
            false,
        ),

    /** Execution history / diagnostics for a hook (safe fields only). */
    executions: (appId: number, hookId: number, limit = 50) =>
        request<{ data: LifecycleHookExecution[]; meta: unknown }>(
            apiUrl(
                appId,
                `/lifecycle-hooks/${hookId}/executions?limit=${limit}`,
            ),
        ),

    /** Send a synthetic, SSRF-checked, signed test request (records an execution; no record write). */
    test: (appId: number, hookId: number) =>
        request<{ data: { result: LifecycleHookTestResult } }>(
            apiUrl(appId, `/lifecycle-hooks/${hookId}/test`),
            { method: 'POST' },
            false,
        ),
};

// ---------------------------------------------------------------------------
// OSS Functions Runtime (Core 1.6.0) — source and secret values are write-only
// ---------------------------------------------------------------------------

type FunctionConfigPayload = {
    description?: string | null;
    timeout_ms?: number;
    memory_mb?: number;
    max_concurrency?: number;
    invoke_auth?: string[];
    allow_net?: boolean;
    allow_env?: string[];
    env?: Record<string, string>;
};

export const functionsRuntimeApi = {
    /** List functions (safeMetadata only — never source or secret values). */
    list: (appId: number, limit = 100) =>
        request<{ data: MoziaFunction[]; meta: unknown }>(
            apiUrl(appId, `/functions?limit=${limit}`),
        ),

    /** Fetch one function's metadata (active revision digest; no source, no secrets). */
    get: (appId: number, functionId: number) =>
        request<{ data: MoziaFunction }>(
            apiUrl(appId, `/functions/${functionId}`),
        ),

    /** Create a function. Config only — source is deployed separately as a revision. */
    create: (
        appId: number,
        payload: FunctionConfigPayload & { name: string },
    ) =>
        request<{ data: MoziaFunction }>(
            apiUrl(appId, '/functions'),
            { method: 'POST', body: JSON.stringify(payload) },
            false,
        ),

    /** Update a function's mutable config (never the name, never source/secrets). */
    update: (
        appId: number,
        functionId: number,
        payload: FunctionConfigPayload,
    ) =>
        request<{ data: MoziaFunction }>(
            apiUrl(appId, `/functions/${functionId}`),
            { method: 'PATCH', body: JSON.stringify(payload) },
            false,
        ),

    remove: (appId: number, functionId: number) =>
        request<{ success: boolean }>(
            apiUrl(appId, `/functions/${functionId}`),
            { method: 'DELETE' },
            false,
        ),

    /** Deploy a new immutable revision from JS source. Returns the revision digest. */
    deployRevision: (
        appId: number,
        functionId: number,
        payload: { source: string; entrypoint?: string },
    ) =>
        request<{ data: FunctionRevision }>(
            apiUrl(appId, `/functions/${functionId}/revisions`),
            { method: 'POST', body: JSON.stringify(payload) },
            false,
        ),

    /** List a function's revisions (metadata only — never the source bytes). */
    revisions: (appId: number, functionId: number, limit = 50) =>
        request<{ data: FunctionRevision[] }>(
            apiUrl(appId, `/functions/${functionId}/revisions?limit=${limit}`),
        ),

    /** Activate a revision (defaults to the current active one when omitted). */
    activate: (appId: number, functionId: number, revisionId?: number) =>
        request<{ data: MoziaFunction }>(
            apiUrl(appId, `/functions/${functionId}/activate`),
            {
                method: 'POST',
                body: JSON.stringify(
                    revisionId != null ? { revision_id: revisionId } : {},
                ),
            },
            false,
        ),

    deactivate: (appId: number, functionId: number) =>
        request<{ data: MoziaFunction }>(
            apiUrl(appId, `/functions/${functionId}/deactivate`),
            { method: 'POST' },
            false,
        ),

    /** Set a secret (write-only — the value is never returned by any endpoint). */
    setSecret: (
        appId: number,
        functionId: number,
        name: string,
        value: string,
    ) =>
        request<{ data: { name: string; secret_version: number } }>(
            apiUrl(
                appId,
                `/functions/${functionId}/secrets/${encodeURIComponent(name)}`,
            ),
            { method: 'PUT', body: JSON.stringify({ value }) },
            false,
        ),

    deleteSecret: (appId: number, functionId: number, name: string) =>
        request<{ success: boolean }>(
            apiUrl(
                appId,
                `/functions/${functionId}/secrets/${encodeURIComponent(name)}`,
            ),
            { method: 'DELETE' },
            false,
        ),

    /** Invoke a function. A sync call returns the completed invocation with result + logs. */
    invoke: (
        appId: number,
        functionId: number,
        payload: { input?: unknown; mode?: 'sync' | 'async' },
    ) =>
        request<{ data: FunctionInvocation }>(
            apiUrl(appId, `/functions/${functionId}/invoke`),
            { method: 'POST', body: JSON.stringify(payload) },
            false,
        ),

    /** Recent invocations (summaries — no body). */
    invocations: (appId: number, functionId: number, limit = 25) =>
        request<{ data: FunctionInvocation[] }>(
            apiUrl(
                appId,
                `/functions/${functionId}/invocations?limit=${limit}`,
            ),
        ),

    /** One invocation with its bounded, redacted result + logs + error. */
    invocation: (appId: number, functionId: number, invocationId: number) =>
        request<{ data: FunctionInvocation }>(
            apiUrl(
                appId,
                `/functions/${functionId}/invocations/${invocationId}`,
            ),
        ),
};

// ---------------------------------------------------------------------------
// Cloud Functions
// ---------------------------------------------------------------------------

export const functionsApi = {
    /** List all cloud functions. */
    list: (appId: number) =>
        request<{ data: CloudFunction[] }>(apiUrl(appId, '/functions')),

    /** Deploy a new cloud function. */
    create: (
        appId: number,
        data: Pick<CloudFunction, 'name' | 'code'> &
            Partial<
                Pick<CloudFunction, 'runtime' | 'timeout' | 'memory_limit'>
            >,
    ) =>
        request<{ data: CloudFunction }>(apiUrl(appId, '/functions'), {
            method: 'POST',
            body: JSON.stringify(data),
        }),

    /** Invoke a cloud function by name. */
    invoke: (appId: number, name: string, params: Record<string, unknown>) =>
        request<{ data: { result: unknown } }>(
            apiUrl(appId, `/functions/${name}`),
            {
                method: 'POST',
                body: JSON.stringify({ params }),
            },
        ),
};

// ---------------------------------------------------------------------------
// Cloud Hooks
// ---------------------------------------------------------------------------

export const hooksApi = {
    /** List all cloud hooks. */
    list: (appId: number) =>
        request<{ data: CloudHook[] }>(apiUrl(appId, '/hooks')),

    /** Create a new cloud hook. */
    create: (
        appId: number,
        data: Pick<CloudHook, 'collection_id' | 'event_type' | 'function_name'>,
    ) =>
        request<{ data: CloudHook }>(apiUrl(appId, '/hooks'), {
            method: 'POST',
            body: JSON.stringify(data),
        }),

    /** Update a cloud hook. */
    update: (
        appId: number,
        hookId: number,
        data: Partial<
            Pick<
                CloudHook,
                'collection_id' | 'event_type' | 'function_name' | 'active'
            >
        >,
    ) =>
        request<{ data: CloudHook }>(apiUrl(appId, `/hooks/${hookId}`), {
            method: 'PUT',
            body: JSON.stringify(data),
        }),

    /** Delete a cloud hook. */
    delete: (appId: number, hookId: number) =>
        request<void>(apiUrl(appId, `/hooks/${hookId}`), {
            method: 'DELETE',
        }),
};

// ---------------------------------------------------------------------------
// Analytics
// ---------------------------------------------------------------------------

export const analyticsApi = {
    /** Fetch analytics summary for an app. */
    summary: (appId: number) =>
        request<{ data: AppOverviewStats }>(
            apiUrl(appId, '/analytics/summary'),
        ),
};

// ---------------------------------------------------------------------------
// DevTools
// ---------------------------------------------------------------------------

export const devtoolsApi = {
    /** Fetch version history for a specific record (Time Travel). */
    recordVersions: (appId: number, recordId: number) =>
        request<{ data: RecordVersion[] }>(
            apiUrl(appId, `/devtools/record-versions?record_id=${recordId}`),
        ),

    /** Fetch all records for a collection (for Time Travel record selector). */
    recordsByCollection: (appId: number, collectionId: number) =>
        request<{
            data: {
                id: number;
                data: Record<string, unknown>;
                created_at: string;
            }[];
        }>(
            apiUrl(
                appId,
                `/devtools/records-by-collection?collection_id=${collectionId}`,
            ),
        ),

    /** Run EXPLAIN on a query (Query Analyzer). */
    queryExplain: (
        appId: number,
        collectionId: number,
        params: Record<string, unknown>,
    ) =>
        request<{ data: QueryExplainResult }>(
            apiUrl(appId, '/devtools/query/explain'),
            {
                method: 'POST',
                body: JSON.stringify({
                    collection_id: collectionId,
                    ...params,
                }),
            },
        ),

    /** Fetch recent API request logs (API Debugger). */
    apiLogs: (appId: number, limit = 100) =>
        request<{ data: ApiRequestLog[] }>(
            apiUrl(appId, `/devtools/api-logs?limit=${limit}`),
        ),

    /** Replay a previous API request by log ID. */
    replayRequest: (appId: number, logId: number) =>
        request<{
            data: { method: string; endpoint: string; request_body: unknown };
        }>(apiUrl(appId, '/devtools/replay'), {
            method: 'POST',
            body: JSON.stringify({ log_id: logId }),
        }),
};

// Re-export types used by consumers that previously imported from this file
export type { RecordVersion as RecordVersionEntry } from '@/types';
export type { QueryExplainResult } from '@/types';
export type { ApiRequestLog as ApiRequestLogEntry } from '@/types';
