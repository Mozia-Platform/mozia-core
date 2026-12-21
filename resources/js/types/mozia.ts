export type MoziaApp = {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    owner_id: number;
    owner?: {
        id: number;
        name: string;
        email: string;
    };
    users_count?: number;
    collections_count?: number;
    records_count?: number;
    files_count?: number;
    created_at: string;
    updated_at: string;
};

/**
 * Per-collection access policy (Core 1.7.0+, BETA). A child collection derives its read
 * access from a parent record. `null`/absent means the collection does not inherit. Only
 * disclosed to callers who may change the collection.
 */
export type AccessPolicy = {
    version: 1;
    parent?: {
        /** A required relation field (mode 'one') on this collection, pointing at the parent. */
        field: string;
        collection_id?: number;
        /** The access on the parent a caller needs to create a child. */
        create_child?: 'read' | 'write' | 'acl';
        /** Whether a client-sent child read ACL is rejected or narrows the inherited one. */
        child_read_acl?: 'reject' | 'narrow';
    };
    author?: {
        /** Expose the server-assigned author to readers. */
        expose?: boolean;
        /** A relation field on this collection targeting app_users; the server assigns it. */
        field?: string;
    };
};

export type Collection = {
    id: number;
    app_id: number;
    name: string;
    schema: CollectionSchema | null;
    /** Security configuration; present only when the viewer may change the collection. */
    access_policy?: AccessPolicy | null;
    app_user_permissions?: unknown;
    public_key_permissions?: unknown;
    records_count?: number;
    created_at: string;
    updated_at: string;
};

export type CollectionSchema = {
    fields?: CollectionField[];
};

export type CollectionField = {
    name: string;
    type: string;
    required?: boolean;
    indexed?: boolean;
    target_collection?: string | null;
    mode?: 'one' | 'many' | null;
    /**
     * A delete rule stored before Core 1.1.2 (restrict, nullify or
     * cascade). Read-only: it can be kept unchanged or removed, never
     * set. Every stored value is enforced as restrict.
     */
    readonly on_delete?: string | null;
};

export type MoziaRecord = {
    id: number;
    app_id: number;
    collection_id: number;
    data: { [key: string]: unknown };
    /** Management detail: absent unless the viewer may change the ACL. */
    acl?: RecordAcl | null;
    created_at: string;
    updated_at: string;
};

/** @deprecated Use MoziaRecord instead to avoid conflict with TypeScript's built-in Record utility type. */
export type { MoziaRecord as Record };

/**
 * A principal is named by the key for its own id space: `app_users` holds
 * app_users.id, `dashboard_users` holds users.id. Those sequences overlap, so the
 * legacy bare `users` key cannot say which person it meant and grants nobody —
 * entries still carrying it have to be rewritten to an explicit key.
 */
export type RecordAcl = {
    read?: {
        /** @deprecated Ambiguous; grants nobody. Use app_users or dashboard_users. */
        users?: number[];
        app_users?: number[];
        dashboard_users?: number[];
        roles?: string[];
        public?: boolean;
    };
    write?: {
        /** @deprecated Ambiguous; grants nobody. Use app_users or dashboard_users. */
        users?: number[];
        app_users?: number[];
        dashboard_users?: number[];
        roles?: string[];
    };
    field_access?: {
        hidden_fields?: RecordFieldAccess;
        readonly_fields?: RecordFieldAccess;
    };
};

export type RecordFieldAccess = {
    roles?: { [role: string]: string[] };
    /** @deprecated Ambiguous; applies to nobody. Use app_users or dashboard_users. */
    users?: { [userId: string]: string[] };
    app_users?: { [appUserId: string]: string[] };
    dashboard_users?: { [userId: string]: string[] };
};

export type MoziaFile = {
    id: number;
    app_id: number;
    user_id: number;
    filename: string;
    mime_type: string;
    size: number;
    user?: {
        id: number;
        name: string;
    };
    created_at: string;
    updated_at: string;
};

export type ApiKey = {
    id: number;
    app_id: number;
    key: string;
    type: 'read' | 'write' | 'admin';
    scopes: string[] | null;
    expires_at: string | null;
    is_expired: boolean;
    created_at: string;
    updated_at: string;
};

export type AppRole = {
    id: number;
    app_id: number;
    name: string;
    slug: string;
    permissions: { [key: string]: boolean };
    is_system: boolean;
    created_at: string;
    updated_at: string;
};

export type PermissionGroup = {
    [category: string]: {
        [permission: string]: string;
    };
};

export type AppKeyStatus = 'active' | 'expired' | 'revoked';

/**
 * Key metadata as the dashboard sees it. The secret value is never part of
 * this shape: it is returned exactly once, as `raw_key`, when a key is
 * created or rotated (see IssuedAppKey).
 */
export type AppKey = {
    id: number;
    app_id: number;
    /** Null for legacy keys created before keys could be named. */
    name: string | null;
    key_type: string;
    key_type_label: string;
    key_type_description: string;
    /** Non-secret fingerprint such as "mz_rest_…9c1e"; null for very old keys. */
    key_hint: string | null;
    is_secret: boolean;
    is_master: boolean;
    /** True only for the application id, which is metadata, not a credential. */
    is_identifier: boolean;
    /** Dashboard management key (admin/read/write) rather than an SDK key. */
    is_dashboard_key?: boolean;
    /** False for legacy keys whose plaintext is still stored server-side. */
    hash_only: boolean;
    scopes: string[] | null;
    expires_at: string | null;
    is_expired: boolean;
    is_revoked: boolean;
    is_active: boolean;
    status: AppKeyStatus;
    last_used_at: string | null;
    revoked_at: string | null;
    created_at: string;
    updated_at: string;
};

/** A key together with its one-time raw value, as returned on create/rotate. */
export type IssuedAppKey = {
    key: AppKey;
    raw_key: string;
};

export type AppSession = {
    id: number;
    app_id: number;
    app_user_id: number;
    app_user?: {
        id: number;
        name: string;
        email?: string;
    };
    device_info: {
        device_name?: string;
        os?: string;
        browser?: string;
    } | null;
    ip_address: string | null;
    last_active_at: string | null;
    expires_at: string | null;
    is_active: boolean;
    created_at: string;
    updated_at: string;
};

export type Installation = {
    id: number;
    app_id: number;
    device_token: string;
    device_type: string;
    app_user_id: number | null;
    app_user?: {
        id: number;
        name: string;
        email?: string;
    } | null;
    app_version: string | null;
    locale: string | null;
    push_type: string | null;
    created_at: string;
    updated_at: string;
};

export type Analytic = {
    id: number;
    app_id: number;
    event: string;
    payload: { [key: string]: unknown } | null;
    created_at: string;
};

export type EventCounts = {
    [event: string]: number;
};

export type RecordVersion = {
    id: number;
    record_id: number;
    collection_id: number;
    app_id: number;
    data: Record<string, unknown> | null;
    operation: 'created' | 'updated' | 'deleted';
    actor_id: number | null;
    created_at: string;
};

export type QueryExplainResult = {
    sql: string;
    bindings: unknown[];
    explain: Record<string, unknown>[];
    index_used: string;
    cost: number;
    rows_examined: number;
    conditions_count: number;
};

export type ApiRequestLog = {
    id: number;
    app_id: number;
    method: string;
    endpoint: string;
    status_code: number;
    duration_ms: number;
    request_headers: Record<string, string> | null;
    request_body: Record<string, unknown> | null;
    response_body: Record<string, unknown> | null;
    ip_address: string | null;
    created_at: string;
};
