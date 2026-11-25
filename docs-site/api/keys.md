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

## Keys a new app gets

Creating an app issues **one** public key, named **Default client key** (`client_key`),
and returns its value once: on the Dashboard's **App created** screen, in
`data.initial_keys` of [`POST /api/apps`](/api/apps#create), and on standard output of
[`mozia apps create`](/sdks/cli#app-keys). A secret **Server key** (`rest_api_key`) is
added only when you ask for it: `"with_server_key": true`, the Dashboard's **Also create a
server key** checkbox, or `mozia apps create --with-server-key`. No other key, and never a
`master_key`, is created automatically.

## Generate

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/keys \
  -H "X-Mozia-Api-Key: MASTER_KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"key_type":"client_key","name":"iOS app"}'
```

```json
{
  "success": true,
  "data": {
    "key": { "id": 7, "name": "iOS app", "key_type": "client_key",
             "key_hint": "mz_client_…4f2a", "hash_only": true, "status": "active" },
    "raw_key": "...",
    "warning": "Store this key securely. It will not be shown again."
  }
}
```

`name` is optional (at most 100 characters); without it the key is named after its type.
Several keys of one type may exist side by side. `key` is shortened above; it also carries
`scopes`, `expires_at`, `last_used_at` and the other metadata the listing returns.

::: danger The value is returned once
Mozia stores a **hash** of each key it issues, never the value. `raw_key` appears only in
the response that creates or rotates the key; there is no endpoint that reveals it later.
`GET /api/apps/{app}/keys` returns **metadata only**: name, type, the fingerprint
`key_hint` (type prefix and last four characters), `status` (`active`, `expired` or
`revoked`), scopes and timestamps. Copy `raw_key` immediately. If you lose it, rotate the
key.
:::

## Types

| Type | Secret? | May |
| --- | --- | --- |
| `client_key`, `javascript_key`, `dotnet_key` | no | Read collections and records **where the collection grants public read**; app-user signup and login; realtime subscribe. Never write. |
| `rest_api_key` | **yes** | Read and write collections, records and files; installations; realtime. Reads only records that carry **no read ACL** (an app user's owner-scoped records are not visible to it). Not keys, roles or app settings. |
| `master_key` | **yes** | Everything `rest_api_key` may, plus app settings, roles, keys and app-user sessions. Reads every record regardless of record ACL: it **bypasses access rules**. |
| `file_key` | **yes** | Files only |
| `webhook_key` | **yes** | No API route in Core 1.0 |

Public keys are built into every client and can be read out of it; they identify the app,
and the collection grants decide what they may read. Secret keys are **server-side only**.

Never ship a secret type in a client binary — it can be read out and carries write access
to every record in the app.

An `application_id` entry, which apps created before Core 1.1.0 have, is an identifier,
not a credential. It cannot be revoked or rotated (`422`).

## Rotate and revoke

Rotating (`regenerate`) issues a new value, returned once as `raw_key`, and **invalidates
the old one** immediately, in one transaction: if the new key cannot be created, the old
one stays valid. Name, scopes and expiry carry over. Rotating a key that is already
revoked or rotated answers `409` and creates nothing. Revoking disables the key.

Revoking or rotating a key stops the requests and realtime subscriptions authenticated
**by that key**. It does not sign app users out: sessions are independent of keys
([Sessions and keys](/guide/security#sessions-and-keys)).

## Keys created before Core 1.1.0

Keys issued by Core 1.0.x keep working after the upgrade, with their ids, types, scopes,
expiry and revocation unchanged. Each one gets a fingerprint, and the listing reports
`hash_only: false` for it: the database still holds a plaintext copy of its value until the
operator removes those copies ([Legacy key values](/guide/operations#legacy-key-values)).
Core 1.0.x also created a set of eight keys with every new app; they stay until you revoke
them.
