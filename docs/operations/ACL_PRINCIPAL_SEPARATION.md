# ACL principal separation

## What was wrong

A record ACL stores principals as a list of numeric ids:

```json
{ "read": { "users": [2] }, "write": { "users": [2] } }
```

Mozia has two kinds of principal with numeric ids, in two different tables with two
different sequences:

- a **dashboard user** — `users.id` — staff of the app, signed in to the dashboard
- an **app user** — `app_users.id` — an end user of the customer's own application

Their ids overlap. `users.id = 2` and `app_users.id = 2` are unrelated people, and in a
fresh install both exist almost immediately.

The single `users` list was compared against **both** id spaces: against
`$principal->appUserId` when an app-user session was evaluated, and against `$user->id`
when a dashboard session was. One number therefore granted two different people.

This was reproduced, not inferred. With a dashboard member and an app user sharing
id 2, a record created by app user 2 — carrying the owner-only default that FIX-02
writes — was readable **and writable** by a read-only dashboard member who had no
other claim to it. A control member with the identical role but a non-colliding id was
correctly denied, which isolates the collision as the cause. The same confusion applied
to the hidden/readonly field maps, where one entry redacted fields for both principals.

## The fix

Each ACL side now names a principal by the key for its own id space:

| Key | Means | Notes |
|---|---|---|
| `app_users` | `app_users.id` | explicit; what clients should use |
| `dashboard_users` | `users.id` | explicit; dashboard-scoped grants |
| `users` | — | **legacy and ambiguous: grants nobody** |

`roles` names **dashboard** roles. App users have no roles or groups, so a `roles` entry, in
`read`, `write` or `field_access`, never grants or restricts an app user.

The same three keys appear inside `field_access.hidden_fields` and
`field_access.readonly_fields`, but the legacy key behaves **differently** there — see
*Grants and restrictions fail closed in opposite directions* below.

### Why the legacy key grants nobody

`users` had two writers filling it from two id spaces, and neither left a marker:

- the record API accepts an `acl` from a **dashboard session** — `store` has no ACL
  gate, and `update`'s owner check only runs for app-user principals — so a dashboard
  member writing `users` naturally meant `users.id`
- a server-side integration naming an app user meant `app_users.id`, and the owner-only
  default that FIX-02 applies wrote `app_users.id` too

So a bare number in a stored ACL genuinely cannot say which person it meant. Reading it
against both spaces is the vulnerability. Reading it as one space silently re-points
every grant the *other* writer made at a stranger who happens to share the number —
and for the dashboard-authored half that stranger is an external end user, which is the
worse direction. An entry that cannot be resolved therefore resolves to nobody.

**Record ownership does not depend on the ACL.** `canPrincipalRead()` and
`canPrincipalWrite()` admit the creator through `created_by` before consulting the ACL,
so owner-scoped records — the overwhelming majority — keep working untouched. Public
reads, `roles` grants, app-owner access, super admin and master-key access are likewise
unaffected: none of them read the `users` key.

There is **no schema change and no data backfill.**

### Grants and restrictions fail closed in opposite directions

A key's polarity decides what "fail closed" means, and the two ACL halves have opposite
polarity:

| | ambiguous `users` entry | why |
|---|---|---|
| **Grant** — `acl.read`, `acl.write` | names **nobody** | resolving it would hand access to a stranger sharing the number |
| **Restriction** — `field_access.*` | applies to **both** id spaces | ignoring it would *expose* a field that was being redacted |

Treating a restriction like a grant is a disclosure, not a safe default: the reader is
already authorized for the record, so dropping the entry hands them a field that was
deliberately withheld. Applying it to both spaces can only *remove* fields from a
response, never add one, and never grants read or write to anything.

Typed keys are unaffected and stay exact: `app_users` restricts app users only,
`dashboard_users` restricts dashboard members only, even when the numbers collide. A
typed entry and a legacy entry for the same principal are unioned.

Field restrictions apply on every path that returns record data — show, list, search,
relation `include=`, realtime and devtools. A related record pulled in through
`?include=` is filtered by **its own** field ACL, not the parent's.

## Compatibility impact

Read this before upgrading.

| Grant | Effect |
|---|---|
| Owner access to an owner-scoped record | **unchanged** (via `created_by`) |
| `acl.read.public`, `roles`, app owner, super admin, master/secret key | **unchanged** |
| `app_users` / `dashboard_users` entries | **unchanged** (new keys) |
| `acl.{read,write}.users` entries | **stop granting** until migrated |
| `field_access.*.users` entries | **still apply**, now to both id spaces |
| File ACLs | **unchanged** — see below |

