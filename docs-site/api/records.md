# API — Records

| Method | Path |
| --- | --- |
| `GET` | `/api/apps/{app}/collections/{collection}/records` |
| `POST` | `/api/apps/{app}/collections/{collection}/records` |
| `GET` | `/api/apps/{app}/collections/{collection}/records/{record}` |
| `PUT` | `/api/apps/{app}/collections/{collection}/records/{record}` |
| `PATCH` | `/api/apps/{app}/collections/{collection}/records/{record}` |
| `DELETE` | `/api/apps/{app}/collections/{collection}/records/{record}` |

Client writes require an **app-user session token** in a collection that grants the
operation to app users; a public key alone is never authorised. A secret key
(`rest_api_key`, `master_key`) writes server-side without a session.

## Create

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/collections/1/records \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"data":{"title":"Hello","count":7,"flag":true}}'
```

```json
{
  "success": true,
  "data": {
    "id": 1, "collection_id": 1,
    "data": { "title": "Hello", "count": 7, "flag": true },
    "created_at": "2026-01-01T00:00:00.000000Z",
    "updated_at": "2026-01-01T00:00:00.000000Z"
  }
}
```

## Update

```bash
curl -s -X PATCH http://127.0.0.1:8080/api/apps/1/collections/1/records/1 \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"data":{"count":8}}'
```

`PUT` and `PATCH` are the same operation. The fields under `data` are **merged** into the
record: fields you leave out keep their values, and `PUT` does not replace the record.
Only the fields sent are validated against the schema. Send a field as `null` to clear it.
The response is the whole updated record.

## Query

`where` is a **JSON object** passed as a query parameter, JSON- and URL-encoded:

```bash
curl -s -G http://127.0.0.1:8080/api/apps/1/collections/1/records \
  -H "X-Mozia-App-Key: KEY" -H 'Accept: application/json' \
  --data-urlencode 'where={"flag":true}' \
  --data-urlencode 'limit=20' --data-urlencode 'skip=0'
```

| Parameter | Meaning |
| --- | --- |
| `where` | JSON filter object |
| `order` | Comma-separated fields, `-` prefix for descending. Default: newest first |
| `limit` | 1–1000, default 20 |
| `skip` | Offset |
| `cursor`, `cursorDirection` | Cursor traversal (`after` or `before`) |
| `includeTotal` | Set `false` to omit the count |

`meta` carries `total`, `limit` and `skip`, and on a cursor-capable first page
`next_cursor` and `prev_cursor`. Type and null semantics, cursor errors and `$regex`
limits are described in [Data](/guide/data).

## Delete

```bash
curl -s -X DELETE http://127.0.0.1:8080/api/apps/1/collections/1/records/1 \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  -H 'Accept: application/json'
```

Returns `200` with `success: true`. Fetching the record afterwards returns `404`.
