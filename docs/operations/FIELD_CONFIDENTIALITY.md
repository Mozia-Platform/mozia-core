# Field confidentiality

A field hidden by `acl.field_access.hidden_fields` must be neither **retrievable** nor
**inferable**. Those are different problems, and only the first is solved by stripping
the field from a response body.

## Why redaction alone was not enough

The same value that was being stripped from the body still decided:

- which rows a `?where=` returned, and therefore `meta.total`
- what order `?order=` produced
- what `next_cursor` encoded — it carried the raw value, base64-encoded
- whether a search term matched
- what a dashboard page and a relation picker printed

Each is a channel, and each was open. Encoding a channel closes none of them: base64 is
not a protection and neither would encryption be, because the leak is the *shape* of the
answer, not its representation. A caller who can ask "are there records where
`salary > 100000`?" and get a truthful count has read the field.

## The rule

**A field is queryable by a principal only if it is hidden from them on no record in
the collection.** Filtering or ordering on anything else is refused with **422**, naming
the field so the caller can drop it.

"Hidden from them" means every way an ACL can say so: `app_users`, `dashboard_users`,
the legacy `users` key, **and `hidden_fields.roles`** for a dashboard member's role. The
role branch matters most — it is the shape the ACL docblock uses as its own example, and
missing it would redact the body while leaving the query open, which is the whole leak.

Collection-wide, not per record, and deliberately so. Deciding per record would mean
dropping rows from a result set — which skews `meta.total`, corrupts pagination, and is
itself an oracle, since the gap tells the caller exactly which rows matched.

`readonly_fields` is not consulted. It restricts writes and never conceals a value.

Master and secret keys are unaffected: they bypass `field_access` per record, so they
bypass it here too, and so do super admins. A field nobody hides from you stays fully
queryable. **Public client keys** (`javascript_key`, `client_key`, `dotnet_key`) are not
administrative — they ship inside the client, so they do not receive app-user contact
details through a relation include, and they do not bypass `field_access` at all: a
public key is denied every field the map hides from anyone (N4, below).

A hidden field name containing a dot reaches into nested data: `profile.ssn` removes
that key and leaves the rest of `profile`. Without it such a name redacted nothing while
the query gate still refused the query — a confident refusal over a value that was in
every response body.

The gate refuses a hidden field, anything beneath it, **and any parent of it** (REL-04C).
With `profile.ssn` hidden, `?order=profile` and `?where={"profile":…}` are 422 too: they
compare the whole object, ssn included, and ordering by it put that object verbatim into
`next_cursor`. Sibling paths such as `profile.name` stay queryable. The 422 names the
caller's own term (`profile`), never the hidden path beneath it.

## What each surface does now

