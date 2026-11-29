# App keys: types and what they can do

What each app key type may do in Core 1.1.2, and which records each can read. The source of
truth is `App\Support\Security\AppKeyCapabilityRegistry` (capabilities per type) and
`RecordAuthorizationService::canKeyRead()` (which records a key reads).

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
| Non-master secret key (`rest_api_key`, `admin`, `read`, `write`), whatever its `scopes` | every collection of the app | only records whose ACL has **no `read` grant** |
| `master_key` | every collection | **every record**, whatever its ACL |

"No `read` grant" means no ACL at all, or an ACL without a `read` key (or `read: null`).
`read.public: true` **is** a grant, so a record marked public is hidden from public and
non-master keys over REST, listing, search and `?include=` (it is delivered to their
realtime subscriptions, a known inconsistency).

**Consequence since 1.1.1 (F4):** every record an app user creates is stored with a `read`
grant (owner-only when the client sends none). A non-master key therefore gets `404` for
**every app-user-created record**, and its listings and searches leave them out. 1.1.2 does
not change this: only the master key reads them. Records your backend writes with a key
keep whatever ACL it sends; with no `read` grant they are readable by every key and by
every app user the collection lets read.

**Writes are not limited the same way, so the read rule is not a confidentiality boundary
against a key that can write.** A key holding `records.update` or `records.delete`
(`rest_api_key`, `write` and `admin`, unless its `scopes` leave them out) may update or
delete **any** record of its app, whatever its ACL, including records it gets `404` for on
`GET`, and the key can rewrite the record's ACL. What the read rule withholds from such a
key is passive and bulk reading: show, listing, `?include=` and search leave those records
out (realtime differs for `read.public: true`, above). Since 1.1.2 the write response does
not return such a record either: a create or update of a record the key cannot `GET`
afterwards (including any record, for a key scoped without `records.read`) answers with a
receipt holding exactly `id`, `app_id`, `collection_id`, `readable: false`, `created_at`
and `updated_at`, and no `data`, `included`, `acl`, `created_by` or `is_owner`. A record
the key can `GET` comes back as `GET` returns it. So a backend that writes records with a
`read` grant through a non-master key gets receipts: keep what it sent, or read the record
with the master key. (The Android SDK 1.0.0 does not handle a receipt; see
[Client SDK compatibility](operations/RELEASE_NOTES_1.1.2.md#client-sdk-compatibility).)
Treat a key that can write records as able to reach every record of its app, and keep it
server-side. A key scoped with `records.delete` but without `records.update` can
delete records it cannot read. A key write stores `created_by = null`: the record has no
app-user owner, so only keys and the Dashboard can change its ACL afterwards.

## What a key sees in a record

| Principal | `created_by`, `acl` | Hidden fields (`field_access.hidden_fields`) |
|---|---|---|
| Public key | never (N1) | withheld: every field that any entry hides from anyone (N4) |
| Non-master secret key | yes | all fields returned |
| Master key | yes | all fields returned |

Keys are not bound by `field_access.readonly_fields`. Through `?include=` on an
`app_users` relation, secret and master keys get the app user's display name and email
address (Dashboard members get the name, and the address with `app_users.read`). Since
1.1.2 a public key gets only the id (`data` empty, timestamps `null`), whether or not the
app user exists ([IDENTIFIER_DISCLOSURE.md](operations/IDENTIFIER_DISCLOSURE.md), R4).

## The master key

The master key bypasses every record ACL and every field rule, and it also manages the
app's keys, roles and sessions and can delete the app. Anyone holding it controls the whole
app. Keep it on a backend you operate, never in a client, and rotate it if it may have been
exposed (`POST /api/apps/{app}/keys/{key}/regenerate`). Since 1.1.2 only the master key
itself, the app's owner, a member of the system Admin role and a super admin can create,
rotate or revoke a master key (below); an `admin` key cannot. Its `scopes` are ignored, so
it cannot be narrowed.

**A backend that must read records created by app users needs the master key** in 1.1.2,
as in 1.1.1. It is scoped to one app, but it also manages that app's keys, roles, sessions,
settings and billing, so treat it as highly privileged: keep it on a server you operate,
give that server nothing else that widens its reach, and use it only for the reads that
need it. **1.1.2 has no least-privilege reader:** the `read` key reads only records with no
`read` grant, and `scopes` can only narrow what a key's type allows. A read-only
credential for every record of an app is under consideration; nothing is promised.

## Managing keys with a key

An `admin` or `master_key` key can list, create, rotate and revoke the keys of its own app
(`/api/apps/{app}/keys`). Since 1.1.2 a key never hands out more than it holds:

- **Only a master key** creates, rotates or revokes a master key. An `admin` key cannot.
- Any other key it creates or rotates must have capabilities that are a **subset of its
  own**: the type's capabilities, narrowed by `scopes` when the list is non-empty. An
  `admin` key scoped to `keys.manage` and `records.read` can create a `read` key scoped to
  `records.read`, but not an unscoped `read` key. Rotation copies the old key's type and
  scopes, so the same rule applies to the key being rotated.
- A key with an **expiry** creates or rotates only keys that expire no later than it does.
  This applies to the master key too. Omitting `expires_at`, or sending
  `"expires_at": null`, asks for a key that never expires, so it is refused. Rotation copies
  the old key's expiry and ignores the request body, so an expiring key cannot rotate a key
  that does not expire or that expires after it. No route edits an existing key's expiry
  (or its type or scopes): to change one, create a new key and revoke the old one.
- It **revokes** only keys whose every capability it holds, so a narrower key cannot cut
  off a wider one or a master key.

A refusal is `403` with `code: FORBIDDEN` and a message naming the reason, for example
`Only a master key can create a master key.` or
`This API key expires, so it cannot create a key that outlives it.`.

## Managing keys from the Dashboard or the CLI

Core 1.1.x does not include team membership management; an app is managed by its owner
and platform super admins. The role rules below apply to member records if they exist (for
example, created directly in the database), and are enforced as described.

Dashboard members (the Dashboard, the API with a Dashboard session or Sanctum token, and
the CLI) need `keys.manage` to list, create, rotate or revoke keys. They are not keys, so
the subset and expiry rules above do not apply to them. Since 1.1.2 the **master key** needs
more than `keys.manage`. Only these may create, rotate or revoke one:

- the app's **owner**;
- a member whose role is the app's **system Admin role** and still grants `keys.manage`;
- a **super admin** of the instance.

The system Admin role is the one Mozia creates with every app (`is_system`, slug `admin`).
A custom role is never it: not one named "Admin", not one that takes the `admin` slug, and
not one that grants every permission. A member whose custom role grants `keys.manage`
manages every other key type and is refused a master key with `403`, `code: FORBIDDEN` and
`Only the app owner or a member of the system Admin role can create a master key.`
(`rotate` or `revoke` for those routes). The settings page does not offer them the master
key type, or rotate and revoke on a master key.

The system Admin role is recognised by its slug `admin`. Renaming that role's slug removes
master-key management (and, where DevTools are on, logged request bodies) from its members:
the check fails closed. The app's owner keeps both. Keep the slug `admin`.

## Related

- [COLLECTION_APP_USER_PERMISSIONS.md](COLLECTION_APP_USER_PERMISSIONS.md): the collection
  gate for app users and public keys.
- [operations/ACL_PRINCIPAL_SEPARATION.md](operations/ACL_PRINCIPAL_SEPARATION.md): ACL
  grants per principal, F4, and why keys do not read `read.public: true`.
- [operations/FIELD_CONFIDENTIALITY.md](operations/FIELD_CONFIDENTIALITY.md): N1 and N4.
- [operations/API_KEYS_MIGRATION.md](operations/API_KEYS_MIGRATION.md): hash-only storage
  and rotation.
- [TRUSTED_BACKEND.md](TRUSTED_BACKEND.md): using keys in a backend that writes on behalf of
  your users.
