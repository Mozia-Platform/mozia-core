import { useCallback, useState } from 'react';
import type { PaginatedResponse, QueryParams } from '@/types';

type CursorState = {
    cursor: string | null;
    direction: 'after' | 'before';
};

/**
 * Manages cursor-based pagination state for record tables.
 * Tracks cursor history for back-navigation and provides helpers
 * to build QueryParams for the next/previous page.
 */
export function useCursorPagination() {
    const [cursors, setCursors] = useState<CursorState>({
        cursor: null,
        direction: 'after',
    });
    const [history, setHistory] = useState<string[]>([]);

    /** Navigate to next page using the next_cursor from API response. */
    const goNext = useCallback(
        (nextCursor: string) => {
            if (cursors.cursor) {
                setHistory((prev) => [...prev, cursors.cursor!]);
            }
            setCursors({ cursor: nextCursor, direction: 'after' });
        },
        [cursors.cursor],
    );

    /** Navigate to previous page using cursor history. */
    const goPrev = useCallback(() => {
        const prev = [...history];
        const lastCursor = prev.pop() ?? null;
        setHistory(prev);
        setCursors({
            cursor: lastCursor,
            direction: lastCursor ? 'after' : 'after',
        });
    }, [history]);

    /** Reset pagination to the first page. */
    const reset = useCallback(() => {
        setCursors({ cursor: null, direction: 'after' });
        setHistory([]);
    }, []);

    /** Build QueryParams with current cursor state. */
    const getParams = useCallback(
        (base: QueryParams = {}): QueryParams => {
            const params = { ...base };
            if (cursors.cursor) {
                params.cursor = cursors.cursor;
                params.cursorDirection = cursors.direction;
            }
            return params;
        },
        [cursors],
    );

    /** Extract pagination info from an API response. */
    const getPaginationInfo = useCallback(
        (meta: PaginatedResponse<unknown>['meta']) => ({
            hasNext: !!meta.next_cursor,
            hasPrev: history.length > 0 || !!cursors.cursor,
            nextCursor: meta.next_cursor ?? null,
            total: meta.total,
        }),
        [history.length, cursors.cursor],
    );

    return {
        cursors,
        goNext,
        goPrev,
        reset,
        getParams,
        getPaginationInfo,
        hasHistory: history.length > 0,
    };
}
