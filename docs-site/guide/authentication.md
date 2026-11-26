# Authentication

Three headers, two kinds of identity.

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

## Signing a user up

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/auth/signup \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"Ada Lovelace","email":"ada@example.com",
       "password":"Password123!","password_confirmation":"Password123!"}'
```

The field is **`name`** — not `username`. Sending `username` fails validation with a
`422`, and the message will not point at the field you expected. The confirmation is sent
as **`password_confirmation`**.

The response carries the user and a session token under `data`:

```json
{ "success": true, "data": { "user": { "id": 1 }, "session_token": "..." } }
```

## Logging in

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/auth/login \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"ada@example.com","password":"Password123!"}'
```

## Sessions

Send the token on subsequent requests:

```
X-Mozia-App-Key: KEY
X-Mozia-Session-Token: SESSION_TOKEN
```

`GET /api/apps/{app}/auth/me` returns the current app user.
`POST /api/apps/{app}/auth/logout` ends the session.

A session token authenticates on its own: signup and login do not require an app key, and
revoking or rotating an app key does not sign anyone out. To end a user's access, revoke
their sessions, one at a time or with **Sign out everywhere**; the user can sign in again
with their password. See [Sessions and keys](/guide/security#sessions-and-keys).

## Common errors

| Status | `code` | Usually means |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing or invalid key, an expired session token, or `X-Mozia-App-Key` sent to a management route that reads `X-Mozia-Api-Key` |
| `422` | `VALIDATION_ERROR` | A field is missing or malformed — check `errors` for which |
| `404` | `NOT_FOUND` | Often **not** a missing row: the principal has no grant. See [ACL](/guide/concepts#acl-and-roles) |
| `429` | `RATE_LIMIT` | Too many requests |

A wrong password is a typed `422`, not a `500`. If you see a `500`, it is a defect worth
reporting rather than a credential problem.

Also available: `forgot-password`, `reset-password`, `verify-email`,
`resend-verification` and `social-login`, all under `/api/apps/{app}/auth/`.
