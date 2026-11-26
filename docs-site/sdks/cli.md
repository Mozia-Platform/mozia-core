# CLI

`mozia-cli` — a command-line client for apps, collections, records and keys.

::: warning 0.2.0 is not on npm yet
The npm package `mozia-cli` is the older **0.1.0**: `npm install -g mozia-cli` succeeds
but installs a client without the `keys` and `collections permissions` commands. This page
describes **0.2.0**, which is not published. Build it from source until it is.
:::

## Install 0.2.0 from source

You need Node.js 20 or newer and git.

```bash
git clone https://github.com/Mozia-Platform/mozia-cli.git
cd mozia-cli
npm ci && npm run build && npm pack
npm install -g ./mozia-cli-0.2.0.tgz
mozia --version   # 0.2.0
```

## Verified

- **Automated tests**: CircleCI exercises the packaged CLI on Linux (Node 20, 22 and 24)
  and Windows (Node 22), including authentication, command contracts and exit codes.
- **Live against the Core 1.0.0 candidate on PostgreSQL 16**: 18 command tests and
  eight 2FA checks pass against the qualified Core security changes.
- **Live against a local Core 1.1.0 build**: `apps create` prints the Default client key
  once, `keys list` shows names and fingerprints, and a member without `keys.manage` gets
  `403`.
- **Package installation**: the generated tarball installs cleanly and its `mozia`
  entry point reports the expected version.

## Usage

```bash
mozia login --server https://your-mozia-server.com
mozia apps list
mozia apps create --name "Notes"            # prints the Default client key once
mozia collections create --app 1 --name notes
mozia records query --app 1 --collection 1
mozia keys list --app 1
```

## App keys

A key's value is shown once and never again: the server keeps only a hash. If you lose a
value, rotate the key in the Dashboard (**Settings → Security & Keys → Rotate**) or with
`POST /api/apps/{app}/keys/{key}/regenerate`; the CLI has no rotate command.

**`mozia apps create`** prints the keys the server issues with the app, right after the
app is created and before any template collection. Values go to **standard output**, each
on its own line; notes about them go to standard error:

```text
Created app "Notes" (id: 12)
Slug: notes

Public key: Default client key (client_key)
mz_client_<value>
Fingerprint: mz_client_…4f2a
```

- The **Default client key** is the SDK `appKey`; it is public and meant to ship in apps.
- `--with-server-key` adds a secret **Server key** (`rest_api_key`), printed the same way
  under `Secret key:`. Keep it on servers.
- When standard output is not a terminal (`mozia apps create … > keys.txt`), a note on
  standard error says the values went to standard output.
- Against Core 1.0.x, which returns no keys with a new app, the CLI says so and suggests
  `mozia keys create --app <id> --type client_key`.

**`mozia keys create`** creates one key and prints `Raw key: <value>` once, with `Name:`
and `Fingerprint:`. `--name` (`-n`) labels it:

```bash
mozia keys create --app 12 --type client_key --name "iOS app"
mozia keys create --app 12 --type rest_api_key --name "CI server"
```

**`mozia keys list`** shows `id`, `name`, `type`, `fingerprint`, `status` (`active`,
`expired` or `revoked`), `created_at`, `expires_at` and `last_used_at`, never a value. It
needs the `keys.manage` permission on the app; without it the server answers `403` and the
CLI exits `1`.

Key values never reach standard error, error messages or `~/.mozia/config.json`.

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

- 0.2.0 is not published; the registry copy is 0.1.0. Install 0.2.0 [from source](#install-0-2-0-from-source).
- The 0.2.0 candidate declares Apache-2.0; the previously published 0.1.0 was labelled MIT.
- CLI tokens currently have wildcard API abilities; see [Token abilities](/guide/security#token-abilities).
- Windows interactive prompts were not independently exercised; Windows command and token tests pass.
