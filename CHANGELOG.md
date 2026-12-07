# Changelog

## 1.3.0 (release candidate — not yet published)

Push notifications (self-hosted, bring-your-own-credentials):

> **Push notifications ship as BETA / experimental.** Real-device APNs/FCM delivery has not been
> independently verified. `provider_accepted` means the provider accepted the request, not that the
> device received the notification; duplicate delivery is possible and there is no exactly-once
> guarantee. Push is not production-stable in this release.

- FCM HTTP v1 and APNs providers; per-app encrypted, write-only BYOC credentials (redacted in responses).
- Session-scoped installation self-management (`/api/apps/{app}/me/installation`), masked device tokens,
  and server-key send (`push.send`) gated by capability (keys) or the dashboard push policy.
- Explicit broadcast, per-app availability (501 when no provider), idempotency (409 on conflict),
  scheduling, bounded retry, delivery history, claim-fenced workers, and honest delivery statuses
  (`provider_accepted` is provider acceptance, not device receipt; `outcome_unknown` for ambiguity).
- The authorization fix: dashboard `push.read`/`push.send` are enforced server-side (PrincipalDTO),
  closing a bypass where the push routes did not resolve the app context.

Database:

- Qualified on PostgreSQL 16, MySQL 8.4, MariaDB 10.11 and MariaDB 11.4, each on PHP 8.2 and 8.4
  (full eight-cell matrix: 3444–3445 passed, 0 failed, 0 risky). Fresh install verified per cell.
- Released 1.2.0 → 1.3.0 upgrade replay verified on all four engines (18/18 assertions each): the Push
  schema is additive (nullable `installations.app_session_id`, new tables + FKs), no provider is
  silently enabled, and legacy data/installations survive. Rollback is destructive (it drops the new
  Push tables/data and the installation↔session link) — back up before upgrading; it is not lossless.
