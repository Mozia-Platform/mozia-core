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

Multipart, not JSON. From a client, uploads require an app-user session; server-side, a
secret key with file access (`rest_api_key`, `master_key`, `file_key`) uploads without one.

| File size | Response |
| --- | --- |
| up to **50 MiB** (52,428,800 bytes) | `201` |
| over 50 MiB, request body up to 64 MiB | `422 VALIDATION_ERROR` — "The file must not exceed 50MB." |
| request body over 64 MiB | `413 PAYLOAD_TOO_LARGE` (JSON) |

## Download

```bash
curl -s http://127.0.0.1:8080/api/apps/1/files/1 \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: TOKEN" \
  --output photo.jpg
```

Downloads are authenticated. An unauthenticated request is refused rather than served,
and storage paths are not exposed — a URL alone does not grant access.

Behind your own web server or proxy, the body limit must be at least 64 MiB or uploads
fail before they reach Mozia; see [Files](/guide/files#size-limit).
