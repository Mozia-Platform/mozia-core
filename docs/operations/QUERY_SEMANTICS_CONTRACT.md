# Mozia Query Semantics Contract

**Version:** 0.2.0 — PARTIALLY IMPLEMENTED
**Status:** sections 1, 2 and the string clauses of section 5 are implemented and pinned
by regression tests. Everything else remains a proposal that no production code
implements.
**Evidence base:** last verified on four engines (PostgreSQL 16.15, MySQL 8.4.13, MariaDB
10.11.19 and MariaDB 11.4.13) on 2026-11-06. Core 1.1.2 is qualified on PostgreSQL 16 only;
MySQL and MariaDB qualification is planned for 1.2.0.

---

## Scope and standing

This document states what a Mozia record query **should** mean, independently of which
database serves it. It is not a description of current behaviour, and **PostgreSQL is not
the reference**: the evidence shows PostgreSQL violates several clauses below, so adopting
it as the contract would standardise its bugs.

Three kinds of statement appear, and they are not interchangeable:

| Marker | Meaning |
| --- | --- |
| **MUST** | Proposed binding behaviour. A dialect that cannot deliver it needs a normalisation, or the engine is not certifiable. |
| **OPEN** | A product decision nobody has made. Listed so it is not invented by whoever implements first. |
| *(evidence)* | What the engines actually do today, from DB-COMPAT-01. |

Implemented does not mean certified, and it does not make an engine supported.
**PostgreSQL 16 remains the only supported engine** (the Core 1.0 target; supported is not
certified). The clauses marked IMPLEMENTED are
exercised on MySQL 8.4 and MariaDB 10.11 and 11.4 so that a divergence is caught rather
than discovered later; that is regression coverage, not production certification. The
clauses still marked MUST without that label came from raw SQL probes rather than from
`RecordQueryBuilder`, and nothing about them has changed.

---

## 1. Missing key vs JSON null vs SQL NULL — IMPLEMENTED

Three states. They were conflated in different ways by different engines; they are now
distinguished identically on all four.

| State | Example | Must be |
| --- | --- | --- |
| **Absent** | `{}` | field does not exist |
| **JSON null** | `{"s": null}` | field exists, value is null |
| **SQL NULL** | column itself null | no record data at all |

**C1.1 MUST** — `$exists: true` matches a field present with JSON null.
**C1.2 MUST** — `$exists: false` matches only an absent field.
**C1.3 MUST** — the three states are distinguishable through the API.

*Original evidence.* PostgreSQL's `->>` yielded SQL NULL for both absent and JSON null, so
`$exists` returned `[1,2,5]` — **missing the JSON-null row**. The MySQL family returned
`[1,2,3,5]`, but for the wrong reason: `JSON_UNQUOTE` renders JSON null as the
four-character string `'null'`, which is not SQL NULL and is **indistinguishable from a
stored string `"null"`**.

*Resolution.* `$exists` now uses the typed form — `jsonb_exists()` / `JSON_CONTAINS_PATH`
— so the three states are distinguished through the record API on every engine.
`tests/Feature/FieldExistenceTest.php` and `tests/Feature/JsonNullSemanticsTest.php` pin
it; both last ran on all four engines on 2026-11-06, and the Core 1.1.2 qualification runs
them on PostgreSQL 16 only.

The null operand has a rule worth stating plainly, because it differs from every other
operand: `{"v": {"$eq": null}}` and `{"v": {"$ne": null}}` are disjoint and **neither**
matches a record where the field is absent. A field that is not there is neither equal to
null nor unequal to it; `$exists: false` is the question that asks about absence.

---

## 2. Type-sensitive equality — IMPLEMENTED

**C2.1 MUST** — JSON booleans, strings and numbers retain distinct types. A query for
boolean `true` does not match the string `"true"`, and a query for number `9` does not
match the string `"9"`.
**C2.2 MUST** — `$eq` and `$ne` compare both value and JSON type.
**C2.3 MUST** — `$ne` matches records where the field is present with a different value.

**C2.4 MUST** — for any operand other than null, an absent field and a JSON-null field
both satisfy `$ne`. For the null operand see section 1.

