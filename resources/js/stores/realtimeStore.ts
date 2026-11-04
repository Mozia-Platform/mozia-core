import { create } from 'zustand';
import type { RealtimeEvent, RealtimeSubscription } from '@/types';

type RealtimeState = {
    /** Live events received from subscriptions, newest first. */
    events: RealtimeEvent[];
    /** Active subscription metadata. */
    subscriptions: Map<string, RealtimeSubscription>;
    /** Maximum number of events to retain in memory. */
    maxEvents: number;

    addEvent: (event: RealtimeEvent) => void;
    /** Batch-add multiple events (e.g. on reconnect). */
    addEvents: (events: RealtimeEvent[]) => void;
    clearEvents: () => void;
    /** Clear events for a specific collection only. */
    clearCollectionEvents: (collectionId: number) => void;

    addSubscription: (sub: RealtimeSubscription) => void;
    removeSubscription: (id: string) => void;
    clearSubscriptions: () => void;

    /** Number of events by type for quick stats. */
    getEventCounts: () => Record<string, number>;
};

export const useRealtimeStore = create<RealtimeState>((set, get) => ({
    events: [],
    subscriptions: new Map(),
    maxEvents: 500,

    addEvent: (event) =>
        set((state) => ({
            events: [event, ...state.events].slice(0, state.maxEvents),
        })),

    addEvents: (events) =>
        set((state) => ({
            events: [...events, ...state.events].slice(0, state.maxEvents),
        })),

    clearEvents: () => set({ events: [] }),

    clearCollectionEvents: (collectionId) =>
        set((state) => ({
            events: state.events.filter(
                (e) => e.collection_id !== collectionId,
            ),
        })),

    addSubscription: (sub) =>
        set((state) => {
            const next = new Map(state.subscriptions);
            next.set(sub.id, sub);
            return { subscriptions: next };
        }),

    removeSubscription: (id) =>
        set((state) => {
            const next = new Map(state.subscriptions);
            next.delete(id);
            return { subscriptions: next };
        }),

    clearSubscriptions: () => set({ subscriptions: new Map() }),

    getEventCounts: () => {
        const counts: Record<string, number> = {};
        for (const event of get().events) {
            counts[event.type] = (counts[event.type] ?? 0) + 1;
        }
        return counts;
    },
}));