File ACLs keep honouring `users`. They were never read against dashboard ids
(`FileAuthorizationService` decides dashboard access by capability, not by ACL), so the
key is unambiguous there and there was no collision to close. `app_users` is accepted
on uploads as well, for one vocabulary across records and files.

Two consequences worth stating plainly:

- Losing a grant **fails closed**: a collaborator who was named only under `users`
  gets 403/404, not wider access. No record becomes more visible than before.
- A `field_access` entry under `users` keeps redacting, and now covers **both** id
  spaces. A principal may therefore lose sight of a field the entry was not written
  for. That is over-redaction: it is visible as a missing key in `data`, never as
  wider access, and migrating the entry to its typed key restores the exact set.

## Migration

Nothing is rewritten automatically. The whole problem is that a bare number does not
say which principal it meant, so only you can say what each entry was for — a script
would have to guess, and guessing is what produced the vulnerability.

The `mysql` and `mariadb` clients use the server's default collation, while the text that
JSON functions return is binary-collated; the MySQL 8.4 and MariaDB blocks therefore compare
that text as `CAST(… AS BINARY)` and build regular-expression subjects with
`CONVERT(… USING utf8mb4) COLLATE utf8mb4_bin`. Keep those casts if you adapt a query.

Each query below has a PostgreSQL block and a MySQL 8.4 / MariaDB block (the second fence
in each step). Run the one for your engine. They select the same records, except where a
step notes a shape on which the PostgreSQL query fails instead.

### 1. Audit

Lists every record whose ACL still uses the ambiguous key. Read-only.

```sql
SELECT r.id,
       r.app_id,
       r.collection_id,
       r.created_by,
       r.acl
FROM records r
WHERE r.acl IS NOT NULL
  AND (
       jsonb_typeof(r.acl -> 'read'  -> 'users') = 'array'
    OR jsonb_typeof(r.acl -> 'write' -> 'users') = 'array'
    OR r.acl -> 'field_access' -> 'hidden_fields'   ? 'users'
    OR r.acl -> 'field_access' -> 'readonly_fields' ? 'users'
  )
ORDER BY r.app_id, r.id;
```

MySQL 8.4 and MariaDB. PostgreSQL's `?` matches a `hidden_fields` or `readonly_fields`
that is an object with a `users` key, a list holding the string `"users"` at its top
level, or that string itself; the block below tests exactly those three forms:

```sql mysql
SELECT r.id,
       r.app_id,
       r.collection_id,
       r.created_by,
       r.acl
FROM records r
WHERE r.acl IS NOT NULL
  AND (
       CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."read"."users"')) AS BINARY)  = 'ARRAY'
    OR CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."write"."users"')) AS BINARY) = 'ARRAY'
    OR JSON_CONTAINS_PATH(r.acl, 'one', '$."field_access"."hidden_fields"."users"')
    OR CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, '$."field_access"."hidden_fields"')) AS BINARY) = 'users'
    OR (CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."field_access"."hidden_fields"')) AS BINARY) = 'ARRAY' AND EXISTS (
          SELECT 1
          FROM JSON_TABLE(JSON_EXTRACT(r.acl, '$."field_access"."hidden_fields"'), '$[*]' COLUMNS (i FOR ORDINALITY)) AS e
          WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, CONCAT('$."field_access"."hidden_fields"[', e.i - 1, ']'))) AS BINARY) = 'users'))
    OR JSON_CONTAINS_PATH(r.acl, 'one', '$."field_access"."readonly_fields"."users"')
    OR CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, '$."field_access"."readonly_fields"')) AS BINARY) = 'users'
    OR (CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."field_access"."readonly_fields"')) AS BINARY) = 'ARRAY' AND EXISTS (
          SELECT 1
          FROM JSON_TABLE(JSON_EXTRACT(r.acl, '$."field_access"."readonly_fields"'), '$[*]' COLUMNS (i FOR ORDINALITY)) AS e
          WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, CONCAT('$."field_access"."readonly_fields"[', e.i - 1, ']'))) AS BINARY) = 'users'))
  )
ORDER BY r.app_id, r.id;
```

### 2. Classify

`created_by` is the strongest hint available, and it is only a hint:

