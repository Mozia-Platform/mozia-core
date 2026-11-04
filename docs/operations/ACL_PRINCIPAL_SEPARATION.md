# ACL Principal Separation (FIX-02D)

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

### 3. Rewrite, per record, by hand

Move each reviewed entry to the key for the principal you meant. Take a backup of
`records.acl` first — this is the destructive step.

```sql
-- One record, one decision. Repeat per reviewed id; never run this unfiltered.
UPDATE records
SET acl = jsonb_set(
      acl #- '{read,users}',
      '{read,app_users}',           -- or '{read,dashboard_users}'
      acl -> 'read' -> 'users'
    )
WHERE id = :record_id
  AND jsonb_typeof(acl -> 'read' -> 'users') = 'array';
```

Entries you cannot account for should be **deleted rather than guessed** (`acl #-
'{read,users}'`). They grant nobody either way; removing them makes that explicit and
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
