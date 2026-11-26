# API — Apps

| Method | Path |
| --- | --- |
| `GET` | `/api/apps` |
| `POST` | `/api/apps` |
| `GET` | `/api/apps/{app}` |
| `PUT` | `/api/apps/{app}` |
| `DELETE` | `/api/apps/{app}` |

App management is performed with a dashboard session or a dashboard user's API token (the
`Bearer` token `mozia login` obtains), not with an app key. Listing and creating apps need a
dashboard user: no app key type holds the account-level capability, so an app key — even a
`master_key` — is refused with `401` or `403`.

## List

```bash
curl -s http://127.0.0.1:8080/api/apps \
  -H "Authorization: Bearer TOKEN" -H 'Accept: application/json'
```

```json
{
  "success": true,
  "data": [ { "id": 1, "name": "My App", "slug": "my-app", "description": null } ],
  "meta": { "total": 1, "limit": 20, "skip": 0 }
}
```

## Create

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps \
  -H "Authorization: Bearer TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"My App","with_server_key":true}'
```

The answer is `201` with the app and its first keys, each value **once**:

```json
{
  "success": true,
  "data": {
    "id": 12, "name": "My App", "slug": "my-app",
    "initial_keys": [
      { "key": { "name": "Default client key", "key_type": "client_key",
                 "key_hint": "mz_client_…4f2a" },
        "raw_key": "..." },
      { "key": { "name": "Server key", "key_type": "rest_api_key",
                 "key_hint": "mz_rest_…9c1e" },
        "raw_key": "..." }
    ],
    "warning": "Store these keys securely. They will not be shown again."
  }
}
```

- `initial_keys` always holds one public **Default client key** (`client_key`).
- `with_server_key` (default `false`) adds one secret **Server key** (`rest_api_key`). No
  other key, and never a `master_key`, is created automatically.
- The values are not returned again: `GET /api/apps/{app}` has no `initial_keys`, and the
  key listing has metadata only. See [Keys](/api/keys).

App names must be unique — a duplicate answers `422` with
`"An app with this name already exists."`