- **`created_by` is not null** — an app user created the record, so its ACL was almost
  certainly written by or for app users. Candidate for `app_users`.
- **`created_by` is null** — dashboard- or integration-created. Could be either.

This query narrows the second group by showing which ids exist as dashboard members of
the same app. A match is a *candidate*, not proof: the number may equally be an app
user's. The `OFFSET 0` is an optimizer fence that keeps the cast from being evaluated
against non-numeric entries.

```sql
SELECT r.id, r.app_id, r.created_by, r.acl
FROM records r
WHERE r.acl IS NOT NULL
  AND EXISTS (
    SELECT 1
    FROM (
      SELECT val
      FROM jsonb_array_elements(
               COALESCE(r.acl -> 'read'  -> 'users', '[]'::jsonb)
            || COALESCE(r.acl -> 'write' -> 'users', '[]'::jsonb)
           ) AS e(val)
      WHERE jsonb_typeof(val) = 'number'
      OFFSET 0
    ) AS entry
    JOIN app_user au ON au.app_id = r.app_id
    WHERE au.user_id = (entry.val)::text::bigint
  );
```

MySQL 8.4 and MariaDB. The join over the ACL is asked as a count (`(SELECT COUNT(*) …) > 0`)
rather than `EXISTS`: MySQL 8.4 dropped every row when that `EXISTS` stood alone in the
`WHERE` clause. `JSON_MERGE_PRESERVE` wraps a non-list value the way PostgreSQL's
`||` does. Only integer entries are compared. Where PostgreSQL stops with an error -- an
entry such as `5.0`, or both `users` entries being objects -- this query skips the entry:

```sql mysql
SELECT r.id, r.app_id, r.created_by, r.acl
FROM records r
WHERE r.acl IS NOT NULL
  AND (
    SELECT COUNT(*)
    FROM JSON_TABLE(
           JSON_MERGE_PRESERVE(
             COALESCE(JSON_EXTRACT(r.acl, '$."read"."users"'),  JSON_ARRAY()),
             COALESCE(JSON_EXTRACT(r.acl, '$."write"."users"'), JSON_ARRAY())
           ),
           '$[*]' COLUMNS (i FOR ORDINALITY)
         ) AS entry
    JOIN app_user au ON au.app_id = r.app_id
    WHERE CAST(JSON_TYPE(JSON_EXTRACT(JSON_MERGE_PRESERVE(
              COALESCE(JSON_EXTRACT(r.acl, '$."read"."users"'),  JSON_ARRAY()),
              COALESCE(JSON_EXTRACT(r.acl, '$."write"."users"'), JSON_ARRAY())
            ), CONCAT('$[', entry.i - 1, ']'))) AS BINARY) IN ('INTEGER', 'UNSIGNED INTEGER')
      AND CAST(JSON_EXTRACT(JSON_MERGE_PRESERVE(
              COALESCE(JSON_EXTRACT(r.acl, '$."read"."users"'),  JSON_ARRAY()),
              COALESCE(JSON_EXTRACT(r.acl, '$."write"."users"'), JSON_ARRAY())
            ), CONCAT('$[', entry.i - 1, ']')) AS CHAR) = CAST(au.user_id AS CHAR)
  ) > 0;
```

### 2b. Field entries are not urgent, and are migrated for precision

Grant entries and field entries have different urgency, because they failed in
different directions:

- **Grant entries (`acl.{read,write}.users`) are urgent.** They currently grant nobody,
  so somebody has lost access and will report it.
- **Field entries (`field_access.*.users`) are not.** They still redact, and now cover
  both id spaces. Nothing is exposed. You migrate them to stop over-redacting — so a
  dashboard member is not missing a field that was only ever meant to be hidden from an
  app user, and vice versa.

So a deployment can upgrade first and migrate field entries at leisure. Check for
over-redaction with the collision query — a field entry whose numeric key is **also** a
dashboard member of the same app is the only case where behaviour visibly widened:

