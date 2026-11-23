# CLI

`mozia-cli` — a command-line client for apps, collections, records and keys.

::: warning Published version is behind the source
`mozia-cli` **is on npm** at version **0.1.0**. The source is **0.2.0**, which is **not**
published. `npm install -g mozia-cli` therefore succeeds and installs 0.1.0, an older
client than this page describes.
:::

## Verified

- **Automated tests**: CircleCI exercises the packaged CLI on Linux (Node 20, 22 and 24)
  and Windows (Node 22), including authentication, command contracts and exit codes.
- **Live against the Core 1.0.0 candidate on PostgreSQL 16**: 18 command tests and
  eight 2FA checks pass against the qualified Core security changes.
- **Package installation**: the generated tarball installs cleanly and its `mozia`
  entry point reports the expected version.

## Usage (unpublished draft)

```bash
mozia login --server https://your-mozia-server.com
mozia apps list
mozia collections create --app 1 --name notes
mozia records query --app 1 --collection 1
mozia keys list --app 1
```

## Login and tokens

`mozia login` exchanges a Dashboard account's email and password for a `mozia-cli` token
at `POST /api/cli/token`. The server never opens a Dashboard session for it.

**Two-factor authentication.** If the account has confirmed 2FA in the Dashboard, the
password alone is not enough. The server answers `401` with code `TWO_FACTOR_REQUIRED`,
and the client sends the request again with one of these:

- `code`: the current 6-digit code from the authenticator app. Each code is accepted only
  once.
- `recovery_code`: one of the account's recovery codes. A recovery code works once and is
  then replaced, as in the Dashboard. A code is spent once across the CLI and the
  Dashboard together: if both present the same code at the same moment, only one succeeds
  ([Security](/guide/security#guarantees)).

| Request | Answer |
| --- | --- |
| Wrong email or password | `422 VALIDATION_ERROR`, `errors.email` |
| Correct password, 2FA account, no code | `401 TWO_FACTOR_REQUIRED` |
| Wrong or reused code | `422 VALIDATION_ERROR`, `errors.code` |
| Unknown or already used recovery code | `422 VALIDATION_ERROR`, `errors.recovery_code` |
| Too many attempts | `429 RATE_LIMIT` with `Retry-After` |
| Success | `200`, `data`: `token`, `token_type` (`Bearer`), `expires_at` (ISO 8601, UTC), `user` |

Send `code` or `recovery_code`, never both. On an account without 2FA, a `code` is ignored.

Login is limited to 5 attempts a minute per address. In addition, 5 wrong second factors
in a minute lock the account out of CLI login for the rest of that minute, from any
address. Nothing is issued on a failed attempt.

A client built before this check existed cannot log in to an account with 2FA. It receives
`401 TWO_FACTOR_REQUIRED` and has no way to send a code.

**Token lifetime.** A `mozia-cli` token expires `MOZIA_CLI_TOKEN_TTL_DAYS` days after login
(default `30`, set by the server operator). After that, every request with the token answers
`401 UNAUTHENTICATED`, and the user runs `mozia login` again. Each user has at most one CLI
token: a new login replaces the earlier one.

**Revocation.** A CLI token stops working when any of these happens:

- `DELETE /api/cli/token` is called with the token. This is what `mozia logout` calls.
- The account's password is changed in the Dashboard settings.
- The account's password is reset.
- The account confirms two-factor authentication in the Dashboard. A token obtained with the
  password alone does not survive the switch to 2FA. Log in again with a code.
- An operator runs `php artisan mozia:cli-tokens:expire --days=0`
  ([Operations](/guide/operations#upgrades)).

A CLI token carries its user's full API access (Sanctum ability `*`). See
[Token abilities](/guide/security#token-abilities) for what that covers and the planned
narrowing.

Credentials are stored in `~/.mozia/config.json`. Set `MOZIA_CONFIG_DIR` to put them
elsewhere.

Successful commands exit `0`; failures exit `1`.

## Known limitations

- 0.2.0 unpublished; the registry copy is 0.1.0.
- The 0.2.0 candidate declares Apache-2.0; the previously published 0.1.0 was labelled MIT.
- CLI tokens currently have wildcard API abilities; see [Token abilities](/guide/security#token-abilities).
- Windows interactive prompts were not independently exercised; Windows command and token tests pass.
