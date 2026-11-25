# API — Keys

| Method | Path |
| --- | --- |
| `GET` | `/api/apps/{app}/keys` |
| `POST` | `/api/apps/{app}/keys` |
| `POST` | `/api/apps/{app}/keys/{appKey}/regenerate` |
| `POST` | `/api/apps/{app}/keys/{appKey}/revoke` |

Key management is performed with a signed-in dashboard session (**Settings → Security &
Keys**) or with a `master_key` sent as **`X-Mozia-Api-Key`**. These routes do not read
`X-Mozia-App-Key`: a request carrying only that header answers `401 UNAUTHENTICATED`, and
a key type without the `keys.manage` capability (anything but `master_key`) is refused.

All four routes, the listing included, require the **`keys.manage`** permission for a
dashboard user: the app owner and the Admin role have it. Other members get `403` and do
not see key names or hints.

## Generate

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/keys \
  -H "X-Mozia-Api-Key: MASTER_KEY" \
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

| Type | Secret? | May |
| --- | --- | --- |
| `client_key`, `javascript_key`, `dotnet_key` | no | Read collections and records **where the collection grants public read**; app-user signup and login; realtime subscribe. Never write. |
| `rest_api_key` | **yes** | Read and write collections, records and files; installations; realtime. Reads only records that carry **no read ACL** (an app user's owner-scoped records are not visible to it). Not keys, roles or app settings. |
| `master_key` | **yes** | Everything `rest_api_key` may, plus app settings, roles, keys and app-user sessions. Reads every record regardless of record ACL. |
| `file_key` | **yes** | Files only |
| `webhook_key` | **yes** | No API route in Core 1.0 |

Secret keys are **server-side only**.

Never ship a secret type in a client binary — it can be read out and carries write access
to every record in the app.

## Regenerate and revoke

Regenerating issues a new value and **invalidates the old one** immediately. Revoking
disables the key.