```sql
SELECT r.id, r.app_id, r.created_by,
       r.acl -> 'field_access' AS field_access
FROM records r
WHERE r.acl IS NOT NULL
  AND (
       r.acl -> 'field_access' -> 'hidden_fields'   ? 'users'
    OR r.acl -> 'field_access' -> 'readonly_fields' ? 'users'
  )
  AND EXISTS (
    SELECT 1
    FROM (
      SELECT k
      FROM jsonb_object_keys(
               COALESCE(r.acl -> 'field_access' -> 'hidden_fields'   -> 'users', '{}'::jsonb)
           ) AS k
      UNION
      SELECT k
      FROM jsonb_object_keys(
               COALESCE(r.acl -> 'field_access' -> 'readonly_fields' -> 'users', '{}'::jsonb)
           ) AS k
    ) AS entry(k)
    JOIN app_user au ON au.app_id = r.app_id
    WHERE entry.k ~ '^[0-9]+$'
      AND au.user_id = entry.k::bigint
  );
```

MySQL 8.4 and MariaDB. `JSON_KEYS` gives no keys for a `users` entry that is not an
object, where PostgreSQL's `jsonb_object_keys` stops with an error:

```sql mysql
SELECT r.id, r.app_id, r.created_by,
       JSON_EXTRACT(r.acl, '$."field_access"') AS field_access
FROM records r
WHERE r.acl IS NOT NULL
  AND (
       JSON_CONTAINS_PATH(r.acl, 'one', '$."field_access"."hidden_fields"."users"')
    OR CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, '$."field_access"."hidden_fields"')) AS BINARY) = 'users'
    OR (CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."field_access"."hidden_fields"')) AS BINARY) = 'ARRAY' AND EXISTS (
          SELECT 1
          FROM JSON_TABLE(JSON_EXTRACT(r.acl, '$."field_access"."hidden_fields"'), '$[*]' COLUMNS (i FOR ORDINALITY)) AS e
          WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, CONCAT('$."field_access"."hidden_fields"[', e.i - 1, ']'))) AS BINARY) = 'users'))
    OR JSON_CONTAINS_PATH(r.acl, 'one', '$."field_access"."readonly_fields"."users"')
    OR CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, '$."field_access"."readonly_fields"')) AS BINARY) = 'users'
    OR (CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."field_access"."readonly_fields"')) AS BINARY) = 'ARRAY' AND EXISTS (
          SELECT 1
          FROM JSON_TABLE(JSON_EXTRACT(r.acl, '$."field_access"."readonly_fields"'), '$[*]' COLUMNS (i FOR ORDINALITY)) AS e
          WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(r.acl, CONCAT('$."field_access"."readonly_fields"[', e.i - 1, ']'))) AS BINARY) = 'users'))
  )
  AND (
    SELECT COUNT(*)
    FROM JSON_TABLE(
           JSON_MERGE_PRESERVE(
             COALESCE(JSON_KEYS(r.acl, '$."field_access"."hidden_fields"."users"'),   JSON_ARRAY()),
             COALESCE(JSON_KEYS(r.acl, '$."field_access"."readonly_fields"."users"'), JSON_ARRAY())
           ),
           '$[*]' COLUMNS (i FOR ORDINALITY)
         ) AS entry
    JOIN app_user au ON au.app_id = r.app_id
    WHERE CONVERT(JSON_UNQUOTE(JSON_EXTRACT(JSON_MERGE_PRESERVE(
              COALESCE(JSON_KEYS(r.acl, '$."field_access"."hidden_fields"."users"'),   JSON_ARRAY()),
              COALESCE(JSON_KEYS(r.acl, '$."field_access"."readonly_fields"."users"'), JSON_ARRAY())
            ), CONCAT('$[', entry.i - 1, ']'))) USING utf8mb4) COLLATE utf8mb4_bin REGEXP '^[0-9]+$'
      AND au.user_id = CAST(JSON_UNQUOTE(JSON_EXTRACT(JSON_MERGE_PRESERVE(
              COALESCE(JSON_KEYS(r.acl, '$."field_access"."hidden_fields"."users"'),   JSON_ARRAY()),
              COALESCE(JSON_KEYS(r.acl, '$."field_access"."readonly_fields"."users"'), JSON_ARRAY())
            ), CONCAT('$[', entry.i - 1, ']'))) AS UNSIGNED)
  ) > 0;
```

### 3. Rewrite, per record, by hand

Move each reviewed entry to the key for the principal you meant. Take a backup of
`records.acl` first — this is the destructive step.

The entries are **added** to the target list, never written over it: a record that already
has `app_users: [7]` and the legacy `users: [9]` ends with `app_users: [7, 9]`. A value
already in the list is not added twice. On PostgreSQL the existing entries come first; on
MySQL and MariaDB the order is not guaranteed (see below). To move the
entries to `dashboard_users` instead, replace `app_users` with `dashboard_users` everywhere
in the statement. A record whose target is present but not a list (an object, a number,
`null`) is not changed: rewrite that ACL through the record API instead.

