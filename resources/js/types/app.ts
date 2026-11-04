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
    user_ids?: number[];
    channels?: string[];
};

export type AppOverviewStats = {
    collections_count: number;
    records_count: number;
    files_count: number;
    app_users_count: number;
    installations_count: number;
    cloud_functions_count: number;
};