*Original evidence.* Every engine matched both the boolean `true` and the string `"true"`
for the same query: `[1,5]` on all four. Type collapse on extraction was **universal**, not
a MySQL problem.

*Resolution.* Each JSON type now has its own predicate, built from `JSON_TYPE` /
`jsonb_typeof` (whose result differs in case between families — PostgreSQL `string`, the
MySQL family `STRING` — which the implementation accounts for). `$eq`, `$ne`, `$in` and
`$nin` all ask that one question in one place rather than each deciding separately.
`tests/Feature/TypeSensitiveEqualityTest.php` and `tests/Feature/TypedOperatorsTest.php`
pin the types; `tests/Feature/NullMembershipTest.php` pins `$in`/`$nin`.

**OPEN 2.a is resolved** by C2.4, which was previously undecided.

---

## 3. Numeric comparison

**C3.1 MUST** — `$gt`, `$gte`, `$lt`, `$lte` operate on JSON **numeric** values only.
**C3.2 MUST** — a numeric-looking string (`"9"`) does **not** match a numeric range.
**C3.3 MUST** — booleans, objects, arrays, null and absent fields do not match numeric ranges.
**C3.4 MUST** — a malformed stored value **never aborts the query**.
**C3.5 MUST** — a non-numeric stored value is **never silently read as zero**.
**C3.6 MUST** — an invalid numeric **query operand** is rejected by query validation
(a 4xx), not by the database at row level.

*Evidence — the engines fail in opposite directions.* With one `"not-a-number"` row
present, PostgreSQL raised `22P02` and **lost the whole result set**; MySQL 8.4 and both
MariaDB versions returned rows with the value silently coerced. Neither is acceptable:
one is a denial of service on a single bad record, the other is a wrong answer.

**OPEN 3.a — precision, overflow and large integers.** Unresolved and deliberately not
decided here:

- integers beyond 2^53, where JSON itself is ambiguous and PHP's `json_decode` and the
  engines disagree;
- decimal scale — PostgreSQL `numeric` is unbounded, `DECIMAL(65,10)` is not. The
  `DECIMAL(65,10)` used in the probes is a placeholder, **not a decision**;
- overflow behaviour — raise, saturate, or exclude the row;
- `-0`, `NaN`, `Infinity`. PostgreSQL 16 normalised `-0` to `0`.

---

## 4. Ordering and cursor pagination

