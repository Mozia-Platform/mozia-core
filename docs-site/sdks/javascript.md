# JavaScript SDK

`@mozia/js` — browser and Node, ESM, with TypeScript declarations.

::: warning Published version is behind the source
`@mozia/js` **is on npm** — versions **0.1.0** and **0.2.0**, both published 2026-03-14.
The documented and verified source is **0.3.0**, which is **not** published.
`npm install @mozia/js` therefore succeeds and installs **0.2.0**, an older client than
this page describes.
:::

## Verified

- Automated tests for request contracts and error mapping.
- Installed from a generated tarball into a clean project: ESM import resolves and
  TypeScript declarations typecheck under `nodenext` with `strict`.
- Live HTTP against **Core 1.0.0 on PostgreSQL 16**: **pending —
  MOZIA-SDK-REMEDIATION-01**. Earlier live runs (signup, default-deny refusal, records
  CRUD, `404`, `401`, file upload and download, realtime refused with `503`) used a
  pre-1.0 Core on PostgreSQL 18 and are not counted.

Not verified: browser runtime.

## Usage (0.3.0 — unpublished draft)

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

- 0.3.0 is unpublished; the registry copy is 0.2.0.
- The published package declares no `author` or `repository`, so its provenance cannot be
  traced from npm.
- Licence metadata on the published versions is unresolved — see the repository.
