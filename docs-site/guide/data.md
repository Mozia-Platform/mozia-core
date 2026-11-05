# Data

Creating, reading, filtering and paginating records.

## CRUD

| Operation | Request |
| --- | --- |
| Create | `POST /api/apps/{app}/collections/{collection}/records` |
| Read one | `GET /api/apps/{app}/collections/{collection}/records/{record}` |
| List | `GET /api/apps/{app}/collections/{collection}/records` |
| Replace | `PUT .../records/{record}` |
| Update fields | `PATCH .../records/{record}` |
| Delete | `DELETE .../records/{record}` |

Writes carry the payload under `data`:

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/collections/COLLECTION_ID/records \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: SESSION_TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"data":{"title":"Hello","count":7,"flag":true}}'
```

Record writes require an app-user session. A public key alone is never authorised to
write.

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

This is implemented and covered by regression tests on PostgreSQL 16, MySQL 8.4 and
MariaDB 10.11 and 11.4. See [Compatibility](/guide/compatibility).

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

## Pagination

`limit` and `skip`, with totals under `meta`:

```bash
curl -s -G .../records -H "X-Mozia-App-Key: KEY" \
  --data-urlencode 'limit=20' --data-urlencode 'skip=0'
```

```json
{ "success": true, "data": [ ... ], "meta": { "total": 42, "limit": 20, "skip": 0 } }
```

`meta` may be absent on some responses — read it defensively rather than assuming it.

## Field permissions

Fields can be restricted so that a principal reads a record without reading every field
in it. A restricted field is withheld rather than blanked, and the restriction fails
closed.

## Known query limitations

- **Regex** is not portable. The dialects differ between engines, and this is documented
  as an open limitation rather than a supported feature. Do not rely on it across engines.
- **Collation pinning** (contract clause C5.3) is **not implemented**. Collation defaults
  differ even between MariaDB LTS releases, so a deployment needing deterministic
  collation must pin it explicitly.
- Parts of the query-semantics contract remain proposals. The contract document in the
  repository marks each clause as implemented or not; it is the authority, not this page.
