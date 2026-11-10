# API — Apps

| Method | Path |
| --- | --- |
| `GET` | `/api/apps` |
| `POST` | `/api/apps` |
| `GET` | `/api/apps/{app}` |
| `PUT` | `/api/apps/{app}` |
| `DELETE` | `/api/apps/{app}` |

App management is performed with a dashboard session or a platform API key, not with a
public app key.

## List

```bash
curl -s http://127.0.0.1:8080/api/apps \
  -H "X-Mozia-Api-Key: KEY" -H 'Accept: application/json'
```

```json
{
  "success": true,
  "data": [ { "id": 1, "name": "My App", "slug": "my-app", "description": null } ],
  "meta": { "total": 1, "limit": 20, "skip": 0 }
}
```

## Create

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps \
  -H "X-Mozia-Api-Key: KEY" \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"name":"My App"}'
```

App names must be unique — a duplicate answers `422` with
`"An app with this name already exists."`
