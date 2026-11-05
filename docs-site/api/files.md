# API — Files

| Method | Path |
| --- | --- |
| `GET` | `/api/apps/{app}/files` |
| `POST` | `/api/apps/{app}/files` |
| `GET` | `/api/apps/{app}/files/{file}` |
| `DELETE` | `/api/apps/{app}/files/{file}` |

## Upload

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/1/files \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  -F 'file=@./photo.jpg'
```

Multipart, not JSON. Uploads require an app-user session.

## Download

```bash
curl -s http://127.0.0.1:8080/api/apps/1/files/1 \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  --output photo.jpg
```

Downloads are authenticated. An unauthenticated request is refused rather than served,
and storage paths are not exposed — a URL alone does not grant access.

Oversized uploads answer `413` with the code `PAYLOAD_TOO_LARGE`.
