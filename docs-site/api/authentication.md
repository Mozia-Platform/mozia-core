# API — Authentication

App-user authentication, namespaced per app.

| Method | Path |
| --- | --- |
| `POST` | `/api/apps/{app}/auth/signup` |
| `POST` | `/api/apps/{app}/auth/login` |
| `POST` | `/api/apps/{app}/auth/logout` |
| `GET` | `/api/apps/{app}/auth/me` |
| `POST` | `/api/apps/{app}/auth/forgot-password` |
| `POST` | `/api/apps/{app}/auth/reset-password` |
| `POST` | `/api/apps/{app}/auth/verify-email` |
| `POST` | `/api/apps/{app}/auth/resend-verification` |
| `POST` | `/api/apps/{app}/auth/social-login` |

## Signup

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/auth/signup \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"Ada Lovelace","email":"ada@example.com",
       "password":"Password123!","password_confirmation":"Password123!"}'
```

| Field | Required | Notes |
| --- | --- | --- |
| `name` | yes | **Not** `username` |
| `email` | yes | |
| `password` | yes | |
| `password_confirmation` | yes | Must equal `password` |

Response carries the user and the session token under `data`:

```json
{ "success": true, "data": { "user": { "id": 1 }, "session_token": "..." } }
```

## Login

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/auth/login \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"email":"ada@example.com","password":"Password123!"}'
```

A wrong password is a typed `422`, not a `500`.

## Current user

```bash
curl -s http://127.0.0.1:8080/api/apps/1/auth/me \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  -H 'Accept: application/json'
```
