# Realtime

::: danger Not release-verified
Realtime **delivery** has not completed release verification. What has been verified is
that a deployment without a transport **refuses clearly** rather than failing silently.
Do not build on realtime expecting production guarantees yet.
:::

## Architecture

Realtime uses a WebSocket transport (Reverb / Pusher protocol). Core issues the channel
and authorises the subscription; the client connects to the transport directly.

The REST endpoints involved:

| Endpoint | Purpose |
| --- | --- |
| `POST /api/apps/{app}/realtime/subscribe` | Register a subscription, returns the channel |
| `POST /api/apps/{app}/broadcasting/auth` | Authorise the socket for that channel |
| `POST /api/apps/{app}/realtime/heartbeat` | Keep the connection registered |
| `POST /api/apps/{app}/realtime/unsubscribe` | Drop one subscription |
| `POST /api/apps/{app}/realtime/disconnect` | Drop the connection |

## Setup

Realtime needs a broadcast transport. With `BROADCAST_CONNECTION=log` — the Quick Start
default — there is **no transport**, and that is a supported deployment mode.

Configure a Reverb-compatible server and point the client at it (`reverbKey`,
`reverbHost`, `reverbPort`, `reverbSecure` in the SDKs).

## What happens without a transport

`php artisan mozia:deployment-check` reports:

```
realtime  UNAVAILABLE  This deployment has no realtime transport ...
                       Subscriptions are refused with 503 REALTIME_UNAVAILABLE.
```

Subscription attempts are refused with **`503`** and the code `REALTIME_UNAVAILABLE`,
carrying a reason. That refusal path **is** verified: the failure is loud, not a silent
drop.

## Verification limits

- **Delivery of events from a live transport is NOT verified.** No release testing has
  exercised a running Reverb server end to end.
- The **Flutter** SDK surfaces realtime failures as a transport exception rather than the
  REST `503` contract, because it dials the socket directly instead of asking Core.
- The native **iOS** and **Android** SDKs have no verified realtime behaviour.

Treat realtime as preview functionality.