Look at the proposed ACL first; the dry run writes nothing. Then run the update and check
that it reports one row. PostgreSQL:

```sql
-- Dry run for one reviewed record.
SELECT id, acl AS current_acl,
       jsonb_set(
         acl #- '{read,users}',
         '{read,app_users}',
         COALESCE((SELECT jsonb_agg(d.v ORDER BY d.n)
                   FROM (SELECT DISTINCT ON (e.v::text) e.v, e.n
                         FROM jsonb_array_elements(COALESCE(acl -> 'read' -> 'app_users', '[]'::jsonb)
                                                   || (acl -> 'read' -> 'users')) WITH ORDINALITY AS e(v, n)
                         ORDER BY e.v::text, e.n) AS d), '[]'::jsonb)
       ) AS proposed_acl
FROM records
WHERE id = :record_id
  AND jsonb_typeof(acl -> 'read' -> 'users') = 'array'
  AND (acl -> 'read' -> 'app_users' IS NULL OR jsonb_typeof(acl -> 'read' -> 'app_users') = 'array');
```

```sql
-- One record, one decision. Repeat per reviewed id; never run this unfiltered.
UPDATE records
SET acl = jsonb_set(
         acl #- '{read,users}',
         '{read,app_users}',
         COALESCE((SELECT jsonb_agg(d.v ORDER BY d.n)
                   FROM (SELECT DISTINCT ON (e.v::text) e.v, e.n
                         FROM jsonb_array_elements(COALESCE(acl -> 'read' -> 'app_users', '[]'::jsonb)
                                                   || (acl -> 'read' -> 'users')) WITH ORDINALITY AS e(v, n)
                         ORDER BY e.v::text, e.n) AS d), '[]'::jsonb)
       )
WHERE id = :record_id
  AND jsonb_typeof(acl -> 'read' -> 'users') = 'array'
  AND (acl -> 'read' -> 'app_users' IS NULL OR jsonb_typeof(acl -> 'read' -> 'app_users') = 'array');
```

MySQL 8.4 and MariaDB (type the record id in place of `:record_id`). Values are compared
as JSON text, so `7` and `7.0` both stay (`7.0` grants nobody). The order of the merged
list is not guaranteed here (`JSON_ARRAYAGG` does not promise one); which principals it
grants does not depend on the order:

```sql mysql
-- Dry run for one reviewed record.
SELECT id, acl AS current_acl,
       JSON_SET(
         JSON_REMOVE(acl, '$."read"."users"'),
         '$."read"."app_users"',
         COALESCE((
           SELECT JSON_ARRAYAGG(JSON_EXTRACT(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), CONCAT('$[', e.n - 1, ']')))
           FROM JSON_TABLE(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), '$[*]' COLUMNS (n FOR ORDINALITY)) AS e
           WHERE NOT EXISTS (
             SELECT 1
             FROM JSON_TABLE(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), '$[*]' COLUMNS (n FOR ORDINALITY)) AS f
             WHERE f.n < e.n
               AND CAST(JSON_EXTRACT(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), CONCAT('$[', f.n - 1, ']')) AS CHAR)
                 = CAST(JSON_EXTRACT(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), CONCAT('$[', e.n - 1, ']')) AS CHAR))
         ), JSON_ARRAY())
       ) AS proposed_acl
FROM records
WHERE id = :record_id
  AND CAST(JSON_TYPE(JSON_EXTRACT(acl, '$."read"."users"')) AS BINARY) = 'ARRAY'
  AND (JSON_EXTRACT(acl, '$."read"."app_users"') IS NULL
       OR CAST(JSON_TYPE(JSON_EXTRACT(acl, '$."read"."app_users"')) AS BINARY) = 'ARRAY');
```

