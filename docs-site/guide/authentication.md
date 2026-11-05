# Authentication

Three headers, two kinds of identity.

## Headers

| Header | Carries | Required |
| --- | --- | --- |
| `X-Mozia-App-Key` | Your app key | On every app-scoped request |
| `X-Mozia-Session-Token` | An app user's session | For anything acting as that user |
| `X-Mozia-Api-Key` | A platform API key | Platform-level endpoints |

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

## Common errors

| Status | `code` | Usually means |
| --- | --- | --- |
| `401` | `UNAUTHENTICATED` | Missing or invalid app key, or an expired session token |
| `422` | `VALIDATION_ERROR` | A field is missing or malformed — check `errors` for which |
| `404` | `NOT_FOUND` | Often **not** a missing row: the principal has no grant. See [ACL](/guide/concepts#acl-and-roles) |
| `429` | `RATE_LIMIT` | Too many requests |

A wrong password is a typed `422`, not a `500`. If you see a `500`, it is a defect worth
reporting rather than a credential problem.

Also available: `forgot-password`, `reset-password`, `verify-email`,
`resend-verification` and `social-login`, all under `/api/apps/{app}/auth/`.
