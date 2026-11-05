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
| `413` | `PAYLOAD_TOO_LARGE` | Upload exceeds the limit |
| `422` | `VALIDATION_ERROR` | Field missing or malformed |
| `429` | `RATE_LIMIT` | Too many requests |
| `429` | `QUOTA_EXCEEDED` | A quota ceiling was hit (hosted deployments) |
| `503` | `REALTIME_UNAVAILABLE` | No realtime transport configured |
| `503` | `SERVICE_UNAVAILABLE` | A dependency is unavailable |
| `403` | `DEVTOOLS_DISABLED` | Developer tooling is off in this environment |

## Why `404` and not `403`

A principal with no grant on a collection receives **`404`**. This is deliberate: a `403`
would confirm the collection exists to someone not permitted to know. If a request you
expect to work returns `404`, check the grant before assuming the row is missing.

## Realtime

`503 REALTIME_UNAVAILABLE` carries a reason. It means the deployment has no transport —
a supported configuration, reported loudly rather than failing silently. See
[Realtime](/guide/realtime).