**C4.1 MUST** — numeric fields order numerically. `9` sorts before `10`.
**C4.2 MUST** — NULL ordering is identical on every engine. *(Proposed: NULLs last on ASC,
first on DESC — matching PostgreSQL's default only because a choice is required.)*
**C4.3 MUST** — the filter expression and the ORDER BY expression are the same expression.
**C4.4 MUST** — a complete cursor walk returns every matching record exactly once.
**C4.5 MUST** — ordering is total: a tie-break on `id` is always appended.
*(Implemented in REL-04, including the default order: `created_at DESC, id DESC`.)*

**C4.6 IMPLEMENTED (REL-04/REL-04C)** — cursor tokens.
- A first page (no `skip`, at most one order field) carries `meta.next_cursor` (null on the
  last page) and `meta.prev_cursor: null`. A page reached by `skip` carries neither.
- `cursorDirection=before` returns the page immediately before the cursor, in display
  order; `prev_cursor` is null when nothing lies further back. Any other direction value is
  422 under `errors.cursorDirection`; an empty value means the default, `after`.
- The token is `base64(json{id, field, value})`, or the legacy `{id, created_at}` on the
  default order. It is opaque to clients and unchanged by REL-04C.
- A token this API did not issue is **422**, `code: VALIDATION_ERROR`,
  `errors.cursor: ["The cursor is not a valid cursor token."]`. A token for a different
  order field is 422 with `["The cursor does not match the order of this query."]`. Neither
  is ever answered with page one or a 500.
- **Not detected** (the token does not carry it): a changed sort direction on the same
  field, a changed `where`, a token from another collection or application. Such a token
  is applied as the position it names, and only bounds rows the caller may read.
- A walk ordered by a field that holds objects or arrays stops at the first such value
  with the 422 above; ordering by a structured field is not supported for cursors.

*Evidence.* Uncast ordering is lexicographic on **all four** engines — `10` before `9`.
NULL position diverges: PostgreSQL `[5,1,2,3,4]` (nulls last), the MySQL family
`[4,5,1,2,3]` (nulls first). Worse, on the MySQL family the JSON-null row sorts **among
the strings** as `'null'` rather than as a null, so it is not merely a position difference.

> **Harness defect, found while reviewing this evidence:** DB-COMPAT-01's CONTRACT 6
> expressed C4.2 using `NULLS LAST`, which is PostgreSQL-only syntax. It failed on the
> MySQL family with `SQLSTATE[42000]` — a **syntax error, not a semantic mismatch**. That
> contract result must be disregarded and the test rewritten portably
> (`ORDER BY (expr IS NULL), expr`). See the correction register in the DB-COMPAT-02 report.

---

## 5. Case sensitivity, trailing space, collation — PARTIALLY IMPLEMENTED

**C5.1 MUST** — string equality on record data is case-sensitive.
**C5.2 MUST** — trailing whitespace is significant.
**C5.3 MUST** — collation does not vary the result of a record query between deployments.

*Evidence.* Case sensitivity holds on all four — **correcting DB-01B**, which inferred that
a `*_ci` collation would make JSON comparison case-insensitive. It does not; JSON
extraction does not inherit the column collation.

Trailing space originally did **not** hold: `'John ' = 'John'` matched on MySQL 8.4 and
both MariaDB versions, and did not on PostgreSQL. PAD SPACE semantics were live.

*Resolution (C5.1, C5.2).* String equality compares the unquoted value and, on the MySQL
family only, additionally requires equal character length. Two strings equal under a PAD
SPACE collation differ only by trailing blanks, so the length requirement removes exactly
that difference and nothing else. PostgreSQL needs no guard and does not get one.
`tests/Feature/StringEqualityTest.php` pins it; it last ran on all four engines on
2026-11-06.

**C5.3 is NOT implemented.** Collation defaults still differ even between MariaDB LTS
releases — 10.11 `utf8mb4_general_ci`, 11.4 `utf8mb4_uca1400_ai_ci` — so a deployment that
wants C5.3 must pin collation explicitly. Nothing in this correction pins it. PostgreSQL alone
varies too: ordered by its default collation, a glibc `en_US.UTF-8` cluster returns "Johnny"
before "John Smith" and a byte-order cluster the reverse (REL-13, CircleCI PostgreSQL 16.15).

**OPEN 5.a** — whether `app_users.email` uniqueness is case-sensitive. This is an identity
decision, not a query one, and changes signup behaviour between engines.

---

## 6. Nested paths and arrays

**C6.1 MUST** — dot paths address nested objects: `author.name`.
**C6.2 MUST** — array elements are addressable by index.
**C6.3 MUST** — a path into a non-object yields "absent", not an error.

*Evidence.* Syntax is structurally different, not cosmetic: `data->'a'->>'b'` and
`data->'arr'->>0` on PostgreSQL versus `'$.a.b'` and `'$.arr[0]'` on the MySQL family.
Both resolved correctly where tested.

---

## 7. Regex

**C7.1 MUST** — `$regex` has one documented dialect across all engines, or is restricted
to the subset all three implement identically.
**C7.2 MUST** — `$regex` against a non-text column is rejected by validation, not passed
to the engine. *(Implemented in REL-04C: `$regex` on `id`, `created_at`/`createdAt` or
`updated_at`/`updatedAt` is 422 under `errors.where`, anywhere in the query, `$or`/`$and`
included. Record data fields are unchanged.)*

*Evidence.* Three incompatible dialects. `\bJohn\b` matched on the MySQL family and
returned nothing on PostgreSQL. `REGEXP` against the `id` column raised `42601` on
PostgreSQL and worked on the MySQL family — the production bug in
`RecordQueryBuilder::applyTableColumnCondition()`, fixed by C7.2 above.

**C7.3 MUST** — `$regex` cannot hold a database backend. *(Implemented in REL-09B.)*
- A pattern longer than `MOZIA_QUERY_REGEX_MAX_LENGTH` (default 256 characters) is 422.
- A pattern with a backreference is 422: `\1`–`\9`, `\k<…>`, `\g{…}` or `(?P=…)`.
  An escaped backslash followed by a digit (`\\1`) is a literal and is allowed.
- On PostgreSQL, a read that carries `$regex` runs under `statement_timeout =
  MOZIA_QUERY_REGEX_TIMEOUT_MS` (default 2000 ms), scoped to that read's transaction.
  Reaching it is 422 under `errors.where`; the setting never applies to another statement.
- A pattern PHP's PCRE accepts but PostgreSQL rejects is 422 ("Invalid regex pattern"), not
  500. Examples: a named group, a possessive quantifier, a repetition count over 255.
- No response carries SQL.

*Evidence (REL-09, PostgreSQL 18).* `^(.*)(.*)(.*)\3\2\1$` took 9.8 s against one
401-character value, and passed a 20 s timeout at 1,601 characters. Without
backreferences PostgreSQL's engine is automaton-based and these timings did not occur, but
the length of stored values is not bounded. The time limit, not the pattern checks, is what
bounds the work; the pattern length cap alone is **not** ReDoS protection.

*Compatibility.* Backreferences and patterns over the limit used to be accepted, and were
never documented. Realtime subscription filters use the same validation; the PHP matcher
behind them is bounded by PCRE's backtrack limit and treats an exhausted match as no match.

**OPEN 7.a** — restrict `$regex` to a portable subset, normalise per dialect, or drop it.
The MySQL family (not supported in 1.0) has no statement time limit for `$regex`.

---

## 8. Search and count confidentiality

**C8.1 MUST** — `meta.total` counts exactly the records the caller may read.
**C8.2 MUST** — search results and counts are identical across engines for identical data.
**C8.3 MUST** — no hidden field is inferable through filtering, ordering, search, counts or
pagination *(restating DATA-01, which this contract must not weaken)*.

*Evidence — a confirmed cross-engine divergence with a DATA-01 consequence.* The serialized
JSON that `plugins/search/SearchService` matches against is **engine-dependent**:

| Engine | Stored form | `%": "%` | `%":"%` |
| --- | --- | --- | --- |
| PostgreSQL 16.15 | `{"b": true, "n": 9, …}` normalised, keys reordered | `[1,2,5]` | `[]` |
| MySQL 8.4.13 | `{"b": true, "n": 9, …}` normalised | `[1,2,5]` | `[]` |
| MariaDB 10.11 / 11.4 | `{"s":"John","n":9,…}` **verbatim, insertion order** | `[]` | `[1,2,5]` |

A term containing a structural character matches on one engine and not the other, and the
pre-ACL row count feeding `meta.total` moves with it. DATA-01 names `meta.total` an
inference channel, so **C8.2 is a security clause, not an ergonomics one.**

Search case sensitivity also differs: `%john%` matched on all three MySQL-family engines
and not on PostgreSQL, because `LIKE` is case-sensitive there and the plugin's
PostgreSQL branch uses `ILIKE` while the fallback relies on a `_ci` collation.

---

## 9. Principal identity and ACL

**C9.1 MUST** — record and field ACL evaluation is identical on every engine.
**C9.2 MUST** — ACL principal separation (FIX-02D) holds regardless of engine.
**C9.3 MUST** — a denial is a denial on every engine; no engine returns a row another withholds.

*Evidence.* **None.** No ACL path has been exercised on any engine but PostgreSQL. This is
the central gap DB-COMPAT-02 exists to close, and until it is closed no engine can be
certified regardless of how the clauses above resolve.

---

## Changelog

| Version | Change |
| --- | --- |
| 0.1.0 | Initial draft from DB-COMPAT-01 runtime evidence. No clause implemented. |
| 0.2.0 | Sections 1 and 2 implemented and pinned by regression tests on PostgreSQL 16, MySQL 8.4 and MariaDB 10.11 and 11.4. C5.1 and C5.2 implemented; C5.3 explicitly not. OPEN 2.a resolved as C2.4. Sections 3, 4, 6, 7, 8 and 9 unchanged and still unimplemented. |
