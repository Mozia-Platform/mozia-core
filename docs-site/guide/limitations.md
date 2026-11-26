# Known limitations

Limits of Core 1.0.0 that you should plan around. Excluded features
are listed under [Supported features](/guide/features#excluded-from-core-1-0).

## Platform

- **PostgreSQL 16 is the only supported engine.** Core 1.0.0 was qualified on
  PostgreSQL 16 with PHP 8.2 and 8.4. Other PostgreSQL majors work but are not qualified;
  `mozia:deployment-check` warns on them. PHP 8.3 (the Docker image's version) is not
  separately tested.
- **Fresh installations only.** Upgrading an earlier build is possible but not certified.
- **Shared hosting is not certified.**
- Apache, and proxies or load balancers in front of Mozia, are untested. The Docker image's
  nginx configuration was tested.

## Data and queries

- **Per-collection partitions are for new collections only.** Collections created before
  1.1.0 keep their records in the default partition, and Core does not move them. Creating
  a collection briefly locks the records table (at most a few seconds), and deleting one
  leaves its empty partition in place. Do not create or drop partitions by hand.
- **Collation pinning** (contract clause C5.3) is not implemented.
- **`$regex`** uses PostgreSQL's dialect, at most 256 characters, no backreferences, and a
  2-second limit per query.
- **Cursors are not signed** and do not record the filter. Reuse a cursor only with the same
  `where` and `order`. A misused cursor never reveals records the caller may not read.
- **Search** is a substring match over record JSON (keys included), not full-text.

## Files

- **50 MiB per file.** No file-type allowlist: any content type is stored as uploaded.
- Files on S3-compatible storage are not included in `mozia:backup`; back them up with
  your storage provider.

## Realtime

- **Beta.** Best effort, at most once. Events during a transport outage are dropped, not
  buffered.

## Operations

- **Nothing is pruned by default.** Request logs, expired sessions and tokens, failed jobs
  and record version history grow until you configure retention.
- Record version history is written by a queued job and stays empty without a queue worker
  (unless `QUEUE_CONNECTION=sync`). Core has no command to prune it.
- Backups and restores are PostgreSQL-only, and the original `APP_KEY` is required to
  restore.

## Access

- **One operator per app.** An app is managed by its owner and by platform administrators;
  there is no way yet to add another dashboard account to an app.
- **API key headers differ by route.** Management routes read `X-Mozia-Api-Key` only. See
  [Authentication](/guide/authentication#headers).

## SDKs

- No SDK is part of the Core 1.0 support contract. `@mozia/js` 0.3.0 and
  `@mozia/react-native` 0.2.0 are on npm; the CLI is on npm only at the older 0.1.0, and
  the Flutter, iOS and Android SDKs are not published yet. See [SDK status](/sdks/).
