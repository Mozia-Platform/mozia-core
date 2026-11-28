# Mozia Core 1.1.2 release notes (DRAFT)

> **DRAFT.** Not released. Sections marked with an HTML comment `<!-- 1.1.2: … -->` are
> placeholders the release coordinator fills from the merged runtime changes. Everything
> outside a placeholder describes documentation already on this branch.

<!-- 1.1.2: coordinator fills: "1.1.2 combines PRs #… (A1), #… (A2), …" and the qualification summary (backend suite on PHP 8.2 and 8.4 with PostgreSQL 16; extended release gates; Mozia Examples security suite), as in the 1.1.1 notes. -->

**Upgrading from 1.1.0 or earlier still requires the legacy ACL audit first:** see
[Required before upgrading](#required-before-upgrading-legacy-acl-audit) below.

1.1.2 is a security and correctness patch on top of 1.1.1.

<!-- 1.1.2: coordinator confirms "no database migrations and no dependency changes", or lists them. -->

## Required before upgrading: legacy ACL audit

Unchanged from 1.1.1, and still required for any installation that has run **1.1.0 or
earlier**: records an app user wrote before 1.1.1 with an ACL that names no reader stay
public by omission. They are readable by every app user the collection lets read, by every
non-master secret key, and, where the collection grants public-key read, by anyone holding
the public client key.

1. Run the read-only audit in [UPGRADES.md](UPGRADES.md#legacy-acl-audit-required-before-upgrading).
2. If it finds rows, review them with each app's owner and remediate only what the owner
   approves.

An installation upgraded to 1.1.1 whose audit was run and recorded needs nothing further,
unless a backup taken before remediation has been restored since: re-run the audit after
any restore. A fresh installation needs nothing.

<!-- 1.1.2: A12 -- if a read-only audit command ships, coordinator adds it here and in UPGRADES.md. -->

## Security fixes

### A1: search

<!-- 1.1.2: A1 search -- coordinator fills: what changed (ACL scope before paging, hidden-field-aware matching, wildcard escaping, rate limit, switch), the advisory id if any, and the behaviour change for callers. Then update FEATURE_AVAILABILITY.md "Known limitations > Search" and FIELD_CONFIDENTIALITY.md (surfaces table, search row). -->

### A2: relation `on_delete`

In 1.1.1, `on_delete` (`restrict`, `nullify`, `cascade`) is accepted, validated and stored,
but never enforced: deleting a record leaves related ids dangling.

<!-- 1.1.2: A2 on_delete -- coordinator fills the 1.1.2 behaviour (refused with 422, or enforced), what happens to collections that already store a non-null on_delete, and the Dashboard change. Then update FEATURE_AVAILABILITY.md "Known limitations > Data model and integrity". -->

### Further fixes

<!-- 1.1.2: A3 -- app-user id, name and email oracles (relations, ?include=, file ACLs, signup, resend-verification), if included. Update IDENTIFIER_DISCLOSURE.md and FEATURE_AVAILABILITY.md "Identifiers and names". -->

<!-- 1.1.2: A7 -- non-master secret key read rule, if included. Update APP_KEYS.md, TRUSTED_BACKEND.md ("Scoped credentials"), FIELD_CONFIDENTIALITY.md (N1/N4 compatibility notes) and FEATURE_AVAILABILITY.md "Keys". -->

<!-- 1.1.2: A9 -- relation readability check inside the create/update transaction, if included. -->

<!-- 1.1.2: A11 -- rate limits on the routes listed in FEATURE_AVAILABILITY.md "Routes without an SDK rate limit", if included. Update RATE_LIMITS.md and that list. -->

<!-- 1.1.2: R6 (A8) -- record data maps with only numeric keys returned as lists, if included. -->

## Documentation corrections

These correct documents shipped with 1.1.1. No behaviour changes with them.

- **Legacy ACL audit: do not run `php artisan cache:clear`.** The 1.1.1 procedure told
  operators to clear the cache after a bulk SQL remediation. That step is unnecessary:
  record reads that depend on an ACL are never served from the query cache. It is also
  harmful: the cache holds the realtime subscription registry, realtime delivery claims and
  rate-limit counters, so clearing it drops live subscriptions, can let an in-flight event
  be sent twice, and resets rate limits. [UPGRADES.md](UPGRADES.md) now says that no cache
  action is needed.
- **Legacy ACL audit scope** ([UPGRADES.md](UPGRADES.md)): the exposure includes
  non-master secret keys and, where granted, public-key holders; the audit SQL is
  PostgreSQL-only; rows whose creator was deleted directly in SQL fall outside its
  criteria; re-run it after restoring a pre-remediation backup.
- **Keys** ([APP_KEYS.md](../APP_KEYS.md), new): key types and capabilities;
  `webhook_key` authorizes nothing; `file_key` reaches files only; a non-master secret key
  reads only records with no `read` grant, which since 1.1.1 excludes every record an app
  user creates. Earlier text saying a server "uses a secret key" to read the ACL or every
  field of such records was wrong for 1.1.1: that needs the master key.
- **Known limitations** ([FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations-in-core-111),
  new section): open app-user signup, no app-user disable/ban/delete, no app-user roles or
  groups (ACL `roles` are dashboard roles), no server-only fields, no concurrency control,
  `on_delete` not enforced in 1.1.1, version history not an audit trail, Cloud Code, push
  and webhooks unavailable, realtime Beta, search paging, identifier oracles, and routes
  without an SDK rate limit (more than the 1.1.1 notes listed).
- **Developer responsibilities and trusted backends**
  ([TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md), new): what Core enforces, what the
  application owns, and the trusted-writer pattern with its limitations. It is a design
  recommendation, not a production-proven pattern.
- **Stale statements corrected:** README no longer advertises version history and roles
  without qualification; FIELD_CONFIDENTIALITY no longer says the roster and push pages
  serve emails to every member, and states what the hidden-field 422 can reveal;
  GETTING_STARTED no longer says Core serves push and functions to server keys;
  IDENTIFIER_DISCLOSURE lists the file-ACL and email-address oracles.

## Behaviour changes at a glance

<!-- 1.1.2: coordinator fills the table (Request | 1.1.1 | 1.1.2 | Opt out) for each runtime change, as in the 1.1.1 notes. -->

## Settings

<!-- 1.1.2: coordinator lists new or changed settings (for example a search switch), with defaults. If none: "No new settings." -->

## Operator actions

1. **Back up, deploy, restart workers**, following [UPGRADES.md](UPGRADES.md).
   <!-- 1.1.2: coordinator confirms whether `migrate` has anything to run. -->
2. **Upgrading from 1.1.0 or earlier:** run the legacy ACL audit first (above).
3. **If you followed the 1.1.1 bulk remediation:** you did not need `cache:clear`. If you ran
   it, there is nothing to undo: it dropped live realtime subscriptions, so clients must
   subscribe again, and it reset rate-limit counters.

<!-- 1.1.2: coordinator adds actions required by the runtime fixes, if any. -->

## SDK notes

<!-- 1.1.2: coordinator fills: which status codes and bodies change for clients, and whether any SDK change is needed (@mozia/js 0.3.0, @mozia/react-native 0.2.0, Flutter/iOS/Android 1.0.0). -->

## Known open issues

The full list is in
[FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#known-limitations-in-core-111).

- **F1 and F2 are not fixed.** A record's creator keeps access to it whatever its ACL says,
  and a membership change does not touch the ACLs of existing records (F1). Readers cannot
  see a record's author (F2). Until Core offers
  primitives for these, an application can enforce membership and authorship with its own
  backend as the only writer; see [TRUSTED_BACKEND.md](../TRUSTED_BACKEND.md) and its
  limitations.
  <!-- 1.1.2: coordinator states the plan for F1/F2 (the 1.1.1 notes pointed at ADR 0001, #33, which is still a proposal). -->
- **F3 is partly closed**, as in 1.1.1.

<!-- 1.1.2: coordinator removes from this list and from FEATURE_AVAILABILITY.md every item the 1.1.2 runtime changes close. -->
