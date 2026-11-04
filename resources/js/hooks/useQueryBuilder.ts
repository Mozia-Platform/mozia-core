import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import { recordsApi } from '@/services/api';
import type { QueryParams } from '@/types';

type QueryState = {
    loading: boolean;
    data: unknown[] | null;
    meta: Record<string, unknown> | null;
    error: string | null;
};

/**
 * Hook for executing Parse-style queries against a collection.
 * Manages loading/error/data state and supports cursor pagination.
 * Shows toast notifications on errors automatically.
 *
 * @param appId - The app containing the collection
 * @param collectionId - The target collection to query
 * @returns State object with loading, data, meta, error, and execute function
 */
export function useQueryBuilder(appId: number, collectionId: number) {
    const [state, setState] = useState<QueryState>({
        loading: false,
        data: null,
        meta: null,
        error: null,
    });

    const execute = useCallback(
        async (params: QueryParams) => {
            setState((s) => ({ ...s, loading: true, error: null }));
            try {
                const res = await recordsApi.query(appId, collectionId, params);
                setState({
                    loading: false,
                    data: res.data,
                    meta: res.meta as unknown as Record<string, unknown>,
                    error: null,
                });
                return res;
            } catch (err) {
                const msg = err instanceof Error ? err.message : 'Query failed';
                setState((s) => ({
                    ...s,
                    loading: false,
                    error: msg,
                }));
                toast.error(msg);
                return null;
            }
        },
        [appId, collectionId],
    );

    return { ...state, execute };
}
