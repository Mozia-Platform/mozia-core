export type RealtimeSubscription = {
    id: string;
    app_id: number;
    collection_id: number;
    connection_id: string;
    query_conditions: QueryCondition[];
    created_at: string;
};

export type QueryCondition = {
    field: string;
    operator: string;
    value: unknown;
};

export type RealtimeEvent = {
    type: 'record.created' | 'record.updated' | 'record.deleted';
    collection_id: number;
    record: {
        id: number;
        data: Record<string, unknown>;
        acl: Record<string, unknown> | null;
        created_at: string;
        updated_at: string;
    };
    timestamp: string;
    subscription_id: string;
};

export type RealtimeConnection = {
    id: string;
    principal_type: string;
    app_user_id: number | null;
    connected_at: string;
};
