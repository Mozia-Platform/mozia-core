import { useCallback, useEffect, useRef } from 'react';
import { subscribeToChannel } from '@/services/realtime';
import { useRealtimeStore } from '@/stores/realtimeStore';
import type { RealtimeEvent } from '@/types';

/**
 * Hook to subscribe to realtime record events for a specific collection.
 * Manages the WebSocket subscription lifecycle and pipes events into the
 * Zustand realtime store for global access.
 *
 * @param appId - The app ID to subscribe under
 * @param collectionId - The collection ID to listen for changes on
 * @param enabled - Whether the subscription should be active (default: true)
 * @returns Object with events array, clearEvents, and disconnect functions
 */
export function useRealtime(
    appId: number | null,
    collectionId: number | null,
    enabled = true,
) {
    const addEvent = useRealtimeStore((s) => s.addEvent);
    const events = useRealtimeStore((s) => s.events);
    const clearEvents = useRealtimeStore((s) => s.clearEvents);
    const unsubRef = useRef<(() => void) | null>(null);

    useEffect(() => {
        if (!enabled || !appId || !collectionId) return;

        unsubRef.current = subscribeToChannel(
            appId,
            collectionId,
            (eventType, data) => {
                addEvent(data as RealtimeEvent);
            },
        );

        return () => {
            unsubRef.current?.();
            unsubRef.current = null;
        };
    }, [appId, collectionId, enabled, addEvent]);

    const disconnect = useCallback(() => {
        unsubRef.current?.();
        unsubRef.current = null;
    }, []);

    return { events, clearEvents, disconnect };
}
