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

From a client, uploads require an app-user session, like record writes. Server-side, a
secret key with file access uploads without one.

## Size limit

The supported limit is **50 MB per file**. Every layer in front of Mozia must admit a
50 MB file plus multipart framing, and bound the body above it:

| Layer | Setting | Value |
| --- | --- | --- |
| Mozia | upload validation | 50 MB per file; larger answers `422 VALIDATION_ERROR` |
| PHP | `upload_max_filesize`, `post_max_size` | `64M` each. PHP's own defaults (2M/8M) refuse most uploads. |
| nginx | `client_max_body_size` | `64m`. nginx's default (1 MiB) refuses most uploads. |
| Anything else in front (Apache `LimitRequestBody`, a proxy, a load balancer) | its body limit | at least 64 MB |

The Docker image ships these PHP and nginx values. A body over 64 MB answers a JSON
`413 PAYLOAD_TOO_LARGE`. The image's nginx and PHP configuration was tested through a real
nginx and php-fpm; Apache and proxies in front were not tested.

There is no file-type allowlist in Core 1.0: any content type is stored as uploaded.

## Storage configuration

| `FILESYSTEM_DISK` | Needs | Notes |
| --- | --- | --- |
| `local` | nothing | Default. Files on the application's own disk. |
| `s3` | An S3-compatible endpoint | Set `AWS_*` variables including `AWS_ENDPOINT` and `AWS_USE_PATH_STYLE_ENDPOINT=true` for non-AWS backends. |

With `s3`, point `AWS_ENDPOINT` at the hostname **other containers use to reach the
storage service** — not `localhost`, which inside a container means the container itself.
