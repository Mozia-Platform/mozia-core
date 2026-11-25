# Data

Creating, reading, filtering and paginating records.

## CRUD

| Operation | Request |
| --- | --- |
| Create | `POST /api/apps/{app}/collections/{collection}/records` |
| Read one | `GET /api/apps/{app}/collections/{collection}/records/{record}` |
| List | `GET /api/apps/{app}/collections/{collection}/records` |
| Update fields | `PATCH .../records/{record}` |
| Update fields (same as `PATCH`) | `PUT .../records/{record}` |
| Delete | `DELETE .../records/{record}` |

Writes carry the payload under `data`:

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/collections/COLLECTION_ID/records \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: SESSION_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"data":{"title":"Hello","count":7,"flag":true}}'
```

From a client, record writes require an app-user session token in a collection that
grants `create` (or `update`, `delete`) to app users. A public key alone is never
authorised to write. Server-side, a secret key (`rest_api_key`, `master_key`) writes
without a session. Deleting returns `200`.

`PUT` and `PATCH` behave the same way: the fields you send are **merged** into the
record's data, and fields you leave out keep their values. `PUT` does **not** replace the
whole record. Only the fields sent are validated, so a required field is not checked again
unless you send it. To clear a field, send it as `null`.

## Filtering

`where` is a **JSON object, sent as a query-string parameter**. It must be JSON-encoded
and URL-encoded — a bare `where[field]=value` is not a filter and is ignored.

```bash
curl -s -G http://127.0.0.1:8080/api/apps/APP_ID/collections/COLLECTION_ID/records \
  -H "X-Mozia-App-Key: KEY" -H 'Accept: application/json' \
  --data-urlencode 'where={"flag":true}'
```

## Typed equality

Field types are enforced in queries. A query for boolean `true` does **not** match the
string `"true"`, and a query for the number `9` does not match `"9"`.

```json
{"flag": true}     // matches a stored JSON boolean, not the string "true"
{"count": 9}       // matches a stored JSON number, not "9"
```

This is implemented and covered by the query regression suite. It was measured on
PostgreSQL 16, MySQL 8.4 and MariaDB 10.11 and 11.4 during the database-compatibility
work, and re-run for the 1.0.0 release candidate on PostgreSQL 18 and on PostgreSQL 16 (PHP 8.2
and 8.4). Only PostgreSQL is supported in production. See
[Compatibility](/guide/compatibility).

## JSON null and missing fields

A field that is **absent** and a field present with **JSON null** are different states,
and both are distinguishable from a value.

```json
{"v": {"$exists": true}}   // matches a field present, including one holding null
{"v": {"$exists": false}}  // matches only an absent field
{"v": null}                // matches a field stored as JSON null
```

The null operand has one rule worth knowing: `{"v": null}` and `{"v": {"$ne": null}}` are
disjoint, and **neither matches a record where the field is absent**. A field that is not
there is neither equal to null nor unequal to it — use `$exists: false` to ask about
absence. For every **other** operand, a missing field does satisfy `$ne`.

## Ordering

`order` takes a comma-separated list of fields; prefix a field with `-` for descending:
`order=-priority,title`. Ordering is always total: `id` is appended as a tie-break, and
numeric fields sort numerically (`9` before `10`). Without `order`, the default is
**newest first** (`created_at` descending, then `id` descending), so pages are stable.

## Pagination

Two styles. Both apply the record ACL **before** counting and paging, so `total`, pages
and cursors only ever reflect records the caller may read.

**Offset** — `limit` (1–1000, default 20) and `skip`:

```bash
curl -s -G .../records -H "X-Mozia-App-Key: KEY" \
  --data-urlencode 'limit=20' --data-urlencode 'skip=40'
```

```json
{ "success": true, "data": [ ... ], "meta": { "total": 42, "limit": 20, "skip": 40 } }
```

Set `includeTotal=false` to skip the count on large collections; `total` is then `null`.

**Cursor** — a first page (no `skip`, at most one `order` field) also carries
`meta.next_cursor` (null on the last page) and `meta.prev_cursor` (null on the first):

```bash
# next page
curl -s -G .../records -H "X-Mozia-App-Key: KEY" --data-urlencode "cursor=$NEXT"
# previous page
curl -s -G .../records -H "X-Mozia-App-Key: KEY" \
  --data-urlencode "cursor=$PREV" --data-urlencode 'cursorDirection=before'
```

- A cursor is **opaque**. Pass it back unchanged, with the same `where` and `order`.
- A cursor this API did not issue answers `422 VALIDATION_ERROR` with
  `errors.cursor: ["The cursor is not a valid cursor token."]`.
- A cursor from a different `order` field answers `422` with
  `errors.cursor: ["The cursor does not match the order of this query."]`.
- `cursorDirection` must be `after` (the default) or `before`; anything else is `422`
  under `errors.cursorDirection`.
- A cursor is **not signed** and does not record the `where` clause or the collection. Reused
  with a different filter it is applied as the position it names; it can never reveal
  records the caller is not allowed to read.
- Ordering a cursor walk by a field holding objects or arrays stops with the `422` above.

A malformed cursor is never answered with page one or a `500`.

## Field permissions

Fields can be restricted so that a principal reads a record without reading every field
in it (`acl.field_access.hidden_fields`; see [Core concepts](/guide/concepts#record-and-field-acls)).
A restricted field is withheld rather than blanked, and the restriction fails closed:
filtering or ordering on a field hidden from you — or on a parent object of one — is
refused with `422`, so the field cannot be inferred through queries, totals or cursors.

## Regular expressions

`$regex` matches record data fields only (not `id`, `created_at` or `updated_at` — those are
`422`). It is bounded:

| Limit | Value | Over the limit |
| --- | --- | --- |
| Pattern length | 256 characters (`MOZIA_QUERY_REGEX_MAX_LENGTH`) | `422`, `errors.where` |
| Backreferences (`\1`–`\9`, `\k<…>`, `\g{…}`, `(?P=…)`) | not allowed | `422`, `errors.where` |
| Execution time, PostgreSQL | 2 s per query (`MOZIA_QUERY_REGEX_TIMEOUT_MS`) | `422`, "The $regex query exceeded its time limit…" |
| Syntax PostgreSQL does not accept | — | `422`, "Invalid regex pattern for *field*." |

An escaped backslash followed by a digit (`\\1`) is a literal and is allowed. The time
limit applies only to queries that contain `$regex`, and only for that query. No error
response contains SQL. The pattern length cap is not, on its own, a protection against
expensive patterns — the time limit is.

## Known query limitations

- **Regex** uses PostgreSQL's dialect (POSIX ARE). Other engines' dialects differ, and
  only PostgreSQL is supported. `\b` is not a word boundary in PostgreSQL.
- **Collation pinning** (contract clause C5.3) is **not implemented**. Collation defaults
  differ even between MariaDB LTS releases, so a deployment needing deterministic
  collation must pin it explicitly.
- Parts of the query-semantics contract remain proposals. The contract document in the
  repository marks each clause as implemented or not; it is the authority, not this page.
