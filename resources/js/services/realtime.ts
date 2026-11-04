import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

let echoInstance: Echo<'pusher'> | null = null;

/**
 * Returns the singleton Laravel Echo instance configured for Pusher/Reverb.
 * Creates the instance on first call and reuses it for subsequent calls.
 * Reads connection config from VITE_REVERB_* environment variables.
 */
export function getEcho(): Echo<'pusher'> {
    if (echoInstance) return echoInstance;

    if (typeof window !== 'undefined') {
        (window as unknown as Record<string, unknown>).Pusher = Pusher;
    }

    echoInstance = new Echo({
        broadcaster: 'pusher',
        key: import.meta.env.VITE_REVERB_APP_KEY ?? 'mozia',
        wsHost: import.meta.env.VITE_REVERB_HOST ?? window.location.hostname,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 6001,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 6001,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'http') === 'https',
        enabledTransports: ['ws', 'wss'],
        disableStats: true,
    });

    return echoInstance;
}

/**
 * Subscribe to realtime record events on a specific collection channel.
 * Listens for record.created, record.updated, and record.deleted events
 * on the private channel `apps.{appId}.collections.{collectionId}`.
 *
 * @param appId - The app ID
 * @param collectionId - The collection to listen on
 * @param callback - Called with (eventType, eventData) for each event
 * @returns Unsubscribe function — call to leave the channel
 */
export function subscribeToChannel(
    appId: number,
    collectionId: number,
    callback: (event: string, data: unknown) => void,
): () => void {
    const echo = getEcho();
    const channelName = `apps.${appId}.collections.${collectionId}`;

    const channel = echo.private(channelName);

    channel
        .listen('.record.created', (data: unknown) =>
            callback('record.created', data),
        )
        .listen('.record.updated', (data: unknown) =>
            callback('record.updated', data),
        )
        .listen('.record.deleted', (data: unknown) =>
            callback('record.deleted', data),
        );

    return () => {
        echo.leave(channelName);
    };
}
