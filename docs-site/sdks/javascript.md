# JavaScript SDK

`@mozia/js` — browser and Node, ESM, with TypeScript declarations.

::: tip Published
`@mozia/js` **0.3.0** is on npm (`latest`, published 2026-11-25), the version this page
describes. `npm install @mozia/js` installs it. Versions 0.1.0 and 0.2.0 (2026-03-14)
are older clients.
:::

## Verified

- Automated tests for request contracts and error mapping.
- The published 0.3.0 package installed into a clean project: ESM import resolves and
  TypeScript declarations typecheck under `nodenext` and `bundler` with `strict`;
  Node 18, 20, 22 and 24.
- Live HTTP against **Core 1.0.0 (`v1.0.0`) on PostgreSQL 16**: the live suite (48
  tests), realtime through Reverb (55 passed, 2 skipped by design), the SDK in headless
  Chromium against the live server (23) and the rate-limit check (1) pass.
- Browser smoke tests (26) pass.

## Usage (0.3.0)

```ts
import { Mozia } from '@mozia/js';

const mozia = new Mozia({
  serverURL: 'https://your-mozia-server.com',
  appKey: 'your-public-app-key',
});

// Signup takes `name`, not `username`; the password needs at least 8 characters.
await mozia.auth.signup(appId, {
  name: 'Ada Lovelace',
  email: 'user@example.com',
  password: 'correct horse battery staple',
  passwordConfirmation: 'correct horse battery staple',
});

const { data } = await mozia.auth.login(appId, {
  email: 'user@example.com',
  password: 'correct horse battery staple',
});

const client = mozia.withSession(data.session_token);
const records = await client.records.query(appId, collectionId, {
  where: { flag: true },
  limit: 10,
});
```

`collectionId` is the collection's **numeric id**. Live queries
(`livequery.subscribe`) name the collection instead, and need the transport settings
— `reverbKey`, `reverbHost`, `reverbPort`, `reverbSecure` — set explicitly. Realtime is
**Beta**.

Surfaces: `auth`, `records`, `files`, `livequery`. Errors are raised as `MoziaError`,
carrying `status`, `code`, per-field `errors` and `retryAfter`.

`push` and `functions` are not available to a client: Core 1.0 serves them only to a
server key, which must never ship in a client. In 0.3.0 they are deprecated and fail
**locally, without a request**, with `MoziaError` code `CLIENT_UNSUPPORTED` and no HTTP
status.

## Known limitations

- The older 0.1.0 and 0.2.0 on npm declare no `author` or `repository` and are labelled
  MIT; 0.3.0 is Apache-2.0 and declares both.
