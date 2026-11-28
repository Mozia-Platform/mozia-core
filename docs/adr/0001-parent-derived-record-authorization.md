# ADR 0001: Parent-derived record authorization and a server-assigned author

| | |
|---|---|
| **Status** | Proposed (design only; no code in this change) |
| **Date** | 2026-11-28 |
| **Target release** | Core 1.2.0 (minor, additive, opt-in per collection) |
| **Depends on** | Core 1.1.1: F4 (fail-closed app-user ACLs), F5 (rate limit), N3 (realtime event identity), F6 (authorize before validate; readable relation targets by default for app users) and N1 (public-key ACL visibility) |
| **Findings closed** | F1 (no revocation of history), F2 (sender impersonation), F3 (message injection); N2 as a side effect |
| **Decision owner** | Core owner (decision D2 of the 38D.0 report: approve generic primitives instead of chat-specific code or a relay) |

Paths are relative to the repository root. Line numbers refer to `main` at `8080032`
(the v1.1.0 code plus documentation).

---

## 1. Context

### 1.1 How a record is authorized today

Every app-user record request passes, in order:

1. `mozia.app-auth`, `throttle:sdk`, `mozia.quota`, `mozia.scope` (`Modules/Records/routes/api.php:6`);
2. `RecordController::authorizeRecordAction` (`Modules/Records/app/Http/Controllers/RecordController.php:98-117`);
3. the collection gate `RecordAuthorizationService::collectionAllows` (`Modules/Records/app/Services/RecordAuthorizationService.php:82-97`, default deny through `Collection::appUserCan`, `Modules/Collections/app/Models/Collection.php:60-69`);
4. the record ACL: `Record::canPrincipalRead` / `canPrincipalWrite` (`Modules/Records/app/Models/Record.php:73-128`).

Each record is judged **only by its own ACL**. Nothing is inherited from a related record. The
same per-record rule is re-implemented, deliberately in lockstep, in six more places:

| Surface | Where | Rule used |
|---|---|---|
| Listing and query (SQL) | `app/Support/Query/RecordReadScope.php:116-218` | PostgreSQL translation of `canPrincipalRead` / `canUserRead`; model evaluation on other drivers (`:133-142`) |
| Defence in depth | `RecordService::filterByAcl` (`Modules/Records/app/Services/RecordService.php:77-126`) with the REL-03 guard (`:134-153`) | model methods per row |
| `?include=` | `app/Support/Schema/RecordRelationResolver.php:118-124`, `:189-224` | model methods per related row |
| Realtime | `app/Jobs/BroadcastRealtimeEventJob.php:161-196` | model methods on a **snapshot** (`:296-309`) |
| Search plugin | `plugins/search/SearchService.php:185-212` | model methods per row |
| Devtools (dashboard) | `app/Http/Controllers/Api/DevtoolsController.php:39`, `:76` | `canUserRead` |
| Key principals | `RecordAuthorizationService::canKeyRead` (`:107-124`) and the key branches above | "no `read` key" only |

### 1.2 The findings this ADR closes (runtime-confirmed)

Evidence: Release 38D.1b, CircleCI pipeline #11 job #40 against Core `d0b4a8c` (v1.1.0),
PostgreSQL 16.16, Reverb. 35 cases: 17 PASS, 18 XFAIL, 0 XPASS, 0 FAIL.

**F1. Removed members keep access to history (High).**
- `Record.php:89-92`: the creator shortcut (`created_by === appUserId`) grants read on every
  record a user ever created, whatever the ACL says.
- `Record.php:123-125`: the same shortcut grants write.
- `RecordService.php:291-293` replaces one record's ACL. `canChangeAcl`
  (`RecordAuthorizationService.php:157-164`, enforced at `RecordController.php:271-274`) lets only
  that record's creator change it. Nobody can revoke a member from messages other members wrote.
- Runtime: after removal, Bob still reads another member's message over GET and query
  (SEC-REVOKE-02), reads **his own** message (SEC-REVOKE-03), and receives a live `record.updated`
  (SEC-REVOKE-04). A late joiner sees 1 of 2 messages (SEC-REVOKE-05). Only the conversation
  record and the creator's own re-scoped message close (SEC-REVOKE-01 PASS).

**F2. Sender identity is client-chosen (High).**
- `created_by` is server-set (`RecordService.php:181`, stored at `:225`) but returned only to the
  creator and to managing principals (`Modules/Records/app/Transformers/RecordResource.php:60-68`,
  `aclIsVisibleTo` `:116-139`). Other readers get `is_owner: false`.
- Included records (`RecordRelationResolver::normalizeRecord`, `:252-274`) and realtime payloads
  (`BroadcastRealtimeEventJob::recordPayload`, `:199-214`) carry neither field. The realtime
  snapshot does not even contain `created_by` (`app/Realtime/RealtimeEventBroadcaster.php:48-55`;
  N2).
- A `relation → app_users` field only proves the id exists
  (`app/Support/Schema/RecordSchemaValidator.php:151-180`).
- Runtime: a forged `sender_id` is accepted (201). The reader's fields are
  `app_id, collection_id, created_at, data, id, is_owner, updated_at`; the realtime record has
  `created_at, data, id, updated_at` (SEC-SENDER-01/02).

**F3. Messages injected into another conversation (High).**
- Creating a child needs only the collection's `create` permission
  (`RecordAuthorizationService.php:29-32`).
- The relation check is existence-only: `Record::query()->where('app_id')->where('collection_id')->whereIn('id')->count()`
  (`RecordSchemaValidator.php:209-217`). The caller's access to the target is never consulted.
- ACL ids are only type-checked (`Modules/Records/app/Http/Requests/StoreRecordRequest.php:28-49`).
  The client chooses who can read what it writes, including users that do not exist yet.
- Runtime: Carol, with no access to the conversation, created a message in it (201). A member saw
  it over REST and received it live (SEC-INJECT-01).
- **Status after 1.1.1 (F6).** An app user's relation to a record they cannot read is refused
  exactly like a relation to a missing record (section 1.5), so Carol's create is refused with 422
  on `data.conversation_id`. What stays open for 1.2.0: a user who can **read** the parent may
  still create children in it (no read-only members), and the client still chooses the child's
  ACL. Under the 1.1.1 compatibility override F3 reopens entirely.

### 1.3 Approved target policies

From `mozia-examples/docs/CHAT_PLAN.md`, "Target security contract" (owner-approved):

1. Current authorized members may read the complete conversation history.
2. Removed members immediately lose server-side access to historical and future messages,
   including messages they authored.
3. Existing messages remain stored after membership removal.
4. The authenticated sender identity comes from Core, not from client-controlled fields.
5. Sending messages and administering membership are separate permissions.
6. Membership administration is creator-only at first, extensible to administrative roles.
7. Inherited child permissions must not bypass the parent's policy through permissive ACLs or
   creator ownership.
8. Public access requires an explicit public-read grant.
9. Invalid ACL input fails closed.
10. REST, query, includes and realtime enforce equivalent access rules.

### 1.4 Why a single `inherit_from` flag is not enough

The 38D.0 report first sketched `access: { inherit_from: "conversation_id" }`. Taken alone, that
flag leaves these gaps, each of which this ADR closes explicitly:

