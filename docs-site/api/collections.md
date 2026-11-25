# API — Collections

| Method | Path |
| --- | --- |
| `GET` | `/api/apps/{app}/collections` |
| `POST` | `/api/apps/{app}/collections` |
| `GET` | `/api/apps/{app}/collections/{collection}` |
| `PUT` | `/api/apps/{app}/collections/{collection}` |
| `DELETE` | `/api/apps/{app}/collections/{collection}` |
| `GET` | `/api/apps/{app}/collections/{collection}/migrations` |
| `POST` | `/api/apps/{app}/collections/{collection}/migrations/rollback` |

## Create

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/collections \
  -H "X-Mozia-App-Key: REST_OR_MASTER_KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"notes","schema":{"fields":[
        {"name":"title","type":"string","required":true},
        {"name":"count","type":"number"},
        {"name":"flag","type":"boolean"}]}}'
```

Fields go **inside `schema.fields`**. A top-level `fields` key, or a bare map under
`schema`, is not validated. Types: `string`, `text`, `number`, `integer`, `boolean`,
`array`, `object`, `date`, `relation`. Creating and changing collections needs a secret
key (`rest_api_key`, `master_key`) or a dashboard session. Field types are enforced by
queries — see [typed equality](/guide/data#typed-equality).

`schema.strict` (boolean, optional) rejects record fields that are not in
`schema.fields` with `422`; absent or `false`, extra fields are stored. It is part of the
schema: an update that sends `schema` replaces it, flag included, and the change is
recorded in the collection's schema history.

A collection name is unique within its app, compared exactly (case-sensitive: `Notes` and
`notes` are different collections). Creating, or renaming to, a name the app already uses
answers `422 VALIDATION_ERROR` with `errors.name` ("A collection with this name already
exists in this app.").

A caller who may not change the app's collections (an app user, a public key, a member
without `app.update`) gets `403` before the body is validated, so neither a taken name nor
a relation's `target_collection` tells them which collections exist.

Deleting a collection deletes its records in the same transaction; record version
history is kept.

## Granting access

A new collection grants nothing. Open it explicitly:

```bash
curl -s -X PUT http://127.0.0.1:8080/api/apps/1/collections/1 \
  -H "X-Mozia-App-Key: REST_OR_MASTER_KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"app_user_permissions":{"read":true,"create":true}}'
```

`app_user_permissions` and `public_key_permissions` are independent. Granting `read` and
`create` does **not** grant `delete`. `public_key_permissions` accepts **`read` only**:
`create`, `update` or `delete` there is refused with `422` ("Public app keys cannot be
granted write access.").

Until granted, requests answer `404` rather than `403`, so a collection's existence is
not disclosed.
