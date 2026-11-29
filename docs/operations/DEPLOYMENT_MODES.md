# Deployment modes

Mozia supports more than one shape of deployment, and they differ in what they can do.
This records which capabilities each mode serves, how that is verified, and what happens
to the ones it cannot.

The rule behind all of it: **a missing piece of infrastructure must never quietly disable
a capability the deployment claims.** Either it works, or the request is refused with a
reason.

## `php artisan mozia:deployment-check`

Run it after deploying. It reports the state of the database, cache, queue, object
storage and realtime, and **exits non-zero when a capability the deployment claims
cannot be served**. It prints no credentials and is safe in CI output.

Since REL-06 it also checks the deployment's safety settings and the features Core 1.0
does not serve. Every row carries a `severity` (`critical`, `warning`, `info`), and only
`critical` fails the command. The full list is in
[FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md). The table
below shows the original capability rows.

```
+------------+-------------+--------------------------------------------------------------+
| Capability | State       | Detail                                                       |
+------------+-------------+--------------------------------------------------------------+
| database   | OK          | Connected (PostgreSQL 16.x), the Core 1.0 target major. …    |
| cache      | OK          | Store 'redis' reads back what it writes.                     |
| queue      | DEGRADED    | Connection 'sync': jobs run inline, in the request.          |
| storage    | OK          | Disk 's3' accepted a write and returned it.                  |
| realtime   | UNAVAILABLE | BROADCAST_CONNECTION is 'null' … refused with 503.           |
+------------+-------------+--------------------------------------------------------------+
```

`UNAVAILABLE` and `DEGRADED` are supported states, reported rather than assumed. `FAIL` is
not: it means the deployment promised something it cannot do.

## The modes

### 1. Full — queue workers and a WebSocket server

PostgreSQL, Redis, an S3-compatible store, at least one queue worker, and a Pusher-protocol
service (Reverb, Soketi or Pusher). Everything works.

`laravel/reverb` is a **production** dependency as of PROD-01, so `php artisan reverb:start`
exists in a `composer install --no-dev` install. Set `BROADCAST_CONNECTION=reverb` plus
`REVERB_APP_KEY` / `REVERB_APP_SECRET` / host and port, and run the server as a process.

Reverb's own defaults are permissive and nothing in Mozia constrains them: `host` is
`0.0.0.0`, `allowed_origins` is `['*']` and its rate limiting is off. **Bind
`reverb:start` to loopback or a private interface behind your TLS terminator, and narrow
`REVERB_APP_ALLOWED_ORIGINS`.** `RealtimeAvailability` checks the Laravel side — that an
event can be published — and knows nothing about how the server itself is exposed.

### 2. Shared hosting — no persistent processes

PostgreSQL (or any supported engine), a file or database cache, `QUEUE_CONNECTION=sync`,
local disk, **no WebSocket server**.

- **Realtime is unavailable, and says so.** `BROADCAST_CONNECTION` defaults to `null`, and
  `POST /realtime/subscribe` answers **503 `REALTIME_UNAVAILABLE`** with the reason. It no
  longer issues a channel name that can never carry an event — which is what it did before
  PROD-01, leaving clients holding a healthy-looking subscription that received silence.
- **Queued work runs inline.** With `sync`, realtime fan-out and post-write hooks execute
  inside the request that triggered them. Writes are slower; nothing is lost.
- **Nothing has to be installed or started.** Reverb is present in vendor and simply never
  run.

**What is actually verified, and what is not.** The `shared-hosting` job in
`.github/workflows/production.yml` runs the application with **no Redis service in the
job at all**, `CACHE_STORE=file`, `SESSION_DRIVER=file`, `QUEUE_CONNECTION=sync` and
`BROADCAST_CONNECTION=null`, then asserts that `mozia:deployment-check` reports no
failure, that realtime is `UNAVAILABLE` and the queue `DEGRADED`, and that the smoke
script gets a 503 from `/realtime/subscribe`. That proves the *application* needs no
persistent process and no Redis.

It is **not** a cPanel deployment. It runs on ubuntu-latest under `php artisan serve`,
with a PHP built by `setup-php` and no hosting control panel, so it does not exercise
cPanel's PHP selector or extension set, its Passenger/LSAPI handler, a `public_html`
document root, per-account process and memory limits, or cron-based scheduling. Those
remain **unverified** — a real cPanel installation has not been performed. Treat the job
as proof that nothing in Mozia *requires* persistent infrastructure, not as proof that a
given shared host runs it.

Set `MOZIA_REALTIME_ENABLED=false` to state this deliberately. The refusal is identical;
the difference is that the deployment check then reports a chosen configuration rather
than a missing one.

### 3. Claimed realtime — the mode that must not fail quietly

`MOZIA_REALTIME_ENABLED=true` means "this deployment serves realtime". If the broadcast
transport is missing or has no credentials, `mozia:deployment-check` **fails**. That is the
whole point of the flag: without it, an operator who believes realtime is on gets a server
that accepts subscriptions and delivers nothing.

## Redis and workers

