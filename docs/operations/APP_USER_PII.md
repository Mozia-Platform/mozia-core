# App-user personal data

## What was wrong

`/apps/{app}/users` and `/apps/{app}/push` authorized `view` on the App. `AppPolicy::view`
is `userBelongsToApp` — any role, including one with no permissions at all. Both pages
then served the app's end users.

Reproduced with a role holding only `records.read`:

```json
{
  "id": 1, "app_id": 1,
  "name": "Ann Roster",
  "email": "ann@auth04.test",
  "email_verified_at": "...", "created_at": "...", "updated_at": "..."
}
```

Records have had per-principal authorization since DATA-02. The people behind them had
none.

## The capability

`app_users.read`. Default-deny: it is absent from `viewerDefaults()` and
`editorDefaults()`, so **no built-in role except admin holds it** and no existing
installation gains anything on upgrade. `adminDefaults()` is `all()`, so admins keep it.

| Who | Roster access |
|---|---|
| App owner | yes — `userHasPermission()` admits the owner before consulting a role |
| Super admin | yes |
| Role granted `app_users.read` | yes |
| Admin role | yes (holds everything) |
| Viewer, editor, or any custom role without the grant | **no** |
| Member of another app | no |

## Where it applies

| Surface | Before | After |
|---|---|---|
| `GET /apps/{app}/users` | membership | `app_users.read` (403 otherwise) |
| `GET /apps/{app}/push` | membership | `installations.read` for the page; addresses need `app_users.read` |
| `InstallationResource`, `AppSessionResource` | `app_user.email` always | email only for a holder; `name` always |
| Record relation picker | `Name (#id)` to any `records.read` holder | `App user #id` without the grant |

**Push-send authorization is deliberately separate from roster access.** Reaching the
push page is about installations, so it is gated on `installations.read`. An operator who
manages push does not acquire the customer's address book on the way in, and an operator
who may read the roster does not thereby gain push.

The picker still works without the grant: the id is what the control submits, and it is
unchanged. Only the label stops naming anyone.

## Name and address are not the same rule

A name is personal data, but withholding it everywhere would make a session list
unreadable without telling anyone anything they could not already infer. The line is
**enumeration versus attribution**:

- **Enumeration** — listing the app's users as a set — needs `app_users.read`. That is the
  roster page and the relation picker, which offers every end user in the app.
- **Attribution** — naming the one user attached to a row the operator is already
  authorized to manage — does not. That is a session, an installation, or a file: the
  operator can already see the row, and the name says whose it is.

The **address** is withheld in both cases without the grant, because it is contact
information and has no part in managing any of those rows.

## What the review found, and what it changed

Three ways around the gates above, each fixed here:

- **`/apps/{app}/settings` served sessions, installations and keys on membership alone.**
  The same rows the API serves under `sessions.read`, `installations.read` and
  `keys.manage`, one URL away — which would have made gating `/push` on
  `installations.read` pointless. Each block is now built under its own gate.
- **`AppUserVisibility::mayReadForRequest()` answered "no" for every key principal**,
  including the master key, because key middleware never calls `Auth::setUser()`. That
  would have silently dropped `app_user.email` from the installations and sessions APIs
  for every server-side key — an SDK contract change nobody asked for — and it
  contradicted the relation resolver, where a secret key *is* administrative. One rule
  now: secret and master keys yes, public client keys no.
- **Logged response bodies kept addresses out of reach of the redactor.** `email` was not
  in `SensitiveDataRedactor`'s key pattern, so an operator with `app_users.read` fetching
  a relation include persisted end-user addresses into the devtools API debugger, which
  was then gated on `devtools.read` alone. Added. (Since 1.1.2 the logged bodies go only
  to members who may manage master keys; see
  [FEATURE_AVAILABILITY.md](FEATURE_AVAILABILITY.md#devtools-conditional).)

## Reading this in code

Go through `App\Support\Security\AppUserVisibility::mayRead()` (or `mayReadForRequest()`
in a resource). It is asked from a page controller, two API resources and a relation
picker; four copies of a permission check is three chances for one of them to drift.

## Compatibility

A role that was relying on membership to reach the roster now gets 403. Grant
`app_users.read` to restore it — do not widen anything else. The built-in viewer and
editor roles never had a *documented* right to this data; they had it by accident.

## The way around it, closed

`RecordRelationResolver::normalizeAppUser()` treated **any** dashboard viewer as
administrative, on the stated grounds that they "already read these elsewhere". AUTH-04
removed elsewhere, and that left `?include=` on a relation to `app_users` as a way to
collect addresses with nothing but `records.read`. A dashboard viewer now needs the same
explicit grant the roster page requires.

Key principals are unchanged: a secret or master key is server-side and administrative.
Since 1.1.2 (R4, [IDENTIFIER_DISCLOSURE.md](IDENTIFIER_DISCLOSURE.md)) app users and
public client keys get neither the address nor the display name: only the id, except an
app user resolving a relation to themselves.
