# Files

## Upload

```bash
curl -s -X POST http://127.0.0.1:8080/api/apps/APP_ID/files \
  -H "X-Mozia-App-Key: KEY" -H "X-Mozia-Session-Token: SESSION_TOKEN" \
  -F 'file=@./photo.jpg'
```

## Download and list

| Operation | Request |
| --- | --- |
| List | `GET /api/apps/{app}/files` |
| Download | `GET /api/apps/{app}/files/{file}` |
| Delete | `DELETE /api/apps/{app}/files/{file}` |

## Access

File access is authenticated. An unauthenticated request for a file is refused rather
than served, and downloads carry credentials instead of exposing a storage path — so a
URL alone does not grant access to an object.

Uploads require an app-user session, like record writes.

## Storage configuration

| `FILESYSTEM_DISK` | Needs | Notes |
| --- | --- | --- |
| `local` | nothing | Default. Files on the application's own disk. |
| `s3` | An S3-compatible endpoint | Set `AWS_*` variables including `AWS_ENDPOINT` and `AWS_USE_PATH_STYLE_ENDPOINT=true` for non-AWS backends. |

With `s3`, point `AWS_ENDPOINT` at the hostname **other containers use to reach the
storage service** — not `localhost`, which inside a container means the container itself.
