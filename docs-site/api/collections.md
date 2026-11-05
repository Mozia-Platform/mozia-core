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
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"notes","fields":[
        {"name":"title","type":"string"},
        {"name":"count","type":"number"},
        {"name":"flag","type":"boolean"}]}'
```

Field types are enforced by queries — see [typed equality](/guide/data#typed-equality).

## Granting access

A new collection grants nothing. Open it explicitly:

```bash
curl -s -X PUT http://127.0.0.1:8080/api/apps/1/collections/1 \
  -H "X-Mozia-App-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"app_user_permissions":{"read":true,"create":true}}'
```

`app_user_permissions` and `public_key_permissions` are independent. Granting `read` and
`create` does **not** grant `delete`.

Until granted, requests answer `404` rather than `403`, so a collection's existence is
not disclosed.