| Component | Required? | Fallback |
|---|---|---|
| Redis (cache) | no | `file` or `database` cache. Rate limiting and quota counters still work; they are slower and not shared across hosts. |
| Redis (queue) | no | `sync` (inline) or `database`. `sync` needs no worker. |
| Queue worker | only for `redis`/`database` queues | `QUEUE_CONNECTION=sync` |
| Realtime subscription registry | **uses the cache store** | works on any store; a per-host cache means subscriptions are per-host, so multi-host realtime needs a shared store |

The last row is the one to watch: with a `file` cache on more than one web host, a
subscription created on host A is invisible to host B, so events dispatched there are not
delivered. Multi-host deployments need a shared cache store.

## Verified engine versions

| Component | CI | Staging | Local compose |
|---|---|---|---|
| PostgreSQL | 16-alpine | 16-alpine | **16-alpine** (was 18) |
| Redis | 7-alpine | 7-alpine | **7-alpine** (was `redis:alpine`) |
| Object storage | `zenko/cloudserver` pinned | **`zenko/cloudserver` pinned** (was MinIO) | — |
| PHP | 8.2 and 8.4 | image default | 8.5 runtime |

Local compose ran PostgreSQL **18** while everything else ran 16, so a developer
reproducing a bug used an engine nothing was tested on. Now aligned to 16.

Creating the bucket through `mozia:ensure-bucket` had lost one thing the removed `mc`
bootstrap did explicitly: `mc anonymous set private` on the new bucket. PROD-02 restored
it as a verification rather than a write — the command reads the bucket ACL back and
refuses any grant to `AllUsers` or `AuthenticatedUsers`:

Two mechanisms are checked, because they are two different mechanisms: `GetBucketAcl`
sees ACL grants, and `GetBucketPolicyStatus` sees a bucket policy with
`"Principal": "*"`, which makes every object world-readable while the ACL still shows
only the owner. `mc anonymous` set a *policy*, so an ACL check alone could not observe
the setting it replaced.

- **FAIL** — a public ACL grant or a public bucket policy exists. A failure whether or
  not `--strict` is set. So is an error that is not a statement about privacy:
  `AccessDenied`, bad credentials or a transport failure fail the command rather than
  passing as "could not check".
- **OK** — both calls answered and neither grants public access.
- **UNVERIFIED** — the endpoint does not *implement* one of the calls (`NotImplemented`,
  `MethodNotAllowed`, or an ACL response with no `Grants` element at all). A warning by
  default, and a **failure** under `mozia:ensure-bucket --strict`, which is what a
  deployment pipeline should use: an unsupported guarantee is reported as unsupported,
  never as met.

**Measured, not assumed:** Zenko CloudServer — the store the integration and E2E suites
run against — answers `GetBucketAcl` and does **not** implement `GetBucketPolicyStatus`.
So against Zenko the ACL half is verified, the policy half is UNVERIFIED, and
`mozia:ensure-bucket --strict` exits non-zero there by design. That is why `--strict` is
*not* wired into `scripts/integration.sh` or `scripts/staging-up.sh`: on that store it
would fail every run, and a gate that always fails gets switched off. Use it in a
deployment pipeline against AWS S3, where both calls are answered.

Neither call sees a per-object `public-read` ACL. Mozia never sets one — uploads go
through `FileService` — but the guarantee stated here is about the bucket.

Privacy does not rest on that check alone. `ObjectStorageTest` asserts against the running
object store that an anonymous `GET {endpoint}/{bucket}/{path}` is refused and does not
return the object's bytes, and that an anonymous bucket listing is refused and does not
disclose the `apps/` prefix. Mozia's own file ACL is enforced in the application
(invariant 6); the storage check exists so that a misconfigured bucket cannot route
around it.

MinIO was replaced because it is no longer publicly distributable — `minio/minio` is a 404
on Docker Hub, `quay.io/minio/minio` answers unauthorized, and `dl.min.io` returns 410 —
so `scripts/staging-up.sh` could not create a fresh staging environment at all. Zenko
CloudServer is Apache-2.0 and pinned, and it is the same server the integration and E2E
jobs have run against since QA-01. The `mc` bootstrap image went the same way, so the
bucket is created by `php artisan mozia:ensure-bucket`, through the application's own S3
configuration — which also proves the credentials and endpoint before anything else uses
them.

### Supported infrastructure versions

These are the versions Mozia is tested against. Anything outside them may work and is not
verified; nothing in CI or compose is left on a floating tag.

| Component | Supported | Tested in |
|---|---|---|
| PHP | 8.2 – 8.4 | Backend CI matrix (8.2, 8.4); production install job on 8.4 |
| PostgreSQL | 16 | CI service, staging, local compose |
| MySQL | 8.4 (since 1.2.0; fresh installations only) | backend CI on PHP 8.2 and 8.4; extended gates on PHP 8.4. The quota work is verified on PostgreSQL only (invariants 13, 16) |
| MariaDB | 10.11 and 11.4 (since 1.2.0; fresh installations only) | backend CI on PHP 8.2 and 8.4; extended gates on PHP 8.4. The quota work is verified on PostgreSQL only (invariants 13, 16) |
| Redis | 7 | CI service, staging, local compose — all `redis:7-alpine` |
| Object storage | S3 API; Zenko CloudServer (pinned) and AWS S3 | integration and E2E jobs |
| Node (asset build) | 22 | Backend CI |

