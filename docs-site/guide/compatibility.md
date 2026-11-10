# Compatibility

What Core 1.0 targets, what has actually been verified, and what is not implemented.

## Database engines

| Engine | Status |
| --- | --- |
| **PostgreSQL 16** | **The Core 1.0 target.** Release-candidate runs passed here: the full test suite and a fresh installation on PHP 8.2 and 8.4; and, on PHP 8.4, the foreign-key upgrade, backup and restore, queue and scheduler, live integration, browser smoke, two-client realtime and the nginx upload limit. Final qualification is still in progress. |
| PostgreSQL 18 | Release-candidate testing also ran here (full suite, backup and restore, realtime). Not qualified; `mozia:deployment-check` warns. |
| MySQL 8.4 | Compatibility test coverage. **Not supported in production.** |
| MariaDB 10.11 / 11.4 | Compatibility test coverage. **Not supported in production.** |

## PHP

PHP **8.2 or newer** is required. The Docker image ships 8.3; the release candidate's test
suite passes on 8.2 and 8.4. 8.3 is not separately tested.

MySQL and MariaDB are exercised in CI so that a divergence in query semantics is caught
early. That is regression coverage, **not** production support. Running Mozia on them is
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

Implemented does not mean certified. The clauses above are enforced by tests on MySQL and
MariaDB so divergence is caught, which is not the same as supporting those engines in
production.

## Realtime

**Beta** (best effort, at most once). Two-client delivery was verified on the release
candidate on PostgreSQL 18 and on PostgreSQL 16. See [Realtime](/guide/realtime).

## Self-hosted Core and hosted functionality

Everything documented here is **self-hosted Mozia Core**. It runs standalone and requires
no private package.

Hosted functionality — billing, quotas and the commercial layer — is a **separate private
product**. It is not part of Core and is not documented here. A Core deployment has no
billing or quota enforcement. Core's repository does contain a Stripe Payments plugin; it
is **off** unless `MOZIA_PAYMENTS_ENABLED=true`, and it is not supported in Core 1.0.

## Release status

Mozia has had **no public release**. There are no release tags and no published container
image. Two older SDK versions are on npm (see [SDK status](/sdks/)); nothing else is
published. This documentation describes the Core 1.0 **release candidate**.
