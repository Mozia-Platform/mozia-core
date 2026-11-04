// Real WebSocket client for the QA-01 integration suite.
//
// Reverb speaks the Pusher protocol, which is the protocol the Mozia SDKs speak, so this
// probe uses `pusher-js` -- already a dependency of the dashboard -- rather than a
// hand-rolled frame writer. It performs one scenario and prints a single JSON object on
// stdout; the Pest test owns the assertions.
//
// Scenario (--mode=authorized):
//   connect -> subscribe to the private channel issued by /realtime/subscribe
//           -> the SDK's custom authorizer signs it through /broadcasting/auth
//           -> wait for a record event
//
// Scenario (--mode=unauthorized):
//   the same, but presenting a connection id and credential that do not own the
//   subscription. Subscription must be refused and no event may arrive.

import Pusher from 'pusher-js';

const args = Object.fromEntries(
    process.argv.slice(2).map((a) => {
        const [k, ...rest] = a.replace(/^--/, '').split('=');
        return [k, rest.join('=')];
    }),
);

const {
    key,
    host,
    port,
    channel,
    authEndpoint,
    appKey,
    connectionId,
    mode = 'authorized',
    timeout = '20000',
} = args;

const result = {
    mode,
    connected: false,
    subscribed: false,
    subscriptionError: null,
    events: [],
};

const finish = (code) => {
    process.stdout.write(JSON.stringify(result));
    process.exit(code);
};

Pusher.logToConsole = false;

const pusher = new Pusher(key, {
    wsHost: host,
    wsPort: Number(port),
    wssPort: Number(port),
    forceTLS: false,
    enabledTransports: ['ws'],
    disableStats: true,
    cluster: 'mt1',
    authorizer: (ch) => ({
        authorize: async (socketId, callback) => {
            try {
                const response = await fetch(authEndpoint, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Mozia-App-Key': appKey,
                        'X-Connection-Id': connectionId,
                    },
                    body: JSON.stringify({ socket_id: socketId, channel_name: ch.name }),
                });

                if (!response.ok) {
                    callback(new Error(`auth endpoint returned ${response.status}`), null);
                    return;
                }

                callback(null, await response.json());
            } catch (error) {
                callback(error, null);
            }
        },
    }),
});

pusher.connection.bind('connected', () => {
    result.connected = true;
});

pusher.connection.bind('error', (error) => {
    result.connectionError = String(error?.error?.data?.message ?? error?.message ?? error);
});

const subscription = pusher.subscribe(channel);

subscription.bind('pusher:subscription_succeeded', () => {
    result.subscribed = true;
});

subscription.bind('pusher:subscription_error', (error) => {
    result.subscriptionError = String(error?.status ?? error?.error ?? error ?? 'unknown');
});

// Any event on the channel counts; the test says which it expected.
subscription.bind_global((eventName, data) => {
    if (eventName.startsWith('pusher:') || eventName.startsWith('pusher_internal:')) {
        return;
    }
    result.events.push({ event: eventName, data });
});

// Hard cap. A probe that hangs is a CI job that hangs.
setTimeout(() => finish(0), Number(timeout));
