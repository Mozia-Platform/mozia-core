# SDK rate limits

How Mozia Core limits requests to the app API, how to size the limits, and what the proxy
in front of it must do. This covers the SDK routes: records, collections, files, realtime
(subscribe, unsubscribe, heartbeat, disconnect), broadcasting auth, push, cloud functions
and hooks, devtools, analytics, search (`GET /api/apps/{app}/search`, since 1.1.2), and the
payments and rate-limit plugin routes (since 1.1.2). The app-auth routes (signup, login, social login, forgot and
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
  the ceiling that other users share. The reverse is not free: limits are counted in order,
  so a request refused by the app ceiling has already used one of its principal's slots.
  While an app sits at its ceiling, users who keep retrying also spend their own budget and
  can stay limited a little longer once the ceiling frees. This is deliberate: deferring the
  count until after the response would let any number of concurrent requests through.
- **Unauthenticated traffic never spends an app's budget.** It is counted by client
  address only. When an address is over its limit:
  - a request with **no credential at all** is refused with 429 at once, before the app,
    the route's records or any key are looked up;
  - a request that carries a credential is still checked. If it is valid it goes through,
    so someone sharing a NAT or IPv6 /64 with your users cannot lock them out by failing to
    sign in; if not, it gets 429 instead of 401/403.

  "A credential" means any of the headers `X-Mozia-Session-Token`, `X-Mozia-App-Key`,
  `X-Mozia-Api-Key` or `Authorization`, or any cookie (the dashboard session and
  remember-me cookies authenticate through Sanctum).
- **Credentials are checked before ids are looked up.** The order on every SDK route is:
  address budget, authentication, principal budget, then the lookup of the collection,
  record or file the URL names. A caller without valid credentials gets the same 401
  whether or not the id exists, in this app or another. A signed-in caller's 404 for an id
  that does not exist is counted in that caller's own budget, with the same
  `X-RateLimit-*` headers as the 404 for a record it is not allowed to read, so the headers
  do not reveal which one it was. An unknown **app** id is still answered 404
  `Application not found.` before credentials are checked.
- **An expired session counts against the address.** It fails authentication like any
  other invalid credential. Once an address is over its limit, an app whose session has
  expired gets 429 instead of 401 until the window ends; signing in again works at once.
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

All windows are one minute, fixed from a bucket's first hit: the counter resets 60
seconds after the request that opened it, however many came later. The cache store (`CACHE_STORE`) holds the counters; use Redis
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

Each counter (and its timer) expires 60 seconds after the hit that created it, so the live
set is bounded by the principals and addresses seen in the last minute. Nothing in a request
header is used as a bucket key.

Redis removes expired keys itself. With `CACHE_STORE=database`, an expired row is deleted
only when the same key is read again, so a flood from many addresses leaves rows behind in
the cache table until something reads that key. Use Redis for the cache on any
internet-facing installation.

## Analytics export

Since 1.1.2 the analytics plugin's export, `GET /api/apps/{app}/analytics/export`, runs the
SDK stack above: the address budget, authentication, then the caller's per-principal
budget and the app ceiling, which it shares with every other SDK route of the app. It
answers `429 RATE_LIMIT` with `Retry-After` and the `X-RateLimit-*` headers like the
records routes. Limits and defaults are unchanged. Up to 1.1.1 the export had no rate
limit.

## Plugin routes

Since 1.1.2 the payments routes, `POST /api/apps/{app}/payments/create-intent` and
`GET /api/apps/{app}/payments/config` (payments are off by default), and
`GET /api/apps/{app}/rate-limit/config` run the same SDK stack. Up to 1.1.1 they had no rate
limit: any principal of an app with payments enabled, a public client key included, could
create PaymentIntents at the provider without limit. A request refused for its credentials,
its key's capability or its budget never reaches the payment provider.

## Per-app limit (rate-limit plugin)

An app's owner can lower the per-principal limit for that app with the "Per-App Rate Limit"
plugin's `requests_per_minute` setting. The `sdk` limiter applies the lower of that setting
and `MOZIA_RATE_LIMIT_SDK_REQUESTS`, to every principal of the app in its own bucket, as in
the table above. The setting:

- **can only lower the limit.** Saving a value above the server's
  `MOZIA_RATE_LIMIT_SDK_REQUESTS`, below 1, or not a whole number is refused with
  `422 VALIDATION_ERROR` on `config.requests_per_minute`. A value stored before 1.1.2 that is
  above the server's limit, or unusable, is ignored and the server's limit applies. If the
  operator later lowers `MOZIA_RATE_LIMIT_SDK_REQUESTS` below an app's setting, the server's
  value applies;
- does not change the app ceiling (`MOZIA_RATE_LIMIT_APP_REQUESTS`) or the unauthenticated
  limit;
- applies only while the plugin is enabled for the app, and only while the server loads the
  plugin (it does by default).

`GET /api/apps/{app}/rate-limit/config` reports `requests_per_minute` as the limit actually
enforced for the app's principals, whether or not the plugin is enabled. Up to 1.1.1 the
setting was stored and reported but enforced nowhere.

Cost and freshness: the setting is read once per authenticated SDK request, by a single
query on `app_plugins` for `(app_id, plugin_id)`. That pair has a unique index since the
table was created, so the lookup is one index probe on every supported database; no
migration is needed. The app id is the authenticated principal's app, which the auth
middleware has already matched to the route's app (a key or session of another app never
gets this far), so one app's setting never applies to another's requests. Nothing is
cached: a change or a disabled plugin applies from the next request.

