# JavaScript and Node

**Goal:** sign in, create a note, query it back, handle a rejection, clean up —
in one file you can run with `node`.

**Before you start:** this page uses the `notes` collection from the
[Example app](../guide/example-app), where app users may create, read, update and delete,
and an app user who can sign in. With the narrower grants of the
[Quick Start](../guide/quick-start) (read and create only), the final delete is refused.

## Install

`npm install @mozia/js` installs **0.3.0**, the version this page documents. See
[SDK status](../sdks/).

```bash
npm install @mozia/js
```

## The whole thing

```js
import { Mozia, MoziaError } from '@mozia/js';

const mozia = new Mozia({
  serverURL: 'https://your-mozia-server.example',
  appKey: process.env.MOZIA_APP_KEY,
});

const APP = 1;      // your app id
const NOTES = 1;    // your collection id

// 1. Sign in. A public key alone cannot write records.
const { data } = await mozia.auth.login(APP, {
  email: 'ada@example.test',
  password: 'correct horse battery staple',
});
const client = mozia.withSession(data.session_token);

// 2. Create a note.
const created = await client.records.create(APP, NOTES, {
  title: 'Written from Node',
  done: false,
  priority: 2,
});

// 3. Query with a typed JSON filter. `false` stays a boolean.
const open = await client.records.query(APP, NOTES, {
  where: { done: false },
  order: '-priority',
});
console.log(open.data.map((r) => r.data.title));
console.log('total:', open.meta?.total ?? '-');

// 4. Failures arrive as MoziaError, with the status and the server's code.
try {
  await client.records.create(APP, NOTES, { body: 'no title' });
} catch (e) {
  if (e instanceof MoziaError) console.log(e.status, e.code, e.message);
  else throw e;
}

// 5. Clean up.
await client.records.delete(APP, NOTES, created.data.id);
```

## Expected result

Run against a server whose `notes` collection requires `title`:

```
[ 'Ship v1', 'Written from Node', 'Buy milk' ]
total: 3
422 VALIDATION_ERROR Validation failed.
```

That is the output of the code above, copied from running it — the three
`console.log` calls, in order. The create and the delete print nothing.

## Requirements

- **Node 18 or newer.** The SDK calls global `fetch`, which earlier versions lack.
- **ESM only.** `require('@mozia/js')` fails. Use `"type": "module"`, a `.mjs`
  file, or `await import('@mozia/js')` from CommonJS.

## `meta` may be absent

`meta` is optional on the response type. Read it as `res.meta?.total ?? '-'`, not
`res.meta.total` — a missing `meta` otherwise throws a `TypeError` instead of
showing you the records you did get.

## Troubleshooting

An empty list with HTTP 200 usually means you are reading without a session.
See [Troubleshooting](../guide/troubleshooting).
