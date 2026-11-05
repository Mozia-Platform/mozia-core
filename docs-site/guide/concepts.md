# Core concepts

Six things. Once these are clear, the rest of the API follows.

## Apps

An **app** is a tenant. Collections, app users, keys and files all belong to one app, and
nothing crosses between apps. Every runtime endpoint is namespaced under
`/api/apps/{app}`.

## Collections

A **collection** is a named set of records with typed fields — `string`, `number`,
`boolean`, `json`. Types are not decoration: queries respect them, so a boolean field
never matches the string that spells it. See [Data](/guide/data#typed-equality).

## Records

A **record** is one row in a collection. Its payload lives under `data`:

```json
{ "id": 1, "collection_id": 2, "data": { "title": "Hello", "count": 7, "flag": true } }
```

Writes send the same shape: `{"data": { ... }}`.

## App users

An **app user** belongs to your application — the people who use the thing you are
building. They sign up through `/api/apps/{app}/auth/signup` and receive a
**session token**.

They are separate from the **dashboard account** you registered during setup. A dashboard
account administers the platform; an app user is data inside an app. Keeping them apart is
why a leaked app-user password cannot touch your dashboard.

## ACL and roles

Access is **closed by default**. A newly created collection grants nothing — not to app
users, not to public keys. Each is granted independently:

| Principal | Granted by | Default |
| --- | --- | --- |
| App users | `app_user_permissions` on the collection | nothing |
| Public keys | `public_key_permissions` on the collection | nothing |

Grants are per operation: read, create, update, delete. **Granting read and create does
not imply delete.**

A request that is not permitted answers **`404`**, not `403`, so that the existence of a
collection is not disclosed to a principal with no access to it. If an operation you
expected to work returns `404`, check the grant before suspecting the record is missing.

## API keys

Keys are typed, and the type decides what the key may do.

| Type | Secret? | Use |
| --- | --- | --- |
| `client_key`, `javascript_key`, `dotnet_key` | no | In browsers and mobile apps. Public by design. |
| `rest_api_key`, `master_key`, `webhook_key`, `file_key` | **yes** | **Server-side only.** |

A public key is never authorised to write a record. Writes require an app-user session
token in addition to the key.

**A key's value is returned exactly once**, in the response that creates it, as `raw_key`.
Listing keys returns metadata only. If you lose it, regenerate — which invalidates the
old value.