```sql mysql
-- One record, one decision. Repeat per reviewed id; never run this unfiltered.
UPDATE records
SET acl = JSON_SET(
         JSON_REMOVE(acl, '$."read"."users"'),
         '$."read"."app_users"',
         COALESCE((
           SELECT JSON_ARRAYAGG(JSON_EXTRACT(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), CONCAT('$[', e.n - 1, ']')))
           FROM JSON_TABLE(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), '$[*]' COLUMNS (n FOR ORDINALITY)) AS e
           WHERE NOT EXISTS (
             SELECT 1
             FROM JSON_TABLE(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), '$[*]' COLUMNS (n FOR ORDINALITY)) AS f
             WHERE f.n < e.n
               AND CAST(JSON_EXTRACT(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), CONCAT('$[', f.n - 1, ']')) AS CHAR)
                 = CAST(JSON_EXTRACT(JSON_MERGE_PRESERVE(COALESCE(JSON_EXTRACT(acl, '$."read"."app_users"'), JSON_ARRAY()), JSON_EXTRACT(acl, '$."read"."users"')), CONCAT('$[', e.n - 1, ']')) AS CHAR))
         ), JSON_ARRAY())
       )
WHERE id = :record_id
  AND CAST(JSON_TYPE(JSON_EXTRACT(acl, '$."read"."users"')) AS BINARY) = 'ARRAY'
  AND (JSON_EXTRACT(acl, '$."read"."app_users"') IS NULL
       OR CAST(JSON_TYPE(JSON_EXTRACT(acl, '$."read"."app_users"')) AS BINARY) = 'ARRAY');
```

Entries you cannot account for should be **deleted rather than guessed** (`acl #-
'{read,users}'`, or `JSON_REMOVE(acl, '$."read"."users"')` on MySQL and MariaDB). They grant nobody either way; removing them makes that explicit and
keeps the audit query clean.

### 4. Verify

Re-run the audit from step 1. An empty result means no ambiguous entries remain.

## Writing ACLs from now on

```json
{
  "read":  { "app_users": [7], "dashboard_users": [2] },
  "write": { "app_users": [7] }
}
```

Client SDKs have no reason to send `dashboard_users`: an app-user session cannot learn a
dashboard id, and the server requires the ACL's author to be the record's creator.

## Reading ACLs in core code

Go through `Record::appUserIdsIn()` and `Record::dashboardUserIdsIn()`. They are the only
readers, they apply the fail-closed rule in one place, and they drop non-integer entries.
Do not index the array directly — that is how a consumer reintroduces the collision.

## App-user ACLs must name a reader (F4)

A record ACL with no usable `read` grant -- no `read` key, or `read: null` -- reads as
**public**: every app user with read on the collection can read the record, and so can a
public key where the collection allows public reads. That is the documented meaning for
records written by a server key or the dashboard, and it does not change.

App users used to be able to write such an ACL by accident. The owner-only default was
applied only when the ACL was absent or empty, so a create carrying just `write`, just
`field_access`, or `read: null` published the record, and so did an update that set the
ACL to `null` or to a write-only map. An app user's write is now held to the rule that a
reader must be named, and public access must be asked for:

| App-user input | Create | Update (PUT and PATCH) |
|---|---|---|
| no `acl`, `acl: null`, `acl: {}` | owner default: read + write `app_users: [creator]` (unchanged) | `null`: **422** on `acl`; no `acl` key or `acl: {}`: ACL untouched, data applied (unchanged) |
| `write` and/or `field_access`, no `read` | `read.app_users: [creator]` added, the rest kept as sent | **422** on `acl.read` |
| `read: null` | replaced with `read.app_users: [creator]` | **422** on `acl.read` |
| `read: {}` or unknown `read` keys only | dropped by validation, so as above: the full owner default if nothing else was sent, otherwise `read.app_users: [creator]` added and the rest kept | `read` stored as `{app_users: [creator]}`, the rest kept as sent |
| a `read` that grants nobody: empty `app_users`, `users`, `dashboard_users` or `roles` lists, `public: false`, or any mix of them -- e.g. `read: {app_users: []}`, `read: {public: false, app_users: []}` | `read` replaced with `{app_users: [creator]}`; `write` and `field_access` kept as sent | `read` stored as `{app_users: [creator]}`; `write` and `field_access` kept as sent |
| a non-empty `read.app_users` list | stored as sent; the creator is not added (they read via `created_by`) | stored as sent |
| non-empty `read.roles`, `read.dashboard_users` or legacy `read.users`, no non-empty `app_users` | stored as sent; owner-only for app users | stored as sent |
| `read: {public: true}` | public to app users, as before (not to keys, see below) | public to app users, as before (not to keys, see below) |

Nothing is stored when an update is refused, data included. The 422 is the usual
`VALIDATION_ERROR` body. Authorization still comes first: someone who may not change the
ACL at all gets 403 (or 404) whatever ACL they sent.