| Gap | Consequence if only "child readable iff parent readable" is implemented | Section |
|---|---|---|
| Read and post are the same right | every reader may post; read-only members (announcement channels, auditors) are impossible; or, reusing `write`, every poster becomes a membership editor | 2.2 |
| No membership-administration right | "who may change the parent ACL" stays creator-only with no extension point (policy 6) | 2.3 |
| Child ACLs and the creator shortcut still grant | a sender grants outsiders read on their message; a removed author keeps their own messages (`Record.php:89-92`) | 2.4 |
| No rule for changing the parent field | a member moves a message into a conversation they cannot post to (PATCH `conversation_id`) | 2.5, 3.6 |
| No create-time check beyond read | F3 stays open for read-only members (1.1.1 already refuses users who cannot read the parent, and its relation errors are no longer an oracle, 1.5) | 3.5 |
| Realtime evaluates the snapshot only | no signal at removal time; the client keeps rendering history it may no longer read | 3.8 |
| No parent lifecycle | `on_delete` is validated (`app/Support/Schema/CollectionSchemaValidator.php:78-80`) but enforced nowhere; deleting a parent leaves orphans with undefined access | 5.2 |
| No identifier canonicalisation | relation values may be numeric strings (`RecordSchemaValidator.php:222-238`); an SQL join and the PHP check would disagree on `"12"`, `"12.0"` or `"1e1"` | 3.2 |
| No depth or cycle rule | relations may target their own collection (`CollectionSchemaValidator.php:58-71`) | 5.4 |
| No author | F2 stays open | 4 |
| No key or public semantics | public keys read "no `read` key" rows but not `read.public: true` rows (SEC-ACL-06) | 6 |

### 1.5 Relation targets in Core 1.1.1 (agreed security model)

Owner-agreed for 1.1.1 and the baseline this ADR builds on:

- An app user's relation to a record (any relation field whose target is a collection, create,
  `PUT` and `PATCH`, `mode: one` and `mode: many`) requires the target to be **readable** by that
  app user: the target collection's app-user `read` gate, then the record's read ACL, which is
  exactly what `GET /records/{id}` answers. This is the default.
- An unreadable target and a missing one are indistinguishable: same status, error key, message,
  error order and other fields' errors (`RelationAccessGuard`, `docs/operations/IDENTIFIER_DISCLOSURE.md`).
- The compatibility override `MOZIA_RECORDS_RELATION_REQUIRE_READABLE=false`
  (`mozia.records.relation_require_readable`) is global, explicit and documented as **reopening
  the vulnerability** (the oracle and F3). It is a bridge, not a policy.
- Keys and dashboard principals keep the existence-only check. Relations to `app_users` keep it
  too (there is no "readable app user"; a documented residual).
- **Advanced per-relation authorization policies belong to 1.2.0** (decision D7): per-field
  exceptions, allow-lists, and the parent rights of this ADR.

---

## 2. Decision

Core gains one **generic, opt-in, collection-level access policy**. Nothing in it is
chat-specific: the same configuration serves comments under posts, tasks under projects and line
items under orders.

### 2.1 Configuration and storage

A new nullable `jsonb` column `collections.access_policy` (section 8 explains why a column rather
than the schema JSON). Absent or `null` means today's behaviour exactly.

On the **child** collection (for example `messages`):

```json
{
  "version": 1,
  "parent": {
    "field": "conversation_id",
    "create_child": "read",
    "child_read_acl": "reject"
  },
  "author": {
    "expose": true,
    "field": "sender_id"
  }
}
```

On the **parent** collection (for example `conversations`), optional:

```json
{
  "version": 1,
  "manage": "creator"
}
```

| Key | Values | Default | Meaning |
|---|---|---|---|
| `parent.field` | name of a schema field | required | the relation that names the parent; see validation below |
| `parent.create_child` | `read`, `write`, `acl` | `read` | which parent right lets a principal create a child (2.2) |
| `parent.child_read_acl` | `reject`, `narrow` | `reject` | whether app users may send their own `acl.read` on a child (2.4) |
| `author.expose` | boolean | `false` | return `author {id, name}` to readers (4) |
| `author.field` | name of a `relation → app_users` schema field, or absent | absent | Core fills this field with the caller and refuses other values (4.3) |
| `manage` (parent side) | `creator`, `creator_and_acl` | `creator` | who may change the parent's membership (2.3) |

**Validation when the policy is saved** (new `CollectionAccessPolicyValidator`, called from the
collection store and update paths next to `CollectionSchemaValidator`):

- `parent.field` exists in the collection's schema, `type: relation`, `mode: one`,
  `required: true`, and its `target_collection` is a record collection of the **same app**
  (not `app_users`, not the collection itself).
- The target collection's id is resolved and stored in the policy as `parent.collection_id`.
  Enforcement uses the id, never the name: `target_collection` is a name
  (`RecordSchemaValidator.php:182-185`), and collections can be renamed
  (`Modules/Collections/app/Http/Requests/UpdateCollectionRequest.php:29-32`), so a rename would
  otherwise re-point every child at a different collection. Renaming either collection, or
  editing the schema so that the field no longer satisfies these rules, is refused with 422 while
  the policy references it.
- **Exactly one level**: the target collection must not itself have a `parent` policy, and a
  collection that is the target of any `parent` policy cannot be given one (5.4).
- The field's `on_delete` must be `restrict` or `cascade` (5.2).
- Unknown keys, unknown values or a wrong `version` are refused with 422. A stored policy that
  cannot be parsed (hand-edited) **fails closed**: app users and public keys are denied every
  action on the collection and an error is logged, the same default-deny as `appUserCan`.
- Only principals that may change `app_user_permissions` today (dashboard managers, secret and
  master keys) may set the policy. The column is added to `Collection::$hidden` and returned only
  where the permission maps are.

### 2.2 Three separate rights on the parent

For a principal P, a child C and its parent R (the record named by `C.data[parent.field]`):

| Right | Granted when | Used for |
|---|---|---|
| **read** | P may read R under R's own read rule (`canPrincipalRead` on R, including R's own creator) | reading, listing, including, searching and receiving C |
| **create_child** | P holds **read** on R **and** the configured source grants it: `read` (any reader may post, the default); `write` (R's creator or `R.acl.write.app_users`); `acl` (R's creator or a new ACL side `R.acl.create_child.app_users`) | creating C, and updating or deleting one's own C (2.5) |
| **manage** | P may change R's membership: see 2.3 | changing R's `acl.read` and `acl.create_child` |

`create_child` always implies `read`: nobody may post into a conversation they cannot read.
The `acl` source is what makes read-only members possible (announcement channels): readers in
`acl.read`, posters in `acl.create_child`.

### 2.3 Who manages membership (policy 5 and 6)

