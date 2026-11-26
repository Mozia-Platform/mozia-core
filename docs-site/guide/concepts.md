# Core concepts

Six things. Once these are clear, the rest of the API follows.

## Apps

An **app** is a tenant. Collections, app users, keys and files all belong to one app, and
nothing crosses between apps. Every runtime endpoint is namespaced under
`/api/apps/{app}`.

In Core 1.0 an app is operated by **its owner and by platform administrators**. There is
no dashboard screen, API endpoint or command yet to add another existing dashboard account
to an app; team membership is not part of 1.0.

## Collections

A **collection** is a named set of records with typed fields, declared under
`schema.fields`. The field types are `string`, `text`, `number`, `integer`, `boolean`,
`array`, `object`, `date` and `relation`. Types are not decoration: queries respect them,
so a boolean field never matches the string that spells it. See
[Data](/guide/data#typed-equality).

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

They are separate from **dashboard accounts**. The first dashboard account is the platform
administrator, created once from the server's shell with `php artisan
mozia:bootstrap-admin`; public dashboard registration is **off** by default. A dashboard
account administers the platform; an app user is data inside an app. Keeping them apart is
why a leaked app-user password cannot touch your dashboard.

## ACL and roles

Access is **closed by default**. A newly created collection grants nothing — not to app
users, not to public keys. Each is granted independently:

| Principal | Granted by | Default |
| --- | --- | --- |
| App users | `app_user_permissions` on the collection: `read`, `create`, `update`, `delete` | nothing |
| Public keys | `public_key_permissions` on the collection: **`read` only** | nothing |

App-user grants are per operation. **Granting read and create does not imply delete.**
Public keys can only ever be granted read; a request to grant them `create`, `update` or
`delete` is refused with `422`. Server-side secret keys (`rest_api_key`, `master_key`) are
not subject to these grants.

### Record and field ACLs

Inside a granted collection, each record may carry an `acl`:

```json
{
  "read":  { "public": false, "app_users": [12, 15] },
  "write": { "app_users": [12] },
  "field_access": { "hidden_fields": { "app_users": { "15": ["salary"] } } }
}
```

- A record an app user creates **without** an `acl` is owner-scoped: only its creator may
  read or write it.
- `field_access.hidden_fields` withholds named fields from named principals. A hidden field
  is removed from the response, and it cannot be filtered or sorted on by that principal,
  so it is not inferable through queries, counts or cursors.
- Only a record's creator can change its `acl`.

A request that is not permitted answers **`404`**, not `403`, so that the existence of a
collection is not disclosed to a principal with no access to it. If an operation you
expected to work returns `404`, check the grant before suspecting the record is missing.

## API keys

Keys are typed, and the type decides what the key may do.

| Type | Secret? | Use |
| --- | --- | --- |
| `client_key`, `javascript_key`, `dotnet_key` | no | In browsers and mobile apps. Public by design. |
| `rest_api_key`, `master_key`, `webhook_key`, `file_key` | **yes** | **Server-side only.** |

A public key is never authorised to write a record. Client writes need an app-user session
token in addition to the public key; server-side writes use a secret key.

A new app gets one public **Default client key**; a secret server key only when you ask for
one ([Keys](/api/keys#keys-a-new-app-gets)).

**A key's value is returned exactly once**, in the response that creates it, as `raw_key`.
Listing keys returns metadata only. If you lose it, regenerate — which invalidates the
old value.