PROD-02 pinned the last floating tag: Backend CI and local compose both ran
`redis:alpine`, so a Redis major release would have changed the engine under the test
suite with no commit in the repository. Both now read `redis:7-alpine`, matching staging
and integration.

## What a production install does not have

`composer install --no-dev` omits Pest, Mockery, Faker, Collision, Pint, Pail, Sail and
Boost. Nothing in `app/`, `Modules/` or `routes/` references them. Verified by installing
`--no-dev` and booting the application and the console kernel.

Before PROD-01 it also omitted `laravel/reverb`, which meant a production install had the
realtime code, the documented feature, and **no driver**: configuring
`BROADCAST_CONNECTION=reverb` produced `Class "Pusher\Pusher" not found` on the first
broadcast rather than an error at deploy time.


## Reverb hardening (PROD-02)

`config/reverb.php` is published into core so the defaults are reviewable and
deployment-controlled rather than inherited from the package:

| Setting | Default | Why |
|---|---|---|
| `servers.reverb.host` | `127.0.0.1` | Binds to loopback. Reverb terminates no TLS and performs no origin-independent authentication of its own; it is meant to sit behind a reverse proxy that does. `0.0.0.0` exposed the raw WebSocket port to every interface on the host. Override with `REVERB_SERVER_HOST=0.0.0.0` only when the proxy is on another machine and the port is firewalled to it. |
| `servers.reverb.max_connections` | `1000` | A bound on concurrent sockets per server. Previously unset, i.e. limited only by file descriptors. |
| rate limiting | on, `terminate_on_limit` true, `max_attempts` = 4 × `MOZIA_REALTIME_MAX_SUBSCRIPTIONS_PER_CONNECTION` | The limiter counts **every** inbound frame, `pusher:subscribe` included, and kills the socket rather than throttling it. The package's 60 against a subscription budget of 50 leaves ten frames for pings and for re-subscribing after a reconnect, so the two numbers are derived from each other rather than set independently. |
| `apps.*.accept_client_events_from` | `'none'` | Mozia publishes from the server after applying record and field ACL (invariant 4); a client-sent event bypasses that entirely. The value is `'none'` and **not null**: Reverb reads it as `$app['accept_client_events_from'] ?? 'all'`, and `??` fires on null, so leaving it unset switches client events fully **on**. With `'all'`, any socket holding the public app key could whisper a forged record event onto a channel it never joined and Reverb would fan it out to the real subscribers. |
| `apps.*.allowed_origins` | `*`, overridable via `REVERB_APP_ALLOWED_ORIGINS` | **Deliberate.** Reverb's `verifyOrigin` parses the connection's `Origin` header; a native client sends none, which parses to `null` and matches no pattern. Narrowing this to a dashboard hostname refuses every connection from mozia-ios, mozia-android and mozia_flutter. It is env-driven so a browser-only deployment can narrow it as a conscious choice, and it is not narrowed by default because the default must not silently break the native SDKs. |

Origin is not the access control. A subscription is authorized by Mozia at
`/realtime/subscribe` and again at emission (invariants 4 and 8); `allowed_origins` is a
browser-only hardening layer on top of that.

`routes/channels.php` is deliberately empty. The Laravel scaffold registered
`App.Models.User.{id}`, which Mozia never used, and `Broadcast::channel()` resolves the
broadcaster at route-registration time — so a deployment with `BROADCAST_CONNECTION=reverb`
and an incomplete Reverb configuration threw during boot. That took down `artisan serve`
**and** `mozia:deployment-check`, the one command whose job is to diagnose exactly that
misconfiguration. Mozia's channels are authorized in `RealtimeController` and the
broadcasting auth path, not by scaffold closures.

`RealtimeAvailability` requires `app_id` alongside `key` and `secret` for the `reverb` and
`pusher` drivers. The Pusher client's constructor is typed `string`, so a missing app id
is a container exception on first broadcast, not a soft failure — key and secret alone
used to report `realtime OK`.

## Cold start

The `production-install` and `shared-hosting` jobs in
`.github/workflows/production.yml` run with no caching of any kind: each run pulls fresh
service images, starts empty containers, installs dependencies from the lockfile, migrates
an empty database and runs `scripts/production-smoke.sh` against a freshly booted
application. The integration and E2E stacks do the same for PostgreSQL, Redis and the S3
endpoint.

A **local** cold start of the full compose stack was not performed for PROD-02: there is no
running Docker daemon on the development machine used, so claiming a verified local
cold start would be untrue. The CI jobs above are the evidence; they are genuinely
cold, and they do not cover the local compose file's own service definitions beyond the
image tags being pinned.
