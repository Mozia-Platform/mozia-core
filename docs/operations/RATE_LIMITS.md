# SDK rate limits

How Mozia Core limits requests to the app API, how to size the limits, and what the proxy
in front of it must do. This covers the SDK routes: records, collections, files, realtime
(subscribe, unsubscribe, heartbeat, disconnect), broadcasting auth, push, cloud functions
and hooks, and devtools. The app-auth routes (signup, login, social login, forgot and
reset password, email verification) have their own fixed limits and are unchanged.

## The policy

Every SDK request is counted in exactly one of two places, decided **after** the server
has checked its credentials:

| Request | Bucket | Limit (per minute) |
|---|---|---|
| Signed-in app user (`X-Mozia-Session-Token`) | that app user, all of their sessions together | `MOZIA_RATE_LIMIT_SDK_REQUESTS` (120) |
| Server key (secret key types: REST, master, admin, read, write, file, webhook) | that key, from any address | `MOZIA_RATE_LIMIT_SDK_REQUESTS` (120) |
| Public client key (JavaScript, client, .NET) | that key **and** client address | `MOZIA_RATE_LIMIT_SDK_REQUESTS` (120) |
| Dashboard user (Sanctum) | that dashboard user, within the app | `MOZIA_RATE_LIMIT_SDK_REQUESTS` (120) |
| …and every authenticated request above, also | the whole app | `MOZIA_RATE_LIMIT_APP_REQUESTS` (6000; `0` = off) |
| No credentials, invalid or revoked credentials, a key of another app, an unknown app | client address | `MOZIA_RATE_LIMIT_UNAUTHENTICATED_REQUESTS` (60) |

- **One user cannot throttle another.** A principal over its own limit is refused before
  the app ceiling is checked, so the requests it keeps sending after its 429 do not use up
  the ceiling that other users share.
- **Unauthenticated traffic never spends an app's budget.** It is counted by client
  address only. When an address is over its limit, its next unauthenticated request gets
  429 instead of 401/403/404. A request from that address with **valid** credentials still
  goes through, so someone sharing a NAT or IPv6 /64 with your users cannot lock them out
  by failing to sign in.
- **A public client key is shared by every copy of your app**, so it is split by client
  address. Server keys are not: a backend calling from several hosts has one budget.
- **The app ceiling** keeps one app from taking the whole server. Size it above the busiest
  minute you expect from the app as a whole. The default, 6000 per minute, is 100 requests
  per second.

Up to Core 1.1.0 (security finding F5), one bucket of `MOZIA_RATE_LIMIT_SDK_REQUESTS` per app was
shared by every user of that app and filled before authentication. One heavy user, or
anyone who knew the app id and sent no credentials at all, got every user of the app 429.

## Settings

| Variable | Default | Meaning |
|---|---|---|
| `MOZIA_RATE_LIMIT_SDK_REQUESTS` | `120` | Per principal, as in the table above. Below 1 means the default. |
| `MOZIA_RATE_LIMIT_APP_REQUESTS` | `6000` | All authenticated principals of one app together. `0` disables the ceiling. |
| `MOZIA_RATE_LIMIT_UNAUTHENTICATED_REQUESTS` | `60` | Failed-authentication requests per client address. It cannot be disabled; below 1 means the default. |
| `MOZIA_RATE_LIMIT_IPV6_PREFIX` | `64` | IPv6 clients share one bucket per network of this prefix length. Outside 1–128 means the default. |

**Upgrading:** `MOZIA_RATE_LIMIT_SDK_REQUESTS` keeps its name but now means *per user or
key*, not *per app*. If you raised it to give a whole app enough room, you can lower it
back towards a per-user figure and set `MOZIA_RATE_LIMIT_APP_REQUESTS` to the app-wide
number instead. Existing counters are not carried over; every bucket starts empty after the
upgrade.

All windows are one minute. The cache store (`CACHE_STORE`) holds the counters; use Redis
when more than one Core host serves the API, or each host counts separately.

## Responses

A refused request gets HTTP 429 with the same body everywhere:

```json
{ "success": false, "message": "Rate limit exceeded", "code": "RATE_LIMIT" }
```

and the headers `Retry-After` (seconds), `X-RateLimit-Limit`, `X-RateLimit-Remaining` (0)
and `X-RateLimit-Reset` (Unix time). Successful authenticated responses carry
`X-RateLimit-Limit` and `X-RateLimit-Remaining` for the tighter of the principal and app
limits; unauthenticated 401/403/404 responses carry them for the address limit. CORS
exposes all four to browser SDKs.

## Client addresses, IPv6 and proxies

The client address is Laravel's `$request->ip()`. Core never reads `X-Forwarded-For`
itself: the framework honours it only when the connection comes from a proxy listed in
`TRUSTED_PROXIES` (`config/trustedproxy.php`; only `X-Forwarded-For`, `-Port` and `-Proto`
are trusted, never `X-Forwarded-Host`).

- **Behind a load balancer or CDN:** set `TRUSTED_PROXIES` to its addresses or CIDR ranges.
  Unset, every request appears to come from the proxy, and all unauthenticated callers (and
  all users of one public client key) share a single bucket.
- **Directly exposed:** leave `TRUSTED_PROXIES` empty. A forged `X-Forwarded-For` then has
  no effect on any bucket.
- **`TRUSTED_PROXIES=*`** trusts whichever host connects. Use it only when the origin cannot
  be reached except through your proxy; otherwise any client can forge an address per
  request and get a fresh unauthenticated bucket each time.

IPv4 clients are bucketed per address. IPv6 clients are bucketed per `/64` by default,
because a home or office connection is usually handed a whole /64 and can rotate through
it freely. Lower `MOZIA_RATE_LIMIT_IPV6_PREFIX` (for example to 56 or 48) if you see
abuse spread across a larger allocation; raise it only if many unrelated clients share one
/64 (some mobile carriers). An IPv4-mapped IPv6 address (`::ffff:203.0.113.1`) counts as
the IPv4 address it carries.

## Cache size

Counters are created only for:

- principals the server has verified: existing app users, keys and dashboard users of an
  app (a client cannot invent one by sending a made-up token or header);
- public client keys times client addresses (or IPv6 networks);
- client addresses (or IPv6 networks) that failed authentication;
- one ceiling per app.

Each counter expires a minute after its last hit, so the live set is bounded by the
principals and addresses active in the last minute. Nothing in a request header is used as
a bucket key.

## What this does not cover

These are application-level fairness limits. They do not absorb a volumetric flood: a
request still reaches PHP before it is counted, and a request carrying a credential is
checked against the database even when its address is over the limit. Put connection and
request-rate limits at the edge (load balancer, CDN or nginx `limit_req`) for that. The
realtime WebSocket server (Reverb) has its own per-connection limit, described in
[DEPLOYMENT_MODES.md](DEPLOYMENT_MODES.md). Plan quotas, where a hosted build enforces
them, are separate from these limits.
