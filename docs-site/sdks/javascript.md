# JavaScript SDK

`@mozia/js` — browser and Node, ESM, with TypeScript declarations.

::: warning Published version is behind the source
`@mozia/js` **is on npm** — versions **0.1.0** and **0.2.0**, both published 2026-03-14.
The documented and verified source is **0.3.0**, which is **not** published.
`npm install @mozia/js` therefore succeeds and installs **0.2.0**, an older client than
this page describes.
:::

## Verified

- 22 automated tests (request contracts and error mapping).
- **Live HTTP against Core**: signup, default-deny refusal, records CRUD, typed JSON
  equality, `404`, `401`, file upload and download, realtime refused with `503`.
- Installed from a generated tarball into a clean project: ESM import resolves and
  TypeScript declarations typecheck under `nodenext` with `strict`.

Not verified: browser runtime, realtime delivery with a transport.

## Usage (0.3.0 — unpublished draft)

```ts
import { Mozia } from '@mozia/js';

const mozia = new Mozia({
  serverURL: 'https://your-mozia-server.com',
  appKey: 'your-public-app-key',
});

// Signup takes `name`, not `username`.
await mozia.auth.signup(appId, {
  name: 'Ada Lovelace',
  email: 'user@example.com',
  password: 'secret',
  passwordConfirmation: 'secret',
});

const { data } = await mozia.auth.login(appId, {
  email: 'user@example.com',
  password: 'secret',
});

const client = mozia.withSession(data.session_token);
const records = await client.records.query(appId, collectionId, {
  where: { flag: true },
  limit: 10,
});
```

Surfaces: `auth`, `records`, `files`, `push`, `functions`, `livequery` (Core 1.0 refuses `push` and `functions`). Errors are raised
as `MoziaError`, carrying `status`, `code` and per-field `errors`.

## Known limitations

- 0.3.0 is unpublished; the registry copy is 0.2.0.
- The published package declares no `author` or `repository`, so its provenance cannot be
  traced from npm.
- Licence metadata on the published versions is unresolved — see the repository.
