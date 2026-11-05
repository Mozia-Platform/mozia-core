# API — Records

| Method | Path |
| --- | --- |
| `GET` | `/api/apps/{app}/collections/{collection}/records` |
| `POST` | `/api/apps/{app}/collections/{collection}/records` |
| `GET` | `/api/apps/{app}/collections/{collection}/records/{record}` |
| `PUT` | `/api/apps/{app}/collections/{collection}/records/{record}` |
| `PATCH` | `/api/apps/{app}/collections/{collection}/records/{record}` |
| `DELETE` | `/api/apps/{app}/collections/{collection}/records/{record}` |

Writes require an **app-user session token**. A public key alone is never authorised.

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
| `order` | Sort field |
| `limit`, `skip` | Pagination |
| `cursor`, `cursorDirection` | Cursor traversal |
| `includeTotal` | Set `false` to omit the count |

Type and null semantics are described in [Data](/guide/data).

## Delete

```bash
curl -s -X DELETE http://127.0.0.1:8080/api/apps/1/collections/1/records/1 \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  -H 'Accept: application/json'
```

Returns `204`. Fetching the record afterwards returns `404`.