### A stored setting that no longer decrypts

Plugin configuration is stored encrypted with `APP_KEY`, and since 1.1.2 an enabled
rate-limit plugin's configuration is decrypted on every authenticated SDK request of its
app. If it can no longer be decrypted, for example because `APP_KEY` was replaced without
the old key in `APP_PREVIOUS_KEYS`, Core does not guess a limit: **every authenticated SDK
request of that app answers `500`** until the setting is readable again. This is
deliberate. Falling back to the server's limit would silently drop a limit the owner
configured. Apps without an enabled rate-limit plugin are not affected.

- **Rotate `APP_KEY` only with the old key in `APP_PREVIOUS_KEYS`**
  ([BACKUP_RESTORE.md](BACKUP_RESTORE.md)). `mozia:deployment-check` reports
  `encryption: FAIL` when stored secrets do not decrypt; run it after any key change or
  restore.
- **To recover**, either put the old key back in `APP_PREVIOUS_KEYS`, which makes every
  stored secret readable again, or, if the old key is lost, remove the app's rate-limit
  setting and save it again:
  1. `DELETE /api/apps/{app}/plugins/rate-limit` as a member who may manage the app's
     plugins. It deletes the stored row without reading it, and the app's SDK requests use
     the server's limit from the next request.
  2. `POST /api/apps/{app}/plugins` with `{"plugin_id": "rate-limit", "config":
     {"requests_per_minute": N}}` to enable the plugin again with a new setting, encrypted
     under the current key.

  Saving the setting with `PUT` while the unreadable row still exists does not work: the
  save merges with the stored configuration and so needs to read it.

## Dashboard password routes

Laravel Fortify registers three Dashboard routes without a throttle. Since 1.1.2 Core
attaches one to each, by route name, with the value the Dashboard's own password change
(`PUT settings/password`) already uses:

| Route | Limit | Bucket |
|---|---|---|
| `POST /forgot-password` (`password.email`) | 6 per minute | client address |
| `POST /reset-password` (`password.update`) | 6 per minute | client address |
| `POST /user/confirm-password` (`password.confirm.store`) | 6 per minute | the signed-in Dashboard user |

Each route has its own bucket, so using up one leaves the others open. Operators behind one
NAT share the address budget for forgot and reset password. A JSON request over the limit
gets the `RATE_LIMIT` body above; a browser form post gets the framework's 429 page. The
limits are fixed: there is no setting for them. If you cache routes, rebuild the cache
(`php artisan route:cache`) after upgrading, or the cached routes keep running without
these limits. `POST /forgot-password` still answers differently for an address with no
operator account; the limit bounds how fast that can be probed.

Routes that still have no SDK rate limit are listed in
[FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#routes-without-an-sdk-rate-limit).

## What this does not cover

These are application-level fairness limits. They do not absorb a volumetric flood. Every
request still reaches PHP and costs at least two cache reads before it can be refused. An
over-limit request with no credential stops there. An over-limit request that carries a
credential, even a made-up one, still costs the full authentication check (the app, then the
session, or up to four key lookups) before its 429, because a valid credential must still get
through. An attacker who adds a junk header pays nothing extra, so put connection and
request-rate limits at the edge (load balancer, CDN or nginx `limit_req`) for that. The
realtime WebSocket server (Reverb) has its own per-connection limit, described in
[DEPLOYMENT_MODES.md](DEPLOYMENT_MODES.md). Plan quotas, where a hosted build enforces
them, are separate from these limits.