Why create repairs and update refuses: a create has no ACL yet, and the owner-only
default is what an app user gets everywhere else, so adding the owner's read grant is the
least surprising fix. `write` grants never widen reads and `field_access` can only redact,
so both are kept. An update replaces an ACL the caller can see, and storing something
other than what they sent would hide the mistake. The one repair on update is a `read`
map that names nobody: it is replaced with the creator's grant, as on create, so the
stored ACL names its owner instead of leaving that to `created_by`.

"Names nobody" (`RecordService::readGrantNamesNobody()`) means `read.public` is not
strictly `true` and none of `app_users`, `users`, `dashboard_users` and `roles` is a
non-empty list. Validation keeps an empty list (`read: {app_users: []}` reaches the
service as exactly that), so the test is on the lists' contents, not on which keys are
present. The whole map is replaced rather than merged: an empty list grants nobody and
every check reads `public` with `=== true`, so the dropped keys change no decision for
any principal, and the stored shape is the same whatever empty form was sent. A
non-empty list is never rewritten, even one that admits no app user (`roles`,
`dashboard_users`, the fail-closed legacy `users`); such a record is owner-only for app
users through `created_by`, and its stored ACL does not name the owner.

`acl: {}` (or `[]`) on an update means "no ACL change", as in 1.1.0: the ACL is left
byte-for-byte as it was and the rest of the update applies. Every SDK sends `{}` when a
caller passes an empty ACL object, and responses can show `"acl": {}`, so a round-trip
must not fail. Because nothing about the ACL changes, a collaborator who sends it is not
held to the creator-only ACL check either. An empty ACL never reaches storage, so it
never reads as public. Clients should still omit `acl` to leave it unchanged.

**Unchanged:** server keys, the master key and dashboard sessions may still write an ACL
with no `read` grant (or none at all) and keep the public-to-app-users meaning.
`Record::canPrincipalRead()` is unchanged, so no stored row is reinterpreted.

**Keys do not read `read.public: true`.** "Public" in this section means public to app
users. A public key, and a server key other than the master key, reads a record only when
it carries **no** `read` grant at all (`RecordAuthorizationService::canKeyRead()`); an
explicit `read.public: true` is a grant, so keys get 404 for it (SEC-ACL-06). This is
unchanged in 1.1.2 ([APP_KEYS.md](../APP_KEYS.md)). Two consequences of F4:

- A public key on a public-read collection loses access to records an app user creates
  with no reader (`write` only, `field_access` only, `read: null`). Those rows are now
  owner-only, and used to be readable by the key only because they named no reader.
- Setting `read.public: true` does not give that access back. The only rows a key reads
  are rows with no `read` grant, which an app user can no longer create or set.

An app whose client reads with a public key and no session must keep those records
key-written. This inversion of "explicitly public" and "no grant" is pre-existing; it is
tracked for ADR #33 section 6, which defines public access once for every principal.

### Finding stored records

There is no data migration. Records an app user created or updated before this change may
still carry an ACL with no reader. They stay readable exactly as before. This read-only
query lists them (the `read` test is the same clause the record listing uses):

```sql
SELECT r.id, r.app_id, r.collection_id, r.created_by, r.acl
FROM records r
WHERE r.created_by IS NOT NULL
  AND r.deleted_at IS NULL
  AND COALESCE(jsonb_typeof(r.acl -> 'read'), 'null') = 'null'
ORDER BY r.app_id, r.id;
```

MySQL 8.4 and MariaDB:

```sql mysql
SELECT r.id, r.app_id, r.collection_id, r.created_by, r.acl
FROM records r
WHERE r.created_by IS NOT NULL
  AND r.deleted_at IS NULL
  AND COALESCE(CAST(JSON_TYPE(JSON_EXTRACT(r.acl, '$."read"')) AS BINARY), 'NULL') = 'NULL'
ORDER BY r.app_id, r.id;
```

Drop the `created_by` filter to include key- and dashboard-written rows, where no `read`
grant is usually intended. Review each row with the app owner; only they know whether it
was meant to be public. To close one, the record's creator or a master key sets an
explicit ACL through the record API, for example
`{"read": {"app_users": [<creator>]}, "write": {"app_users": [<creator>]}}`, or
`{"read": {"public": true}}` to keep it public to app users on purpose. Note that the
second form also ends key access to the row (see above): a row that public or server keys
must keep reading has to stay without a `read` grant until ADR #33 section 6 lands.
