# API reference

Every endpoint listed in this section is enumerated from the application's own route
table. Nothing here is aspirational.

## Base URL and shape

All runtime endpoints are namespaced per app:

```
/api/apps/{app}/...
```

A successful response:

```json
{ "success": true, "data": { }, "meta": { } }
```

`meta` appears on list endpoints. Read it defensively — it is not present on every
response.

A failure:

```json
{ "success": false, "message": "...", "code": "VALIDATION_ERROR", "errors": { } }
```

## Headers

| Header | Carries |
| --- | --- |
| `X-Mozia-App-Key` | Your app key — required on app-scoped requests |
| `X-Mozia-Session-Token` | An app user's session |
| `X-Mozia-Api-Key` | A platform API key |

Send `Accept: application/json`, and `Content-Type: application/json` on writes.

## Sections

- [Authentication](/api/authentication) — app-user signup, login, sessions
- [Apps](/api/apps)
- [Collections](/api/collections)
- [Records](/api/records)
- [Files](/api/files)
- [Keys](/api/keys)
- [Errors](/api/errors)

## Also implemented

These exist and are routable, but are not documented in depth here:

`analytics`, `devtools` (api-logs, query explain, record versions, replay), `functions`,
`hooks`, `installations`, `plugins`, `push/send`, `rate-limit/config`, `realtime`
(subscribe, unsubscribe, heartbeat, disconnect), `broadcasting/auth`, `roles`, `search`,
`sessions`, `payments` (config, create-intent), and collection `migrations`.

Platform-level: `GET /api/user`, `GET /api/plugins`, `POST /api/cli/token`.
