# Compatibility

What Core 1.0 targets, what has actually been verified, and what is not implemented.

## Database engines

| Engine | Status |
| --- | --- |
| **PostgreSQL 16** | **The Core 1.0 target.** Core 1.0.0 was qualified here on PHP 8.2 and 8.4: the full test suite, a fresh installation, the foreign-key upgrade, backup and restore, queue and scheduler, live integration, the full browser suite, two-client realtime and the nginx upload limit. |
| PostgreSQL 18 | Testing of the 1.0.0 release candidate also ran here (full suite, backup and restore, realtime). Not qualified; `mozia:deployment-check` warns. |
| MySQL 8.4 | Regression coverage only, last run 2026-11-06; not part of the 1.0.0 qualification. **Not supported in production.** |
| MariaDB 10.11 / 11.4 | Regression coverage only, last run 2026-11-06; not part of the 1.0.0 qualification. **Not supported in production.** |

## PHP

PHP **8.2 or newer** is required. The Docker image ships 8.3; the Core 1.0.0 test
suite passes on 8.2 and 8.4. 8.3 is not separately tested.

The `db-compat-02` GitHub Actions workflow runs the regression suite on MySQL 8.4 and
MariaDB 10.11 and 11.4 so that a divergence in query semantics is caught early. It last
passed on 2026-11-06, before the 1.0.0 release candidate, and did not run for the 1.0.0
qualification. That is regression coverage, **not** production support. Running Mozia on them is
not a supported configuration.

## Query semantics

The repository carries a query-semantics contract that marks each clause implemented or
proposed. It is the authority; this page summarises it.

| Clause | Status |
| --- | --- |
| **C1** — missing field vs JSON null vs a value | **Implemented**, enforced on all four engines |
| **C2** — type-sensitive equality | **Implemented**, enforced on all four engines |
| C5.1 / C5.2 — case sensitivity, trailing space | Implemented |
| **C5.3** — collation does not vary results between deployments | **NOT implemented.** Pin collation explicitly if you need it. |
| C4 — ordering and cursor pagination | **Implemented**: stable default order, previous and next cursors, `422` for unusable cursors |
| C7.2 / C7.3 — `$regex` | **Implemented** on PostgreSQL: data fields only, 256 characters, no backreferences, 2 s limit. Dialects differ between engines; not portable. |
| Numeric domains, ordering, nested paths and others | See the contract — several remain proposals |

Implemented does not mean certified. The clauses above are pinned by tests that also run on
MySQL and MariaDB when the `db-compat-02` workflow runs (last on 2026-11-06), which is not
the same as supporting those engines in production.

## Realtime

**Beta** (best effort, at most once). Two-client delivery was verified on the release
candidate on PostgreSQL 18 and on PostgreSQL 16. See [Realtime](/guide/realtime).

## Self-hosted Core and hosted functionality

Everything documented here is **self-hosted Mozia Core**. It runs standalone and requires
no private package.

**Mozia Cloud** — coming soon, a hosted way to use Mozia; not available yet. Its billing
and quota layer is not part of Core and is not documented here. A Core deployment has no
billing or quota enforcement. Core's repository does contain a Stripe Payments plugin; it
is **off** unless `MOZIA_PAYMENTS_ENABLED=true`, and it is not supported in Core 1.0.

## Release status

This documentation describes Mozia Core **1.1.0**, which builds on **1.0.0**, the first
stable release. Statements about qualification and verification on these pages refer to
1.0.0 unless they name 1.1.0. Core 1.1.0 adds:

- one-time key provisioning: one public key per new app, secret keys only on request,
  values stored as hashes and shown once ([Keys](/api/keys));
- **Sign out everywhere** for an app user ([Sessions and keys](/guide/security#sessions-and-keys));
- `schema.strict`, which rejects undeclared fields ([Example app](/guide/example-app#the-model));
- `422` instead of `500` for a duplicate collection name;
- the PostgreSQL 16 client tools in the Docker image ([Backup and restore](/guide/backup-restore)).

There is no published container image: build it from source as in the
[Quick Start](/guide/quick-start). `@mozia/js` 0.3.0 and `@mozia/react-native` 0.2.0 are on
npm at the versions documented; see [SDK status](/sdks/).