| Surface | Behaviour |
|---|---|
| `GET /records` with `?where=` / `?order=` | 422 if the query reads a hidden field |
| `next_cursor` / `prev_cursor` | never built from a hidden field or a parent of one — the ordering is refused first |
| `GET /search?q=` | a record whose only match is in a hidden field is **not** a match. Since 1.1.2 this is decided per record in the query, before the page is cut and `total` is counted; `total` is always present and exact (see [Hidden fields and public keys](#hidden-fields-and-public-keys-n4) and [Known limitations](FEATURE_AVAILABILITY.md#search)) |
| `?include=` of a record relation | the related record is filtered by **its own** field ACL (FIX-02D.1) |
| `?include=` of an `app_users` relation | since 1.1.2 (R4), app users and public keys get only the id of anyone but themselves, with empty `data` and null timestamps, the same for an id with no app user behind it ([details](IDENTIFIER_DISCLOSURE.md#relations-to-app-users-r4-112)); an app user's own entry keeps `name` and its timestamps; `name` for dashboard members and for secret and master keys; `email` and `email_verified_at` only for secret and master keys and for dashboard members granted `app_users.read` |
| Dashboard Inertia page | `data` filtered by the viewing member's field ACL |
| Dashboard relation picker | `canUserRead` applied, and labels built from filtered data |
| Devtools `query/explain` | same parser and same query surface, so the same 422 |
| Realtime | withheld **per record** on a query that reads a hidden field, beneath it, or a parent of it (`BroadcastRealtimeEventJob`), which is more precise than the collection-wide rule |

## Consequences worth knowing before upgrading

- **A query that used to work can now 422.** If one record in a collection hides
  `salary` from a principal, that principal can no longer sort or filter by `salary`
  anywhere in the collection. This is the intended trade: the alternative is answering
  a question about a value they may not read.
- **Search results can shrink.** A record matching only on redacted text is no longer
  returned, and `total` reflects that.
- **An app user resolving an `app_users` relation loses `email`.** DATA-01 kept `name`;
  since 1.1.2 (R4) app users and public keys get the id only (table above).
  Dashboard and server-side principals are unaffected.
- The 422 names no field value and no record. It does reveal *that* some record in the
  collection hides the field from the caller. The check reads every record of the
  collection, including records the caller cannot read, so this can reveal a restriction
  on a record the caller has never seen. For the same reason, any app user who may write
  a record in the collection can store a `hidden_fields` entry naming another user (or,
  for public keys, any entry at all) and so block that user's filtering and sorting on
  the field across the collection.

## Two things DATA-01 deliberately did not change

Both are existing contract, recorded here so the decision is explicit rather than
accidental:

- **Dashboard members still receive a record's `acl`** on the dashboard page.
  `RecordResource` documents the ACL as management detail for "the record's own creator
  and the server-side and dashboard principals". Narrowing it is a dashboard-access
  decision, not a field-confidentiality one.
- **The relation picker still prints `name <email>`** for app users to any member with
  `view` on the app, consistent with dashboard principals being treated as
  administrative for app-user contact details in the API. If app-user PII should be
  gated behind a capability, that is one decision to take in both places at once.

## For core contributors

Anything that answers a question *about* record data — a filter, a sort, a count, a
cursor, a search, a label — has to consult `App\Support\Security\FieldVisibility`
before it runs, not after. Redacting the output afterwards is what left every one of
the channels above open.

## Dashboard access (DATA-02)

Browsing records in the dashboard requires `records.read`, not merely membership of the
app. Three surfaces ask the same question through `RecordPolicy::viewAny`:

- the Inertia page `GET /apps/{app}/collections/{collection}/records`
- `GET /api/apps/{app}/collections/{collection}/records`
- `GET /api/apps/{app}/search`

The API entries are not redundant. A dashboard browser session authenticates on
`/api/...` through Sanctum's web guard, so gating the page alone would leave the same
payload one URL away.

**Compatibility.** A member whose role lacks `records.read` now receives 403 where they
previously saw the record browser. `viewerDefaults()` and `editorDefaults()` both include
it, so the built-in viewer, editor and admin roles are unaffected; only a custom role
that was granted `collections.read` without `records.read` changes behaviour. Grant
`records.read` to restore access — do not widen anything else.

### Administrative metadata

`acl` and `created_by` are returned to a dashboard viewer only when
`RecordPolicy::update` passes: the `records.update` capability **and** the record's write
ACL. Holding the capability across an app says nothing about an owner-scoped record whose
write side names only its creator, and that record's `field_access` map names other
principals and the fields withheld from them.

The dashboard's ACL inspector is already conditional on the prop, so a read-only member
simply does not see the panel. `MoziaRecord.acl` is optional for the same reason.

### Pickers

The app-user relation picker prints `Name (#id)`. The id is what the picker submits; the
email was decoration, and publishing it made every operator who could open a record page a
reader of the whole roster's contact details.

**Closed later, by the app-user PII change:** `/apps/{app}/users` requires the `app_users.read` permission
(`AppPolicy::viewAppUsers`), and `/apps/{app}/push` shows app-user email addresses only to
members who hold it (`AppUserVisibility::mayRead`). See [APP_USER_PII.md](APP_USER_PII.md).

## Record metadata and public keys (N1)

A record response can carry three pieces of management metadata next to `data`:

- `created_by` — the creating app user's id
- `acl` — the record ACL, whose grants and `field_access` map name other app users and
  the fields withheld from them
- `is_owner` — whether the calling app user created the record

`RecordResource` decided who sees the first two in `aclIsVisibleTo()`, and every
principal that was neither an app user nor a dashboard user fell through to "yes". A
**public client key** (`javascript_key`, `client_key`, `dotnet_key`) is neither. It ships
inside the client, so it identifies an app, not a caller: anyone who extracts it from a
bundle read the owner's app-user id and the full ACL of every record the key could read.

Public keys now receive none of the three. Who sees what:

| Principal | `created_by` + `acl` | `is_owner` |
|---|---|---|
| App user who created the record | yes | `true` |
| Any other app user | no | `false` |
| Public key (`javascript_key`, `client_key`, `dotnet_key`) | **no** (was yes) | no |
| Secret key (`rest_api_key`, and `admin` / `read` / `write` API keys) | yes | no |
| Master key | yes | no |
| Dashboard member, on the page or over the API | only where `RecordPolicy::update` passes (DATA-02) | no |

`is_owner` stays an app-user field. A key never owns a record — a key write leaves
`created_by` null, and a public key cannot write at all — so `false` would tell a public
key nothing, and it keeps the response shape the same for every key principal.

The rule lives in one place, so every surface that serializes through `RecordResource`
follows it: `GET` of one record, the listing and its query forms, and `GET /search`.
Records reached through `?include=` never carried `created_by` or `acl` for anyone, and
realtime events carry `id`, `data` and timestamps only; neither changed.

What did **not** change: which records a public key may read. Readability is decided by
the collection gate and the record ACL before anything is serialized; N1 only removes
fields from records the key could already read.

**Compatibility.** A client that reads `created_by` or `acl` while authenticated with only
a public key now finds them absent. `MoziaRecord.acl`, `created_by` and `is_owner` are
already optional in `@mozia/js`, and the SDK documents them as returned only to principals
that may change the ACL. A client that needs ownership signs the user in and reads
`is_owner`. A server that needs the ACL reads it with a secret key, but only on records a
secret key can read: a non-master secret key reads only records with no `read` grant, which
since 1.1.1 excludes every record an app user creates, so for those it needs the master key
(see [APP_KEYS.md](../APP_KEYS.md)).

## Hidden fields and public keys (N4)

`Record::getHiddenFieldsForPrincipal()` returned an empty list for every key principal,
public keys included, and `FieldVisibility` did the same for the query gate. A field
hidden by `field_access.hidden_fields` therefore came back in full — and stayed
filterable and orderable — to anyone holding the app's `javascript_key`, `client_key` or
`dotnet_key`. That includes the very app user the field was hidden from: an SDK client
holds the public key, and dropping the session token is all it takes to present the key
alone.

`hidden_fields` names principals — app users by id, dashboard members by id or role, and
the legacy ambiguous `users` key. It has no "everyone" or "public" entry, and a public key
is none of the principals it names. It is, however, **indistinguishable from all of
them**, since each of them can present it. So a public key sees what the most restricted
of them sees:

**A public key is denied every field named under any `hidden_fields` entry** — every
space (`app_users`, `dashboard_users`, `users`, `roles`, and any other space a writer
stored), every subject. Over-redaction is the safe error; it never grants anything.
Shapes that restrict nobody else (a flat list, a scalar entry) restrict a public key no
further.

| Surface | Public key, before | Public key, now |
|---|---|---|
| `GET` one record, the listing, `GET /search` (body) | hidden field returned | withheld |
| `?where=` / `?order=` on a hidden field, beneath it, or a parent of it | answered | **422**, collection-wide, as for app users |
| `?include=` — a hidden relation field on the parent | resolved under `included` | not resolved |
| `?include=` — a hidden field of the related record | returned | withheld (the related record's own ACL) |
| Realtime payload | hidden field delivered | withheld |
| Realtime subscription whose query reads a hidden field | delivered | withheld per record |
| `GET /search?q=` matching only a hidden field | a hit, and counted in `total` | **not a match**; `total` agrees |

Unchanged: which records a public key may read (collection gate and record ACL), and
everything master keys, secret keys (`rest_api_key`, `admin` / `read` / `write` API keys),
app users and dashboard members receive. Public keys cannot write, so `readonly_fields`
does not arise for them.

**Search membership.** `Plugins\Search\SearchService::termIsVisibleIn()` re-checked a
match against the *filtered* data for app users and dashboard members, but matched any
key principal against the raw `data`. A public key searching for a guessed value of a
hidden field got the record back as a hit — body redacted — and the hit, and `total`,
confirmed the value. Every principal but the master key is now re-checked against
`getFilteredDataForPrincipal()`; a secret key gets its data back unchanged, so nothing
changes for it. Since 1.1.2 that check is part of the query itself (below).

**Search paging (A1, 1.1.2).** The re-check used to run on the page after it was cut from
the raw match set, so a record whose only match was hidden still took a slot: the page came
back short, and an empty `limit=1` page confirmed a guessed hidden value. Membership is now
decided in one SQL query, before anything is counted or paged:

- the collection gate and the app, as before;
- the record ACL (`RecordReadScope`, as on the records listing);
- the term, matched as a literal, case-insensitive substring of the record's `data` **with
  the fields hidden from the caller on that record removed** — computed per row from
  `acl.field_access.hidden_fields` exactly as `Record::getHiddenFieldsForPrincipal()`
  resolves it (app users: their `app_users` / legacy `users` entries; dashboard members:
  `dashboard_users` / `users` and their role; public keys: every name in the map, N4).

There is no prefilter on the raw `data` and no scan budget, so page contents, positions and
`total` are exact for every caller and are computed only from records the caller may read
and values the caller may see. `total` is always present. `mozia.search.max_exact_total` is
no longer read. Records with no `hidden_fields`, and master and secret keys (from which
nothing is hidden), keep the plain `data::text` match; the per-row work runs only on records
carrying `hidden_fields`.

Where the redaction cannot be reproduced exactly in SQL, search hides **more** for that
caller on that record, never less — the record body is unaffected:

- a dotted hidden name (`profile.ssn`) removes the whole top-level key (`profile`) from
  what that caller's search matches, so other values under `profile` are not searchable by
  that caller on that record;
- a hidden-field entry holding a non-integer or very large number, or a role entry holding
  anything other than strings and integers, makes the record match no term for that caller;
- so does a record whose `data` is not a JSON object, if anything is hidden from the caller
  on it.

Such a miss tells the caller only that a restriction naming them (for a public key: naming
anyone) exists on that record in one of these shapes — never a value, and never whether the
hidden field exists. The match is on PostgreSQL's text form of the document, so a term can
also match JSON punctuation and key names (`"title": "A`); that text is computed from the
redacted document only. `%`, `_` and `!` in the term are literal. Timing is not addressed:
records carrying `hidden_fields` cost more to match than others.

On engines other than PostgreSQL (not certified) the same membership is computed with the
model methods: records hiding nothing from the caller use the raw `LIKE` match, and every
readable record that hides something from the caller is matched in PHP against its keys and
scalar values after `getFilteredDataForPrincipal()` — exact nested removal, unbounded,
linear in those records.

**Compatibility.** A client authenticated with only a public key no longer receives
fields that any `hidden_fields` entry names, and its `?where=` / `?order=` on such a field
is refused with 422 — including fields hidden only from a specific app user or dashboard
role. A client that needs a field hidden from someone else signs the user in, so the
user's own field ACL applies. A server that needs every field reads with a secret key, which
sees all fields of the records it can read; for records created by app users that is only
the master key (see [APP_KEYS.md](../APP_KEYS.md)).
