# Supported features

What Core 1.0 supports, what is Beta, and what is excluded. A feature can be routable in
the API and still be excluded here; this page, not the route table, is the contract.

## Supported

| Feature | Notes |
| --- | --- |
| Apps, collections with typed fields, records | [Core concepts](/guide/concepts) |
| App-user signup, login, sessions, password reset, email verification | [Authentication](/guide/authentication) |
| Collection grants, record ACLs, field-level hiding | Closed by default; [ACL](/guide/concepts#acl-and-roles) |
| Queries: filters, typed equality, null semantics, ordering, offset and cursor pagination | [Data](/guide/data) |
| `$regex` on record data | Bounded: 256 characters, no backreferences, 2 s per query ([limits](/guide/data#regular-expressions)) |
| File upload, download, delete | 50 MiB per file; local disk or S3-compatible storage ([Files](/guide/files)) |
| Typed app keys | Public keys read only; secret keys server-side ([Keys](/api/keys)) |
| Dashboard with a CLI-created first administrator | Registration off by default |
| Backup and restore of the database and local files | [Backup and restore](/guide/backup-restore) |
| Deployment self-check | `php artisan mozia:deployment-check` |
| Data retention commands | Off until you configure periods ([Operations](/guide/operations#retention)) |

## Beta

| Feature | Limitation |
| --- | --- |
| [Realtime](/guide/realtime) | Best effort, at most once; events during a transport outage are lost |
| Search (`/api/apps/{app}/search`) | Substring match over a record's JSON data, not full-text search; scans the app's records |

## Excluded from Core 1.0

| Feature | What the API does |
| --- | --- |
| Push notifications | `push/send` answers `501 PUSH_UNAVAILABLE`; nothing is queued. Device installations still register, with a server key. |
| Cloud Code (functions, hooks) | Creating, activating or invoking answers `503 CLOUD_CODE_DISABLED`. Listing, deleting and deactivating still work. |
| Payments (Stripe plugin) | Off unless `MOZIA_PAYMENTS_ENABLED=true`. Not supported in 1.0 even when enabled. |
| Billing, quotas, hosted mode | Not part of Core; inert unless a hosted deployment enables them |
| Moving existing records into per-collection partitions | Collections created before 1.1.0 keep their records in the default partition; see [Operations](/guide/operations#partitioning) |
| Adding another dashboard account to an app (team membership) | Not available; an app is operated by its owner and platform administrators |
| MySQL, MariaDB, SQLite | Not supported in production ([Compatibility](/guide/compatibility)) |
| Upgrades from pre-1.0 builds | Possible but not certified ([Operations](/guide/operations#upgrades)) |

Push, cloud functions, hooks and device installations are served only to a server key
(`X-Mozia-Api-Key`) or a dashboard session. A request carrying only an app key
(`X-Mozia-App-Key`) is refused with `401 UNAUTHENTICATED` before the `501`/`503` above
is reached. The client SDKs therefore do not offer these features: their `push` and
`functions` methods fail locally with `CLIENT_UNSUPPORTED` ([SDK status](/sdks/)).

## Platform support

PostgreSQL 16 is the Core 1.0 target; Core 1.0.0 was qualified on it with PHP 8.2
and 8.4. See
[Compatibility](/guide/compatibility).
