# Realtime

::: warning Beta
Realtime is **Beta** in Core 1.0. Delivery is **best effort and at most once**: an event can
be lost, and is never delivered twice. Build on it for live updates, not as a source of
truth — reload from the API when a client reconnects.
:::

## Architecture

Realtime uses a WebSocket transport that speaks the Pusher protocol (Reverb, Soketi or
Pusher). Core issues the channel and authorises the subscription; the client connects to
the transport directly.

The REST endpoints involved:

| Endpoint | Purpose |
| --- | --- |
| `POST /api/apps/{app}/realtime/subscribe` | Register a subscription, returns the channel |
| `POST /api/apps/{app}/broadcasting/auth` | Authorise the socket for that channel |
| `POST /api/apps/{app}/realtime/heartbeat` | Keep the connection registered |
| `POST /api/apps/{app}/realtime/unsubscribe` | Drop one subscription |
| `POST /api/apps/{app}/realtime/disconnect` | Drop the connection |

These routes read `X-Mozia-App-Key` and, for an app user, `X-Mozia-Session-Token`.

## Who receives what

- Subscribing needs read access to the collection. A collection the caller cannot read
  answers `404`, exactly like a collection that does not exist.
- Each channel belongs to one subscriber. Another principal asking to authorise it is
  refused with `403`.
- Access is checked again **for every event, for every subscriber**, when the event is
  sent. A subscriber receives only records it may read, with fields hidden from it removed.
  A session revoked after subscribing stops receiving events.

## Delivery

- A record write queues **one** job per event on the `realtime` queue, after the write's
  database transaction commits. A write that rolls back is never announced.
- That job sends to the transport directly. Nothing goes through the `default` queue.
- If the transport cannot be reached, the job logs `Realtime transport unreachable; event
  dropped.` once, skips the remaining subscribers of that event, and ends. Nothing is
  retried and nothing lands in `failed_jobs`. Events written during an outage are **not**
  delivered later.
- A record write never fails because realtime did: the write has committed before any of
  this runs, and a queue that refuses the job is logged, not reported to the client.

## Setup

1. Run a Pusher-protocol server, for example Reverb (`php artisan reverb:start`, or your
   own process manager).
2. Configure the transport: `BROADCAST_CONNECTION=reverb` with `REVERB_APP_ID`,
   `REVERB_APP_KEY`, `REVERB_APP_SECRET`, `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME`.
3. Run a worker on the realtime queue: `php artisan queue:work --queue=realtime`. The
   Docker image runs one.
4. Point clients at the transport (`reverbKey`, `reverbHost`, `reverbPort`, `reverbSecure`
   in the SDKs).

`php artisan mozia:deployment-check` reports `realtime` `OK` once the transport is
configured.

## What happens without a transport

With `BROADCAST_CONNECTION=log` — the Quick Start default — there is **no transport**, and
that is a supported deployment mode. `mozia:deployment-check` reports:

```
realtime  UNAVAILABLE  This deployment has no realtime transport ...
```

Subscription attempts are refused with **`503`** and the code `REALTIME_UNAVAILABLE`, and
record writes queue no realtime work at all.

## Verification status

| Verified | Where |
| --- | --- |
| Two clients against a running Reverb: authorised delivery, refused subscription, per-recipient record ACL and field redaction, revocation between events, no delivery to a third socket | Local, 1.0.0 release candidate, PHP 8.4 and PostgreSQL 18 (19/19 checks) |
| Transport down, transport absent, realtime queue refusing jobs: writes succeed, no failed jobs | Local, 1.0.0 release candidate |
| The same on PostgreSQL 16 | Core 1.0.0 qualification, PHP 8.2 and 8.4 with PostgreSQL 16, in CI (19/19 checks) |

- The **Flutter** SDK opens the socket before it registers the subscription with Core,
  so with no transport running it reports a transport error (in the 0.2.0 candidate,
  code `REALTIME_TRANSPORT_UNAVAILABLE`, status 0) rather than the REST `503`. It still registers and authorises every channel through Core.
- The **iOS** and **Android** socket clients are implemented in the 0.2.0 candidates,
  not yet released; their live verification against Core 1.0.0 is pending.
- SDK realtime against Core 1.0.0 on PostgreSQL 16 is being re-verified in
  MOZIA-SDK-REMEDIATION-01; see [SDK status](/sdks/#verification).
