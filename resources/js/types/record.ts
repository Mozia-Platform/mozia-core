export type QueryParams = {
    where?: Record<string, unknown>;
    order?: string;
    limit?: number;
    skip?: number;
    cursor?: string;
    cursorDirection?: 'after' | 'before';
    includeTotal?: boolean;
    cursor_direction?: 'after' | 'before';
    include_total?: boolean;
};

export type PaginatedResponse<T> = {
    data: T[];
    meta: {
        total: number;
        limit: number;
        skip: number;
        next_cursor?: string | null;
        prev_cursor?: string | null;
    };
};