- **`manage: "creator"` (default, today's rule).** Only R's creator may change R's ACL, exactly as
  `canChangeAcl` does now (`RecordAuthorizationService.php:157-164`). No parent-side policy is
  needed for this; every collection already behaves so.
- **`manage: "creator_and_acl"` (the extension point).** R's creator, plus app users listed in a
  new ACL side `R.acl.manage.app_users`, may change R's membership. A delegated manager may change
  only the membership sides (`acl.read`, `acl.create_child`). Changing `acl.write`,
  `acl.manage`, `acl.field_access`, or removing R's creator from any side, stays creator-only
  (403). This keeps "admins" from taking over a conversation or escalating each other (D3).
- **Roles.** App users have no roles in Core today (roles in ACLs are dashboard roles,
  `Record.php:487-494`). When app-user roles exist, `acl.manage` (and `acl.create_child`) accept
  `roles` the same way `acl.read` does for dashboard users. The policy value does not change.
- **Data versus membership.** Changing R's `data` (for example a display-only `member_ids`) stays
  governed by R's `write` side, unchanged. Membership is the ACL, never `data`.
- `StoreRecordRequest` and `UpdateRecordRequest` must declare rules for `acl.create_child.*` and
  `acl.manage.*` (same shape as `acl.read.app_users`), because `validated()` drops undeclared keys
  (`StoreRecordRequest.php:24-27`).

### 2.4 A child's own ACL may only narrow (policy 7)

The effective read decision for an inheriting child is:

```
read(P, C) = read(P, R)  AND  narrowing(P, C)
```

- `read(P, R)` is mandatory. Nothing on the child can bypass it: not the child's `acl.read`, not
  `read.public: true`, and **not the child's creator**.
- `narrowing(P, C)` is true when `C.acl.read` holds no grant list: it is absent or `null`, or an
  object with none of the keys `app_users`, `dashboard_users`, `users`, `roles` (for example `{}`
  or Core's own marker `{"parent": true}`). If it holds any grant list, then an app user P must be
  in `app_users` **or be C's creator**; a dashboard member is judged by `dashboard_users` and
  `roles` the same way. A `read` that is not an object (malformed) narrows to C's creator only.
  The creator shortcut survives only inside the narrowing term, where it can never outlive the
  parent term. Counting every grant key (not only `app_users`) matters for legacy rows: a child
  readable only by `dashboard_users` must not become readable to every parent member.
- `read.public: true` on a child has no effect under inheritance (a child cannot be made public on
  its own; section 6).

What app users may write:

- `child_read_acl: "reject"` (default): an app-user create or update that sends `acl.read` gets
  **422 `ACL_INHERITED`**. Core stores `acl.read = {"parent": true}`. `acl.write` is accepted: it
  can only let other current posters edit the message (2.5).
- `child_read_acl: "narrow"`: an app user may send `acl.read.app_users`; it is stored and
  evaluated as narrowing (private replies, drafts visible to a subset).
- Rows already stored with an `acl.read` list (legacy rows, key-written rows) are **always**
  evaluated as narrowing, in both modes. Ignoring them would widen access.

`{"parent": true}` is chosen so the stored row fails closed if inheritance is ever switched off:
under the plain rule a `read` object with no grant lists is owner-only (`Record.php:81-99`; and
F4 keeps it so).

The F4 owner-only default on create (`RecordService.php:187-192`, and its 1.1.1 successor) is
**not** applied on inheriting collections. There "no `read` grant" means "the parent decides",
which is safe because the parent term is mandatory.

### 2.5 Writes on inheriting children

| Action | App-user rule |
|---|---|
| create | collection `create` gate AND `create_child(P, R)` at commit time (3.5) |
| update | collection `update` gate AND `create_child(P, R)` AND (P is C's creator OR P in `C.acl.write.app_users`). The parent field is immutable (422 `PARENT_IMMUTABLE`) |
| delete | collection `delete` gate AND `create_child(P, R)` AND (P is C's creator OR P in `C.acl.write.app_users`) |
| change `C.acl` | C's creator only (today's rule) AND `create_child(P, R)`; subject to `child_read_acl` |

So a removed member can no longer edit or delete their own messages (policy 2), and a
member cannot edit another member's message (SEC-ISO-05 stays PASS). Whether a parent manager may
delete other members' children (moderation) is open decision D8; the default is no.

### 2.6 Membership removal keeps the data (policy 3)

Removal is a single write to R's ACL. No child row is touched. Messages stay stored, readable by
the remaining members, and become readable again to a re-added member. Whether a removed member's
own messages should instead be deleted or redacted is D4 (recommended: keep).

### 2.7 Key and dashboard principals

| Principal | read of an inheriting child | create, update, delete |
|---|---|---|
| master key | everything (unchanged) | bypasses the parent rights; the parent must still exist in the same app and the declared collection, with a canonical id |
| secret key (non-master) | key read rule on R AND key read rule on C (today: "no `read` key" rows only, `canKeyRead` `:121-123`; see N4) | as master, without the read bypass; may move a child (3.6) |
| public key | `public_key_permissions.read` on the child collection AND R is public to keys AND C does not narrow (6) | never (no write capability) |
| dashboard owner, super admin | everything (`RecordReadScope::forDashboardUser`, `:90-99`) | unchanged |
| other dashboard member | `canUserRead(R)` AND narrowing for that user | parent must be readable to them (`canUserRead(R)`) |

Keys bypassing `create_child` is documented: a server key is the application's backend and is
trusted to stamp membership itself.

---

## 3. Enforcement points

The design goal is **one decision function with one SQL translation**, called by every surface,
so that no call site can fall back to the per-record rule by omission.

### 3.1 New components

- `App\Support\Access\CollectionAccessPolicy`: immutable value object parsed from
  `collections.access_policy`; a malformed policy parses to "deny".
- `App\Support\Access\ParentAccessCache`: loads parent rows by `(app_id, parent_collection_id, id)`,
  batch-prefetched for a page (one query for all distinct parent ids), **scoped to one request or
  one queue job, never shared across them** (the REL-04 lesson in `Record.php:265-272`: a cached
  access answer outlives a revocation). Columns loaded: `id, app_id, collection_id, acl, created_by, deleted_at`.
- `App\Support\Access\RecordAccess`: `canRead`, `canWrite`, `canCreateChild`, `canManage` for any
  principal kind, composing the parent and narrowing terms of 2.2 and 2.4.

### 3.2 Canonical parent id

On inheriting collections the parent field must hold a **positive JSON integer of at most 18
digits**. App-user and key writes normalise a string of digits to an integer before storage, and
refuse anything else (`"12.0"`, `"1e1"`, floats, arrays: 422 on `data.<field>`). The PHP rule
reads `is_int($v) && $v > 0 && $v < 10**18 ? $v : null`; the SQL rule (3.4) is the same test
written as a JSON type check plus `^[1-9][0-9]{0,17}$`, so the two cannot disagree on a value. A row that is not canonical (for example a legacy row written before the
policy was enabled) has no parent and **fails closed**. This also lines up with the typed query
contract: `where conversation_id = 5` matches only JSON numbers
(`app/Support/Query/RecordQueryBuilder.php:579-585`).

### 3.3 `Record::canPrincipalRead` / `canPrincipalWrite` / `canUserRead`

These stay the public entry points, because every surface already calls them
(`RecordReadScope.php:164-165`, `RecordService.php:91`, `RecordRelationResolver.php:196-211`,
`BroadcastRealtimeEventJob.php:192-195`, `SearchService.php:196-202`, `DevtoolsController.php:39,76`).
They become policy-aware:

```
canPrincipalRead(P):
    if P is master: true
    policy = policy of this record's collection (per-request memo)
    if policy has no parent: today's rule (after F4)
    R = ParentAccessCache.get(app_id, policy.parent.collection_id, canonicalParentId(data))
    if R is null or soft-deleted or in another app: false
    if not ownReadRule(R, P): false            # R's own rule, including R's creator
    return narrowing(this, P)                   # C's creator counts only here
```

`canPrincipalWrite` follows 2.5. The rule that today's methods implement moves into a protected
`ownReadRule` / `ownWriteRule` so it can be applied to the parent. `canKeyRead` and the key
branches of `filterByAcl`, `RecordRelationResolver::canReadRecord` and `SearchService::canRead`
call `RecordAccess` instead of re-implementing "no `read` key" a fourth and fifth time.

### 3.4 `RecordReadScope` (SQL) and `RecordQueryBuilder`

`RecordReadScope::apply` (`:116-143`) gains a branch for inheriting collections. The parent
predicate is **the existing `applyPostgres` predicate (`:191-218`) applied to the alias `p`**, so
parent and plain records can never be judged by two different translations. For an app user
`:me` on child collection `:child` with parent collection `:parent`:

```sql
-- outer query: records WHERE collection_id = :child  (RecordQueryBuilder.php:145)
AND EXISTS (
  SELECT 1
  FROM records AS p
  WHERE p.collection_id = :parent            -- partition pruning; PK is (id, collection_id)
    AND p.app_id = :app
    AND p.deleted_at IS NULL
    AND p.id = CASE                           -- canonical JSON integer only (3.2); CASE, not
                 WHEN jsonb_typeof(records.data->'conversation_id') = 'number'   -- AND, so the
                  AND (records.data->>'conversation_id') ~ '^[1-9][0-9]{0,17}$'  -- cast never
                 THEN (records.data->>'conversation_id')::bigint                 -- sees a bad
               END                                                               -- value
    AND (   COALESCE(jsonb_typeof(p.acl->'read'), 'null') = 'null'      -- R's own rule,
         OR (p.acl->'read'->'public') = 'true'::jsonb                    -- generated by the
         OR p.created_by = :me                                           -- same builder as
         OR <integer :me in p.acl->'read'->'app_users'> )                -- applyPostgres
)
AND (   COALESCE(jsonb_typeof(records.acl->'read'), 'null') = 'null'          -- narrowing (2.4):
     OR (    jsonb_typeof(records.acl->'read') = 'object'                     -- no grant list
         AND NOT jsonb_exists_any(records.acl->'read',
                                  ARRAY['app_users', 'dashboard_users', 'users', 'roles']))
     OR records.created_by = :me
     OR <integer :me in records.acl->'read'->'app_users'> )
```

- The `<integer :me in …>` fragments are `orIntegerIdIn` (`:226-235`), parameterised by alias.
- PostgreSQL does not promise left-to-right evaluation of `AND`, so the canonical-id test and the
  cast sit in one `CASE`. `jsonb_exists_any` is used instead of the `?|` operator, whose `?`
  collides with PDO placeholders.
- Non-PostgreSQL drivers keep the model-evaluated path (`:133-142`), which now calls the
  policy-aware model method with a prefetched `ParentAccessCache`, so it stays exact by
  construction.
- **Counts and cursors.** The scope is applied before `count()`, the window and the cursor
  (`RecordQueryBuilder.php:149-165`), so `meta.total` counts readable children only (contract
  C8.1) and cursors are built from readable rows. Cursors are unsigned but scoped
  (`:356-363`); a forged cursor gains nothing.
- **Cache.** `RecordReadScope::isCacheable` stays `FULL`-only (`:106-109`, `QueryCache.php:28-33`).
  An inherited scope is never cached, because a parent ACL write does not invalidate child query
  caches.
- **Hidden-field queries.** `rejectHiddenFieldQuery` (`RecordController.php:40-77`) is unchanged.

### 3.5 Create authorization (F3)

In `RecordService::create` (`:172-243`), for an inheriting collection and an app-user principal,
**inside the transaction and before the insert**:

1. canonicalise the parent id (3.2);
2. `SELECT … FROM records WHERE app_id = ? AND collection_id = :parent AND id = ? AND deleted_at IS NULL FOR SHARE`;
3. if the row is missing **or not readable by P**: 422 on `data.<field>` with one message for
   both cases, so the error is not an existence oracle (F6). It reuses the 1.1.1 message
   ("The conversation_id relation references missing records in conversations."), so inheriting
   and non-inheriting fields answer alike. This check is part of the policy: it applies even
   when the 1.1.1 override `mozia.records.relation_require_readable` is off;
4. if readable but `create_child` is not granted (read-only member): **403 `PARENT_FORBIDDEN`**.
   The parent's existence is not secret to someone who can read it;
5. apply `child_read_acl` (2.4) and `author.field` (4.3);
6. insert.

`FOR SHARE` serialises the check with a concurrent membership change on the same parent: either
the message commits while the sender was a member, or the removal commits first and the create
is refused. Without the lock, a send racing a removal could commit after the removal.

For non-inheriting relations, 1.1.1 already requires an app user's relation target to be
readable, by default and for every relation field (`RelationAccessGuard`, section 1.5); key and
dashboard principals keep the existence-only check in `RecordSchemaValidator::validateRelationValue`
(`:138-220`). 1.2.0 does not change that default. Per-relation policies on top of it (per-field
exceptions, allow-lists) are the separate, generic decision D7.

### 3.6 Update authorization and moving a child

- In `RecordController::update` (`:260-284`) and `RecordService::update` (`:247-322`): the
  rules of 2.5. For app users the parent field is immutable: a different value gets
  **422 `PARENT_IMMUTABLE`**; the same value is accepted.
- Secret and master keys may move a child. A move is authorized on **both** parents in the sense
  that the target must exist in the same app and declared collection with a canonical id; key
  principals hold no membership to check. The realtime job already compares previous and current
  snapshots (`BroadcastRealtimeEventJob.php:133-151`), so members of the old parent receive
  `record.removed` and members of the new one `record.created`.
- `UpdateRecordRequest` validates before authorization today (F6). After 1.1.1 authorizes first,
  the 404/422 order is uniform, and the parent rules run after that.
- ACL changes on children follow 2.4 and 2.5; ACL changes on parents follow 2.3.

### 3.7 Delete

`RecordController::destroy` (`:293-305`) uses `canDelete`, which uses `canPrincipalWrite`, and so
follows 2.5. Parent deletion is section 5.2.

### 3.8 Realtime

**Per-event delivery (`BroadcastRealtimeEventJob`).**
- `RealtimeEventBroadcaster` adds `created_by` to the snapshot (`:48-55`) and `recordFromSnapshot`
  sets it (`BroadcastRealtimeEventJob.php:296-309`). This fixes N2 and is required for the
  narrowing term and the author.
- `isVisible` (`:161-196`) calls the policy-aware model method. The parent is loaded from the
  database **at dispatch time** (its **current** ACL, not a snapshot), once per job through a
  job-local `ParentAccessCache`, never once per recipient and never across jobs.
- The collection is already re-read per job (`:63-70`); the policy is read with it.
- A membership removal committed before the job runs means the removed member is not a recipient.
  An event whose recipients were resolved just before a removal committed may still reach them;
  that window is the job's own run time and is documented (realtime is Beta and best-effort).

**Membership-change signal.** Re-evaluating on the next event stops delivery, but the client
keeps rendering history it may no longer read. So:
- When a record of collection X is updated and its `acl` changed, and X is the parent of any
  inheriting collection in the app (a per-app map rebuilt when policies change), the broadcaster
  also dispatches a `BroadcastParentAccessChangeJob(app, X, parent id, previous ACL, current ACL)`.
- For each subscription on each inheriting child collection, the job compares `read(P, R)` under
  the previous and the current ACL, in memory (no query per recipient):
  - lost access: send **`access.revoked`** `{collection_id, parent: {collection_id, id}}`;
  - gained access: send **`access.granted`** with the same shape (the client re-queries history).
- Parent deletion sends `access.revoked` with `reason: "parent_deleted"` to everyone who could read
  the parent.
- The payloads carry no record data and only a parent id the recipient could already read.
- Duplicate suppression depends on N3 (1.1.1): it must be keyed on a monotonic event id, not the
  whole-second `updated_at` (`BroadcastRealtimeEventJob.php:277-291`), or a revocation can be
  dropped exactly as RT-DEDUP-01 showed for `record.removed`.
- `@mozia/js` 0.3.0 binds only `record.created`, `record.updated`, `record.deleted` and
  `record.removed` (`dist/index.js:456-469`), so older clients ignore the new events. Server-side
  enforcement does not depend on them.

**Subscribe time.** Subscribing to a child collection with `where conversation_id = c` as a
non-member stays accepted and silent (SEC-ISO-02 PASS today). Refusing it would be an oracle
unless uniform; not changed.

### 3.9 Includes, search, devtools, filterByAcl

- `RecordRelationResolver` (`:118-124`): related rows are prefetched with their parents and judged
  by `RecordAccess`. An included child of an inheriting collection is judged by its own parent,
  not by the record that includes it.
- `SearchService::canRead` (`:185-212`) and `DevtoolsController` (`:39`, `:76`) call the
  policy-aware methods; both get a request-local `ParentAccessCache`.
- `filterByAcl` (`RecordService.php:77-126`) stays as defence in depth. Its REL-03 guard
  (`:134-153`) already withholds cursors and the total and logs when SQL and model disagree; that
  guard is the alarm for any drift between 3.3 and 3.4 and must stay.

---

## 4. Server-authoritative sender

### 4.1 `author`

With `author.expose: true` on a collection, every principal that may read a record gets:

```json
"author": { "id": 42, "name": "Alice" }
```

- `id` is `created_by`; `name` is `app_users.name` read at response or dispatch time. No email,
  verification state or other profile data: the same projection `RecordRelationResolver` already
  gives app users (`:300-313`).
- `author` is `null` when `created_by` is `null`: key- and dashboard-written records, and records
  whose author account was deleted (the foreign key is `ON DELETE SET NULL`,
  `database/migrations/2026_11_09_000001_restore_records_foreign_keys_after_partitioning.php:16`).
- Exposing `author.id` to readers is deliberate and is why the setting is opt-in: on existing
  collections it would newly reveal who wrote shared records.

### 4.2 Relation to `created_by`

- `created_by` keeps its meaning (authorship and audit) and its visibility rule
  (`RecordResource.php:68`; after N1, only the creator, secret and master keys, and managing
  dashboard members). `author` is the reader-facing projection.
- `created_by` confers **no access** on inheriting children beyond the narrowing term (2.4).
- `is_owner` is unchanged.

### 4.3 Server-filled author field

`author.field` names a `relation → app_users` field (for example `sender_id`) that Core fills:

- app-user create: absent is filled with the caller; equal to the caller is accepted; any other
  value is **422 `FIELD_SERVER_ASSIGNED`** on `data.<field>`;
- app-user update: the field is immutable (same 422 for a different value);
- key writes may set it (server imports), and must name an app user of the same app.

This is for apps that want to filter by sender in `data` (`where sender_id = me`). Readers should
still trust `author`; the docs mark other client-written identity fields as untrusted.

### 4.4 Surfaces

| Surface | Change |
|---|---|
| REST show, list, query | `RecordResource` adds `author` when exposed (one batched `app_users` lookup per response) |
| `?include=` | `normalizeRecord` (`RecordRelationResolver.php:252-274`) adds `author` when the related collection exposes it |
| Realtime | `recordPayload` (`BroadcastRealtimeEventJob.php:199-214`) adds `author`; the name is resolved once per job |
| Public keys | no `author` (N1 interplay; D13). A public key cannot read inheriting children of non-public parents anyway |

---

## 5. Relation safety and lifecycle

### 5.1 Relation updates

Immutable for app users (3.6). The only way to "move" a message is a key write.

### 5.2 Parent deletion

Today records are soft-deleted (`Record.php:19`) and `on_delete` is validated
(`CollectionSchemaValidator.php:78-80`) but never enforced: no code reads it outside the validator
and the collection requests. For inheritance fields this ADR makes it enforced:

- **Fail closed, always.** The EXISTS of 3.4 requires `p.deleted_at IS NULL`, so the moment a
  parent is soft-deleted its children are unreadable to everyone but master keys and dashboard
  owners. This holds whatever `on_delete` says.
- **`restrict`:** deleting a parent that still has children is **409 `PARENT_HAS_CHILDREN`**
  (one indexed existence query per inheriting child collection).
- **`cascade`:** children are soft-deleted with the parent. Up to a configured batch size in the
  same transaction; beyond it, the parent is deleted in the transaction and the children by a
  queued job (they are already unreadable through the fail-closed rule meanwhile). Per-child
  realtime events are suppressed; one `access.revoked` (`parent_deleted`) is sent instead.
- **`nullify`** is refused for inheritance fields: a child with no parent is unreadable, so
  "nullify" would silently turn into "hide".
- Restoring a soft-deleted parent restores access; cascaded children are restored with it only by
  an explicit operator action (not automatic).

General `on_delete` enforcement for non-inheriting relations stays out of scope and is listed as
a follow-up (it changes behaviour for existing apps).

### 5.3 Cross-app and cross-collection references

- The parent lookup always constrains `app_id` and `collection_id = parent.collection_id`
  (3.4, 3.5). The `mozia.scope` middleware does not cover relation targets, so this is the
  control.
- The records foreign key `(collection_id, app_id) → collections(id, app_id)` (REL-07A) already
  prevents a record from naming another app's collection.

### 5.4 Cycles and depth

Exactly one level: a parent collection cannot itself inherit, and an inheriting collection cannot
be a parent (2.1). Self-referencing relations stay legal for non-inheriting fields. Multi-level
trees (threads under channels under workspaces) need a chained EXISTS or a materialised path and
are deferred.

### 5.5 Null or missing parent

The field is `required`, `mode: one`, canonical. A null, missing, non-canonical or unreadable
parent means no access (read) and 422 (write).

---

## 6. Public semantics

**Today (runtime observation SEC-ACL-06, SEC-PUBKEY-01):**

| Record ACL | App users (collection read) | Public key (collection public read) |
|---|---|---|
| no `read` key / `read: null` | readable (`Record.php:81-83`) | readable (`canKeyRead` `:121-123`) |
| `read.public: true` | readable (`:85-87`) | **not readable** |
| `read` with grants | grantees and creator | not readable |

"Explicitly public" and "no grant" are inverted for public keys.

**Rule after 1.2.0 (policy 8):** a record is public iff `read.public === true`, for every
principal kind that passes its collection gate.

- Public keys read `read.public: true` rows (new) and, as **legacy**, rows with no `read` key.
  The legacy branch stays because `Fix02bCollectionAuthorizationTest.php:602-645` pins
  "key-written rows with no ACL are readable" as documented behaviour. It is deprecated in the
  release notes.
- After F4 (1.1.1) no new app-user write produces a row without a usable `read`. Rows written by
  app users **before** 1.1.1 with a write-only or `read: null` ACL are still public. 1.2.0 ships
  `mozia:acl-audit --missing-read --app-user-written` to list them; whether Core reinterprets them
  as owner-only is D10.
- The same predicate change applies to `canKeyRead`, the key branch of `filterByAcl`, the
  `UNRESTRICTED_ONLY` SQL branch (`RecordReadScope.php:195-199`), `RecordRelationResolver`,
  `SearchService` and realtime, through `RecordAccess`.
- **Inheriting children** are public only when the parent is public to that principal and the
  child does not narrow. A child's own `read.public` never widens.
- **N1 (1.1.1):** `aclIsVisibleTo` (`RecordResource.php:116-139`) stops returning `true` for public
  keys. This ADR assumes that fix.

---

## 7. Performance

### 7.1 Query plans

- History page (`where conversation_id = c order by created_at desc, id desc limit 50`): the
  child index (7.2) yields the window directly; the EXISTS is one primary-key probe on the parent
  partition (`PRIMARY KEY (id, collection_id)`,
  `database/migrations/2026_02_14_000007_partition_records_table.php:40-41`), evaluated once per
  candidate row against one cached buffer. Expected cost: close to the plain-ACL query.
- Unfiltered listing ("all my messages"): the planner chooses between a nested-loop semi-join (a
  PK probe per child) and a hash semi-join over readable parents (a scan of the parent
  partition with the ACL predicate). The `jsonb_array_elements` form of the predicate cannot use a
  GIN index. If the benchmark shows the parent scan dominating, add an **indexable pre-filter**
  `p.acl @> '{"read":{"app_users":[:me]}}'` OR'd with the exact predicate's other branches, backed
  by `GIN (acl jsonb_path_ops)` on the parent partition, and prove it equivalent with the parity
  tests (11.1).
- `count()` with `include_total` runs the same EXISTS; totals on very large unfiltered sets are
  the slowest case and are measured separately.

### 7.2 Indexes

- **Child:** an expression index on the inheritance field that matches the typed-equality
  expression the query builder emits (`RecordQueryBuilder.php:963-972`), composite with the
  default order:
  `((CASE WHEN jsonb_typeof(data->'conversation_id') = 'number' THEN (data->>'conversation_id')::numeric END)), created_at DESC, id DESC`.
  Today `indexed: true` on a relation field builds a **text** index (`(data->>'f')`,
  `app/Support/Database/SchemaIndexManager.php:111-121`) that typed numeric equality cannot use,
  and builds it on the whole partitioned table. The policy creates the right index on the child
  collection's own partition (`records_collection_<id>`, where `CREATE INDEX CONCURRENTLY` is
  possible), or a partial index `WHERE collection_id = <id>` for collections still in
  `records_default` (docs/operations/PARTITIONS.md).
- **Parent:** the primary key suffices for the child→parent probe. The GIN index of 7.1 only if
  the benchmark asks for it.
- Index builds on a populated collection go into the upgrade notes with their lock behaviour.

### 7.3 Realtime cost

- Per event: one parent row load, one `app_users` name lookup (if `author.expose`), then in-memory
  evaluation per subscription. Today's per-recipient cost is unchanged in shape.
- Per membership change: O(subscriptions on the inheriting child collections of that app),
  in memory, plus one broadcast per affected subscription. Membership changes are rare relative
  to messages.

### 7.4 Benchmark plan (CircleCI extended, approval-gated)

- **Data:** 1,000 conversations, 100,000 messages (skewed: 10 conversations hold 50%), 10,000 app
  users, 2 to 500 members per conversation; plus a no-policy control collection with equivalent
  per-record ACLs.
- **Measure (p50/p95, PostgreSQL 16):** first history page; page 10 by cursor; with
  `include_total`; unfiltered listing; `?include=conversation_id`; search; one create with the
  `FOR SHARE` check under 20 concurrent senders; one realtime job at 1,000 subscriptions; one
  membership change at 1,000 subscriptions.
- **Artifacts:** `EXPLAIN (ANALYZE, BUFFERS)` per query, attached to the job.
- **Gate (proposed):** inherited history page within 1.5x of the per-record-ACL control and under
  50 ms p95 on CI hardware; no sequential scan of the child partition on filtered pages.

---

## 8. Backward compatibility and migrations

- **Opt-in per collection.** With `access_policy` null, every code path behaves as after 1.1.1.
- **Storage:** one additive migration, `ALTER TABLE collections ADD COLUMN access_policy jsonb NULL`.
  A separate column rather than a key in `schema`, because the schema is versioned and rewritten by
  `CollectionMigrationService` (with index sync), is visible wherever the schema is, and is edited
  by schema tooling; authorization config belongs with `app_user_permissions` /
  `public_key_permissions`, which already have their own columns, their own validation and
  restricted visibility.
- **No rewrite of `records`.** Existing rows are not touched by the upgrade.
- **Enabling on a populated collection** (new command `mozia:access-policy:check {collection}`,
  dry run, required before the API accepts the policy on a collection with rows):
  - reports rows whose parent field is null, non-canonical, missing or cross-collection (they
    will become unreadable);
  - reports rows whose `acl.read` holds lists (they keep narrowing: a late joiner will not see
    them);
  - `--strip-child-read` (explicit, logged, batched) rewrites those to `{"parent": true}`. That is
    a deliberate widening within parent membership; the operator decides (D1, D11).
- **Disabling** a policy on a populated collection is refused unless the operator confirms
  (`--force`) after the same check: rows stored with `{"parent": true}` become owner-only under the
  plain rule (fail closed), which hides history from members.
- **Behaviour change outside opted-in collections:** only section 6 (public keys may read
  `read.public: true` rows of collections whose `public_key_permissions.read` is true) and N2
  (`created_by` in the internal realtime snapshot, not in payloads). Both are in the release notes.
  The readable-relation-target default (section 1.5) is a 1.1.1 change, not a 1.2.0 one; 1.2.0
  keeps it and its global override as they are.
- **Documentation:** a new `docs/operations/ACCESS_POLICIES.md`, updates to
  `docs/COLLECTION_APP_USER_PERMISSIONS.md` ("Layering" gains a fourth step), `FIELD_CONFIDENTIALITY.md`
  (author projection) and `QUERY_SEMANTICS_CONTRACT.md` (C8.1 and C9 under inheritance), and an
  `UPGRADES.md` entry for the migration and index builds. The CLI gap noted in
  `COLLECTION_APP_USER_PERMISSIONS.md:159-164` applies to the policy too.

---

## 9. SDK compatibility

| Area | `@mozia/js` 0.3.0 / `@mozia/react-native` 0.2.0 | Needed |
|---|---|---|
| Inherited access | decided on the server | nothing |
| REST `author` | the response JSON is passed through, so `author` arrives at runtime | types only (`@mozia/js` 0.3.1 or 0.4.0) |
| Realtime `author` | `toRecord` rebuilds `{id, collection_id, data, created_at, updated_at}` and drops `author` (`dist/index.js:448-454`) | **code change:** `@mozia/js` 0.4.0 and `@mozia/react-native` 0.3.0 pass `author` through. Workaround: re-fetch by id after an event |
| `access.revoked` / `access.granted` | not bound; ignored | 0.4.0 / 0.3.0: `onAccessRevoked` / `onAccessGranted` callbacks; RN `useLiveQuery` drops cached children of the parent and re-queries |
| Error codes `ACL_INHERITED`, `PARENT_FORBIDDEN`, `PARENT_IMMUTABLE`, `PARENT_HAS_CHILDREN`, `FIELD_SERVER_ASSIGNED` | `errorFromResponse` keeps any `code` from the body (`dist/index.js:35-47`) | add the codes to the typed union and docs; no behaviour change. The uniform unusable-parent error stays a plain `VALIDATION_ERROR` on `data.<field>` on purpose |
| Sending `acl.read` on children | passed through | apps on `reject` collections must stop sending it (docs, examples) |
| Native SDKs (iOS, Android, Flutter) | ignore unknown fields and events | `author` and the access events later, for parity |

Core must emit these codes through `ApiResponse` (`app/Http/Traits/ApiResponse.php:101`), the way
`QUOTA_EXCEEDED` and `CLOUD_CODE_DISABLED` are emitted today.

---

## 10. Versioning and dependencies

- **Core 1.2.0**, minor: the policy is new and opt-in; the section 6 change is a widening that
  matches an explicit grant the owner already wrote, behind the collection's public-key gate.
- **Hard prerequisites (Core 1.1.1, Wave A):**
  - **F4** fail-closed app-user ACLs: 2.4 relies on "no usable `read`" never meaning public for
    app-user writes outside inheriting collections, and the parent predicate inherits it.
  - **N3** monotonic realtime event identity: without it, `access.revoked` and `record.removed`
    can be suppressed (3.8).
  - **F6** authorize before validating PUT/PATCH, and readable relation targets by default for
    app users with indistinguishable unreadable and missing targets (section 1.5): 3.5 and 3.6
    build on that order and reuse its error shape.
  - **N1** no ACL or `created_by` for public keys: section 6 assumes it.
  - **F5** per-principal rate limits: the membership-change fan-out and `access.granted` re-queries
    must not be able to starve other users of the app.
- 1.2.0 is cut from `main` after 1.1.1 is merged and tagged. `v1.1.0` is not moved. Each release
  gets its own PR, CircleCI qualify and extended runs, and owner approval.

---

## 11. Test plan

### 11.1 Pest feature tests (Core 1.2.0)

Proposed files under `tests/Feature/Access/`:

| File | Covers |
|---|---|
| `AccessPolicyValidationTest` | 2.1 rules: field type and mode, same app, one level, rename and schema-edit guards, `on_delete`, malformed policy fails closed, visibility of the column |
| `ParentDerivedReadTest` | show, list, query, count, cursor pages for members, removed members, late joiners, the parent creator, the child creator after removal, narrowing rows, legacy rows, soft-deleted parent, non-canonical parent id |
| `ParentDerivedScopeParityTest` | for a generated matrix of parent and child ACL shapes and principals, `RecordReadScope` SQL equals the model decision row for row (the `RecordAclQuerySecurityTest` pattern), and `filterByAcl` drops nothing (REL-03 guard silent) |
| `ParentDerivedCreateTest` | `create_child` sources `read`/`write`/`acl`; read-only member 403 `PARENT_FORBIDDEN`; missing and unreadable parent give identical 422, also with `mozia.records.relation_require_readable` off; `child_read_acl` reject and narrow; `FOR SHARE` race with a removal (two connections) |
| `ParentDerivedWriteTest` | update and delete rules of 2.5; `PARENT_IMMUTABLE`; key moves; child ACL changes |
| `ParentMembershipManageTest` | `manage: creator` (SEC-ADMIN-01 shape) and `creator_and_acl`; delegated managers cannot touch `write`, `manage`, `field_access` or the creator |
| `ParentDerivedIncludeSearchTest` | `?include=` both directions, search plugin, devtools |
| `ParentDerivedRealtimeTest` | delivery against current membership; per-job cache; `access.revoked` / `access.granted`; move events; cascade suppression; `created_by` in snapshot |
| `ParentLifecycleTest` | `restrict` 409, `cascade` inline and queued, `nullify` refused, restore |
| `ServerAuthorTest` | `author` in REST, include and realtime; null author; public keys; `author.field` fill, equal value, 422 |
| `PublicSemanticsTest` | the table of section 6 for app users, public keys, secret keys; legacy rows; inheriting children |
| `KeyPrincipalInheritanceTest` | master, secret and public keys per 2.7 |

Existing suites that pin today's behaviour and must be **deliberately** updated, not
suppressed: `Fix02SdkWriteAuthTest` (`:532`, `:549`, redaction of `created_by`),
`Phase0RealtimeConfidentialityTest` (realtime payload shape), `RecordSchemaValidationTest`
(existence-only relations, `:152`, `:230`: they stay for key and dashboard principals; app users
are covered by the 1.1.1 F6 tests),
`Fix02bCollectionAuthorizationTest` (`:602-645`, key-readable legacy rows; extended for
`read.public`).

### 11.2 Examples suite mapping (`mozia-examples/backend/chat/security.mjs`)

The 1.2.0 run needs a **new chat template** ("38D.1c"): `messages` gets the policy
(`parent.field: conversation_id`, `create_child: read`, `child_read_acl: reject`,
`author: {expose: true, field: sender_id}`), and `sendMessage` stops sending `acl.read`. The v1.1.0
template stays for baseline runs. Fixture steps that re-scope a message ACL ("Alice re-scopes her
own message" in `revokeFixture` and SEC-REVOKE-05) are obsolete under inheritance and would
return 422 `ACL_INHERITED`; the harness treats an unexpected status as an ERROR, so they must be
removed in the new template, not tolerated.

| Case | v1.1.0 | Expected on 1.2.0 with the new template | Mechanism |
|---|---|---|---|
| SEC-INJECT-01 | XFAIL (201) | **XPASS from 1.1.1** (F6: the outsider cannot read the conversation): 422 on `data.conversation_id`, no event. 1.2.0 keeps it | 1.5, 3.5 |
| SEC-SENDER-01 | XFAIL | **XPASS**: 422 `FIELD_SERVER_ASSIGNED` on `data.sender_id` (accepted by the case as a refusal), or `author.id = bob` without `author.field` | 4.1, 4.3 |
| SEC-SENDER-02 | XFAIL | **XPASS**: raw realtime payload has `author.id = bob` (the harness uses Pusher directly, not the SDK) | 4.4 |
| SEC-REVOKE-01 | PASS | PASS | 2.4 |
| SEC-REVOKE-02 | XFAIL | **XPASS** | 3.3, 3.4 |
| SEC-REVOKE-03 | XFAIL | **XPASS** (creator shortcut gated) | 2.4 |
| SEC-REVOKE-04 | XFAIL | **XPASS**; Bob also gets `access.revoked` (no record id, so the case's id filter is unaffected) | 3.8 |
| SEC-REVOKE-05 | XFAIL | **XPASS** under D1 = full history | 2.4 |
| SEC-ADMIN-01 | PASS | PASS (`manage: creator`; member still sends) | 2.3 |
| SEC-ISO-01..05 | PASS | PASS | 3.3-3.9, 2.5 |
| SEC-ACL-06 (observation) | public key cannot read `read.public` | becomes a case: public key **can** read it | 6 |
| SEC-PUBKEY-01 | XFAIL (N1) | XPASS from 1.1.1 | N1 |
| SEC-ORACLE-01, SEC-ORACLE-02 | XFAIL (F6) | XPASS from 1.1.1 | F6, 1.5 |
| SEC-ORACLE-03 (relation to an app user) | XFAIL (F6) | XFAIL (documented `app_users` residual) | 1.5 |
| RT-DEDUP-01 | XFAIL (N3) | XPASS from 1.1.1 | N3 |

New cases to add with the template: SEC-INJECT-02 (read-only member, 403 `PARENT_FORBIDDEN`),
SEC-MOVE-01 (PATCH `conversation_id`, 422 `PARENT_IMMUTABLE`), SEC-ORACLE-05 (missing versus
unreadable parent, identical 422, with the 1.1.1 override both on and off), SEC-REVOKE-06 (`access.revoked` received at removal),
SEC-PARENT-DEL-01 (deleted conversation hides messages), SEC-SENDER-03 (author in `?include=`),
SEC-ADMIN-02 (delegated manager, once D3 is decided).

Every XFAIL→XPASS transition fails the job until its marker is moved to `expect: 'secure'` in a
reviewed commit. That is the intended reclassification; nothing is skipped or suppressed.

---

## 12. Implementation plan

All slices are draft PRs into a `release/1.2.0` branch; nothing is tagged until slices 1-5 are in
and qualified. The policy cannot be enabled through the API until slice 3 is merged (the validator
refuses it behind `mozia.access_policy.enabled`, default false on the branch), so no intermediate
state enforces reads but not writes.

| # | Slice | Files (ownership) | Migration | Main risks |
|---|---|---|---|---|
| 1 | **Policy model and storage** | new `app/Support/Access/CollectionAccessPolicy.php`, `CollectionAccessPolicyValidator.php`; `Modules/Collections/app/Models/Collection.php`; collection Store/Update requests and resource; `CollectionSchemaValidator.php` (rename and field guards); `mozia:access-policy:check` | `add_access_policy_to_collections_table` | rename/schema-edit guards missed on some path |
| 2 | **Read enforcement** | `Record.php` (policy-aware methods), new `RecordAccess.php`, `ParentAccessCache.php`; `RecordReadScope.php` (alias-parameterised builder); `RecordService::filterByAcl`; `RecordRelationResolver.php`; `RecordAuthorizationService::canKeyRead`; `plugins/search/SearchService.php`; `DevtoolsController.php` | none | SQL/model divergence (mitigated by the parity test and the REL-03 guard); N+1 on lists (prefetch) |
| 3 | **Write enforcement** | `RecordService::create/update/delete`; `RecordController::update`; `RecordAuthorizationService` (`canCreateChild`, `canManage`, `canChangeAcl`); Store/Update record requests (`acl.create_child`, `acl.manage`); canonical id; `on_delete` restrict/cascade for policy fields | none | `FOR SHARE` on a partitioned table under load; cascade batch size |
| 4 | **Realtime** | `RealtimeEventBroadcaster.php` (snapshot `created_by`, parent-change dispatch); `BroadcastRealtimeEventJob.php`; new `BroadcastParentAccessChangeJob.php`; parent map per app | none | fan-out cost on large apps; depends on N3 |
| 5 | **Author** | `RecordResource.php`, `RecordRelationResolver::normalizeRecord`, `BroadcastRealtimeEventJob::recordPayload`; `author.field` in create/update | none | name lookups per page (batched) |
| 6 | **Public semantics** | `RecordAccess` key branch; `RecordReadScope` `UNRESTRICTED_ONLY`; `canKeyRead`; `mozia:acl-audit` | none | release-note clarity; D10 |
| 7 | **Indexes, benchmark, docs** | `SchemaIndexManager.php` (typed relation index on the child partition); CircleCI benchmark job; `docs/operations/ACCESS_POLICIES.md` and the doc updates of section 8 | index builds per collection | lock time on populated partitions |

Slices 5 and 6 depend only on slice 1 and can proceed in parallel with 2-4. SDK PRs
(`@mozia/js` 0.4.0, `@mozia/react-native` 0.3.0) follow slice 5 and need separate publish approval.

### 12.1 Alternatives considered

| Alternative | Verdict | Why |
|---|---|---|
| **Trusted relay service** holding the master key, stamping senders and rewriting child ACLs on removal | rejected as the product answer; acceptable only as a stopgap | a master key outside Core; one write per message on removal against the shared rate limit (F5); no atomicity; a per-conversation lock; the example would no longer be "SDK plus Core" |
| **Cloud Code hooks** (beforeSave) enforcing membership | rejected | disabled in v1.1.0 (`CloudCodeDisabledException`, `RecordService.php:380-385`); hooks run on writes only, so reads, queries, includes and realtime (F1) stay open |
| **Rewriting child ACLs on every membership change** (server job) | rejected | O(children) writes per change, races with concurrent sends, partial failure leaves mixed ACLs, and policy 7 still needs the creator shortcut disabled |
| **A single `inherit_from` flag** | rejected | section 1.4 |
| **Membership records as principals** (a `memberships` collection with `joined_at`, `role`, `removed_at`; access via a second EXISTS) | deferred | needed for history-from-join-time (D1) and app-user roles; a second hop and a new principal model. This ADR keeps the extension points (`create_child: acl`, `manage: creator_and_acl`, `roles`) so it can be added as `parent.membership` later without changing child semantics |
| **PostgreSQL row-level security** | rejected | Core runs one database role and switches principals per request; RLS would need per-request session settings, breaks the multi-engine contract (C9), and moves authorization out of the code that the parity tests cover |
| **Chat-specific endpoints** | rejected | owner decision D2: generic primitives only |

---

## 13. Open decisions for the owner

| Id | Decision | Recommendation |
|---|---|---|
| D1 | History for new members: full, or from join time | full (the primitive's natural result); join-time needs membership records (12.1) |
| D2 | Approve this ADR's generic primitives (versus relay or chat-specific code) | approve |
| D3 | Admin roles: is `manage: creator_and_acl` enough; may delegated managers add other managers or remove the creator | ship `creator_and_acl`; only the creator edits `acl.manage`; nobody removes the creator |
| D4 | A removed member's own messages: keep, delete or redact | keep, readable by remaining members (policy 3) |
| D7 | Per-relation authorization policies for **non-inheriting** relations, on top of the 1.1.1 baseline (section 1.5: readable targets required for app users by default, one global override that reopens the oracle) | 1.1.1 baseline is agreed and not reopened here. 1.2.0: a per-field `relation_requires_read` that can only be relaxed for fields the owner names (so the global override can be retired), and target allow-lists if needed; mandatory under inheritance whatever the override says |
| D8 | May parent managers delete other members' children (moderation) | not by default; a later `moderate` right |
| D9 | Validate that ACL app-user ids exist in the app on membership writes (closes "grants to future users", but is an existence oracle like relations to `app_users`) | validate on parent membership writes only, 422 `ACL_UNKNOWN_PRINCIPAL` |
| D10 | Pre-1.1.1 app-user rows with no usable `read` (public today): reinterpret as owner-only, or audit only | audit command in 1.2.0; reinterpretation only with an explicit operator flag |
| D11 | Default `child_read_acl`: `reject` or `narrow` | `reject` (makes the 1.1-era "send-time member list" mistake visible immediately) |
| D12 | Default `on_delete` for inheritance fields when unspecified | require it explicitly (no default) |
| D13 | `author` for public keys | none |
| D14 | Dashboard members (non-owner) under inheritance | parent-derived like app users (2.7) |
| D15 | May secret keys move children between parents | yes, as server writes |
