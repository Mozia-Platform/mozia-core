# API — Keys

| Method | Path |
| --- | --- |
| `GET` | `/api/apps/{app}/keys` |
| `POST` | `/api/apps/{app}/keys` |
| `POST` | `/api/apps/{app}/keys/{appKey}/regenerate` |
| `POST` | `/api/apps/{app}/keys/{appKey}/revoke` |

Key management is performed with a dashboard session or a platform API key, not with a
public app key — these routes read **`X-Mozia-Api-Key`**, and a request carrying only
`X-Mozia-App-Key` answers `401 UNAUTHENTICATED`.

## Generate

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/keys \
  -H "X-Mozia-Api-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"key_type":"client_key"}'
```

```json
{
  "success": true,
  "data": {
    "raw_key": "...",
    "warning": "Store this key securely. It will not be shown again."
  }
}
```

::: danger The value is returned once
`GET /api/apps/{app}/keys` returns **metadata only** — type, scopes, timestamps. The
secret is never in that list. Copy `raw_key` immediately.
:::

## Types

| Type | Secret? | Use |
| --- | --- | --- |
| `client_key`, `javascript_key`, `dotnet_key` | no | Browsers and mobile apps |
| `rest_api_key`, `master_key`, `webhook_key`, `file_key` | **yes** | **Server-side only** |

Never ship a secret type in a client binary — it can be read out and carries write access
to every record in the app.

## Regenerate and revoke

Regenerating issues a new value and **invalidates the old one** immediately. Revoking
disables the key.
