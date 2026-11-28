# App keys: types and what they can do

What each app key type may do in Core 1.1.2, and which records each can read. The source of
truth is `App\Support\Security\AppKeyCapabilityRegistry` (capabilities per type) and
`RecordAuthorizationService::canKeyRead()` and `keyReadsEveryRecord()` (which records a key
reads).

A request carries exactly one principal. If it sends an app user's session token
(`X-Mozia-Session-Token`), any key sent with it is ignored and the request acts as that app
user. Otherwise the key in `X-Mozia-App-Key` (or `X-Mozia-Api-Key`) is the principal.

## Key types

| Type | Kind | Capabilities | Use |
|---|---|---|---|
| `application_id` | identifier | none: it is not a credential | names the app |
| `client_key`, `javascript_key`, `dotnet_key` | **public** | read collections and records, subscribe to realtime, write analytics events, payments (when the plugin is enabled). **No collection, record or file writes.** The three types are identical; the name is a label. | browsers and mobile apps |
| `rest_api_key` | secret | create, read, update and delete collections, records and files; analytics; installations; realtime; push send (which answers 501); payments | your backend |
| `write` | secret | as `rest_api_key`, without deleting collections or sending push | your backend |
| `read` | secret | read-only: app, collections, records, files, analytics, installations, billing, payments; realtime | your backend, reporting |
| `admin`, `master_key` | secret | everything `rest_api_key` has, plus app settings and deletion, roles, **keys**, app-user sessions and billing | your backend, administration |
| `file_key` | secret | files only (read, upload, delete) | file services |
| `webhook_key` | secret | **none**. Core has no outbound webhooks, so this type authorizes nothing | — |

- **No key type** can manage or invoke Cloud Code, use DevTools, or act as an app user
  (`auth/me`, `auth/logout` need a session token). There is no impersonation header.
- A non-master key created with `scopes` holds only the capabilities that are both in its
  type and in its scopes.
- Anything shipped in a client can be read out of it. Only public key types belong in a
  browser bundle or a mobile binary.

## Which records a key reads

Records first pass the **collection gate**, then the **record ACL**.

| Principal | Collection gate | Records it reads |
|---|---|---|
| Public key (`client_key`, `javascript_key`, `dotnet_key`) | only collections with `public_key_permissions.read: true` | only records whose ACL has **no `read` grant** |
| `read` key, and a `rest_api_key`, `admin` or `write` key whose `scopes` leave out `records.update` | every collection of the app | only records whose ACL has **no `read` grant** |
| Secret key holding both `records.read` and `records.update`: `rest_api_key`, `admin` and `write`, unless scoped without either | every collection of the app | **every record of its app**, whatever its ACL (since 1.1.2) |
| `master_key` | every collection | **every record**, whatever its ACL |

"No `read` grant" means no ACL at all, or an ACL without a `read` key (or `read: null`).
`read.public: true` **is** a grant, so a record marked public is hidden from public keys
and from the keys in the second row over REST, listing, search and `?include=` (it is
delivered to their realtime subscriptions, a known inconsistency).

**Secret keys that may update records read every record (1.1.2).** A non-public key of
the app whose type and `scopes` grant both `records.read` and `records.update` reads every
record of its app, like the master key, on show, listing (including `meta.total` and
cursors), `?include=`, search and realtime. Such a key could already overwrite or delete
any record of its app, and its update response returned the record in full, so reading
gives it nothing it could not already reach. Trusted backends can use such a key instead
of the master key. It is still a powerful server credential: keep it on a server you
operate, never in a client. A key of another app never qualifies.

**Keys that keep the old rule.** Since 1.1.1 (F4) every record an app user creates is
stored with a `read` grant (owner-only when the client sends none). Public keys, the
read-only `read` key and any secret key scoped without `records.update` therefore get
`404` for **every app-user-created record**, and their listings and searches leave them
out. To give a backend a key that cannot read user data, create it with `scopes` that
leave out `records.update` (for example `["records.read", "records.create"]`), or use the
`read` type. Records your backend writes with a key keep whatever ACL it sends; with no
`read` grant they are readable by every key and by every app user the collection lets
read.

**Writes are not limited the same way.** A key holding `records.update` or `records.delete`
may update or delete **any** record of the app, whatever its ACL, and the update response
returns the full record. A key scoped with `records.delete` but without `records.update`
can delete records it cannot read. A key write stores
`created_by = null`: the record has no app-user owner, so only keys and the Dashboard can
change its ACL afterwards.

## What a key sees in a record

| Principal | `created_by`, `acl` | Hidden fields (`field_access.hidden_fields`) |
|---|---|---|
| Public key | never (N1) | withheld: every field that any entry hides from anyone (N4) |
| Non-master secret key | yes | all fields returned |
| Master key | yes | all fields returned |

Keys are not bound by `field_access.readonly_fields`. App-user display names through
`?include=` on an `app_users` relation go to every principal; email addresses only to
secret and master keys (and to Dashboard members granted `app_users.read`).

## The master key

The master key bypasses every record ACL and every field rule, and it also manages the
app's keys, roles and sessions and can delete the app. Anyone holding it controls the whole
app. Keep it on a backend you operate, never in a client, and rotate it if it may have been
exposed (`POST /api/apps/{app}/keys/{key}/regenerate`). Since 1.1.2 a backend that must
read records created by app users does not need it: a `rest_api_key` or `write` key reads
them (see above) without managing keys, roles or the app.

## Related

- [COLLECTION_APP_USER_PERMISSIONS.md](COLLECTION_APP_USER_PERMISSIONS.md): the collection
  gate for app users and public keys.
- [operations/ACL_PRINCIPAL_SEPARATION.md](operations/ACL_PRINCIPAL_SEPARATION.md): ACL
  grants per principal, F4, and why most keys do not read `read.public: true`.
- [operations/FIELD_CONFIDENTIALITY.md](operations/FIELD_CONFIDENTIALITY.md): N1 and N4.
- [operations/API_KEYS_MIGRATION.md](operations/API_KEYS_MIGRATION.md): hash-only storage
  and rotation.
- [TRUSTED_BACKEND.md](TRUSTED_BACKEND.md): using keys in a backend that writes on behalf of
  your users.
