# Security

Defaults Core 1.0 ships with, and the checks that stay your responsibility.

## Safe by default

- **No default login.** The first administrator is created once from the shell
  (`mozia:bootstrap-admin`); the seeder creates nothing outside `local` and `testing`.
- **Dashboard registration off.** `/register` answers `404` until
  `MOZIA_REGISTRATION_ENABLED=true`.
- **Collections closed.** A new collection grants nothing to app users or public keys, and
  a refused request answers `404` so the collection's existence is not disclosed.
- **Public keys are read-only,** and only where a collection grants public read.
- **CLI login is held to the Dashboard's rules.** An account with two-factor authentication
  must also give a code or a recovery code. CLI tokens expire (`MOZIA_CLI_TOKEN_TTL_DAYS`,
  default 30 days) and are revoked when the password changes or is reset.
- **Credentials never cross origins.** CORS never allows credentials; set
  `MOZIA_CORS_ALLOWED_ORIGINS` to restrict which browser origins may read responses.
- **Bounded queries.** `$regex` is length-limited, refuses backreferences and runs under a
  time limit. No error response contains SQL.
- **Unsupported features refuse.** Push, Cloud Code and Payments answer with explicit codes
  rather than half-working.

## Checklist

- [ ] `APP_DEBUG=false` in production. Debug output can expose configuration.
- [ ] `APP_KEY` generated once, stored in a secrets manager and in your secrets backup,
      never committed.
- [ ] `php artisan mozia:deployment-check` exits `0`.
- [ ] **No secret key type shipped in a client.** `rest_api_key`, `master_key`,
      `webhook_key` and `file_key` are server-side only.
- [ ] Collection grants reviewed: grant the narrowest set, and remember that read and
      create do **not** grant delete.
- [ ] Database credentials not reused from an example file, and the database reachable only
      from the application.
- [ ] HTTPS terminated in front of the app, `APP_URL` matching the public URL, and
      `SESSION_SECURE_COOKIE=true`.
- [ ] Upload body limits set in every layer in front of Mozia ([Files](/guide/files#size-limit)).
- [ ] Backups scheduled, verified, copied off-device encrypted, and a restore actually
      rehearsed ([Backup and restore](/guide/backup-restore)).
- [ ] Retention periods chosen deliberately ([Operations](/guide/operations#retention)).

## Reporting a vulnerability

Follow `SECURITY.md` in the repository rather than opening a public issue.
