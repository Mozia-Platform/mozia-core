# Compatibility

What is certified, what is merely covered by tests, and what is not implemented.

## Database engines

| Engine | Status |
| --- | --- |
| **PostgreSQL 16** | **The certified engine.** Release verification runs on it. |
| MySQL 8.4 | Compatibility test coverage. **Not certified for production.** |
| MariaDB 10.11 / 11.4 | Compatibility test coverage. **Not certified for production.** |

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
| Regex | **Open limitation.** Dialects differ between engines; not portable. |
| Numeric domains, ordering, nested paths and others | See the contract — several remain proposals |

Implemented does not mean certified. The clauses above are enforced by tests on MySQL and
MariaDB so divergence is caught, which is not the same as supporting those engines in
production.

## Realtime

Delivery is **not release-verified**. See [Realtime](/guide/realtime).

## Self-hosted Core and hosted functionality

Everything documented here is **self-hosted Mozia Core**. It runs standalone and requires
no private package.

Hosted functionality — billing, quotas and the commercial layer — is a **separate private
product**. It is not part of Core, is not documented here, and Core contains no charging
code. A Core deployment has no billing or quota enforcement.

## Release status

Mozia has had **no public release**. There are no published packages, no release tags and
no published container image. See [SDK status](/sdks/).
