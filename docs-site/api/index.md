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

The two key headers are **not interchangeable**. Which one a route reads depends on the
route group:

| Routes | Credential | Notes |
| --- | --- | --- |
| `auth/*`, `collections` and `…/records`, `files`, `realtime/*`, `broadcasting/auth`, `search`, `analytics` | **`X-Mozia-App-Key`**, plus `X-Mozia-Session-Token` when acting as an app user | The canonical client header. These routes also accept the same key value under `X-Mozia-Api-Key`. |
| App management — `apps`, `keys`, `roles`, `sessions`, `installations`, `plugins` — and the excluded `push`, `functions`, `hooks`, `devtools` | **`X-Mozia-Api-Key`** with a secret key whose type allows the route (for example `master_key` for `keys`), **or** a signed-in dashboard session | `X-Mozia-App-Key` is **not** read here: a request carrying only it answers `401 UNAUTHENTICATED`. |

| Header | Carries |
| --- | --- |
| `X-Mozia-App-Key` | An app key — public (`client_key`, `javascript_key`, `dotnet_key`) in clients, secret on servers |
| `X-Mozia-Session-Token` | An app user's session, from `auth/login` or `auth/signup` |
| `X-Mozia-Api-Key` | A secret app key on management routes |

What each key **type** may do is fixed per type; see [Keys](/api/keys#types).

Send `Accept: application/json`, and `Content-Type: application/json` on writes. Without
`Accept: application/json`, a validation failure can come back as a redirect rather than a
`422`.

## Sections

- [Authentication](/api/authentication) — app-user signup, login, sessions
- [Apps](/api/apps)
- [Collections](/api/collections)
- [Records](/api/records)
- [Files](/api/files)
- [Keys](/api/keys)
- [Errors](/api/errors)

## Also routable

These exist in the route table but are not documented in depth here. Several are **not
available in Core 1.0** even though the route exists — see
[Supported features](/guide/features):

| Route | Core 1.0 status |
| --- | --- |
| `push/send` | **Excluded.** Answers `501 PUSH_UNAVAILABLE`; nothing is queued. Device installations still register, with a server key. |
| `functions`, `hooks` (create, activate, invoke) | **Excluded.** Answers `503 CLOUD_CODE_DISABLED`. Listing, deleting and deactivating still work. |
| `payments` (config, create-intent) | **Excluded.** Off unless `MOZIA_PAYMENTS_ENABLED=true`; otherwise `404`. Not supported in 1.0. |
| `devtools` (api-logs, query explain, record versions, replay) | Off unless `MOZIA_DEVTOOLS_ENABLED=true` |
| `realtime/*`, `broadcasting/auth` | **Beta** — see [Realtime](/guide/realtime) |
| `search` | **Beta** — substring match over record data, not full-text |
| `analytics`, `installations`, `plugins`, `rate-limit/config`, `roles`, `sessions`, collection `migrations` | Routable; not covered by this reference |

`push`, `functions`, `hooks`, `installations`, `keys`, `roles` and `sessions` accept a
server key (`X-Mozia-Api-Key`) or a dashboard session only; an app key
(`X-Mozia-App-Key`) is refused with `401`. Never put a server key in a client app.

Platform-level: `GET /api/user`, `GET /api/plugins`, `POST /api/cli/token` (email and
password, plus a two-factor `code` or `recovery_code` when the account has 2FA → a `mozia-cli`
token that expires; a new login deletes the earlier ones), `DELETE /api/cli/token`
(revokes the bearer `mozia-cli` token it is sent with). See [CLI](/sdks/cli#login-and-tokens).
