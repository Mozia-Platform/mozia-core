# API — Errors

## Shape

```json
{
  "success": false,
  "message": "Validation failed.",
  "code": "VALIDATION_ERROR",
  "errors": { "email": ["An account with this email already exists."] }
}
```

`errors` is present on validation failures and names the offending fields.

## Codes

These are the codes the application emits.

| HTTP | `code` | Meaning |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing or invalid key, or an expired session |
| `403` | `FORBIDDEN` | Authenticated, but not permitted |
| `404` | `NOT_FOUND` | Missing — **or** no grant; see below |
| `413` | `PAYLOAD_TOO_LARGE` | Request body over 64 MiB (the supported file limit is 50 MiB) |
| `422` | `VALIDATION_ERROR` | Field missing or malformed; also invalid cursors, `$regex` limits, and a file over 50 MiB |
| `429` | `RATE_LIMIT` | Too many requests |
| `429` | `QUOTA_EXCEEDED` | A quota ceiling was hit (hosted deployments only) |
| `501` | `PUSH_UNAVAILABLE` | Push is not available in Core 1.0; nothing was queued |
| `503` | `CLOUD_CODE_DISABLED` | Cloud Code is not available in Core 1.0 |
| `503` | `REALTIME_UNAVAILABLE` | No realtime transport configured |
| `503` | `SERVICE_UNAVAILABLE` | A dependency is unavailable |
| `403` | `DEVTOOLS_DISABLED` | Developer tooling is off in this environment |

### Query errors (`422`, under `errors`)

| Key | Message | Cause |
| --- | --- | --- |
| `cursor` | The cursor is not a valid cursor token. | A token this API did not issue |
| `cursor` | The cursor does not match the order of this query. | A token from a different `order` field |
| `cursorDirection` | cursorDirection must be "after" or "before". | Any other value |
| `where` | $regex for *field* is limited to 256 characters. | Pattern too long |
| `where` | $regex for *field* cannot use a backreference. | `\1`, `\k<…>`, … |
| `where` | The $regex query exceeded its time limit. … | The query ran past the time limit |
| `where` | Invalid regex pattern for *field*. | Syntax the engine does not accept |
| `where` | $regex is not supported on *column*. … | `$regex` on `id`, `created_at`, `updated_at` |

## Identifiers in the path

App, collection, record, file, role, key, session, installation and hook ids in a URL
are numeric. A segment that is not a number — a slug or a name — gets
**`404 NOT_FOUND`**, the same answer as an id that does not exist. Apps are not
addressed by slug.

## `429` and `Retry-After`

A `429 RATE_LIMIT` carries `Retry-After` (seconds until the window resets) and
`X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset`. Wait at least
`Retry-After` seconds before retrying.

## Why `404` and not `403`

A principal with no grant on a collection receives **`404`**. This is deliberate: a `403`
would confirm the collection exists to someone not permitted to know. If a request you
expect to work returns `404`, check the grant before assuming the row is missing.

## Realtime

`503 REALTIME_UNAVAILABLE` carries a reason. It means the deployment has no transport —
a supported configuration, reported loudly rather than failing silently. See
[Realtime](/guide/realtime).
