# React

**Goal:** render a list of notes from Mozia in a Vite + React app, with the session,
the cleanup and the error path all in place.

Verified with React 19, Vite 7, TypeScript 5.9.

## Install

```bash
npm create vite@latest my-app -- --template react-ts
cd my-app
npm install @mozia/js
```
::: warning The published package is older than this guide
`npm install @mozia/js` **works**, and installs the current npm latest, **0.2.0**.
The examples on this page were written against and tested with **0.3.0**, which is
**not published yet** — they were run from a locally packed build of the source.

So installing today does not reproduce what is tested here. Treat every
`npm install @mozia/js` command on this page as **pending revalidation** once 0.3.0 is
published. [SDK status](../sdks/) lists what 0.2.0 does and does not include.
:::


## One client for the app

```ts
// src/mozia.ts
import { Mozia } from '@mozia/js';

// Only a PUBLIC key belongs here. Anything prefixed VITE_ is inlined into the
// bundle, which is exactly why a secret key must never be one.
export const mozia = new Mozia({
  serverURL: import.meta.env.VITE_MOZIA_URL,
  appKey: import.meta.env.VITE_MOZIA_APP_KEY,
});

export const APP_ID = Number(import.meta.env.VITE_MOZIA_APP_ID);
export const NOTES = Number(import.meta.env.VITE_MOZIA_COLLECTION_ID);
```

```bash
# .env
VITE_MOZIA_URL=https://your-mozia-server.example
VITE_MOZIA_APP_KEY=mz_js_your_public_key
VITE_MOZIA_APP_ID=1
VITE_MOZIA_COLLECTION_ID=1
```

## The component

```tsx
import { useEffect, useState } from 'react';
import { MoziaError, type Record as MoziaRecord } from '@mozia/js';
import { APP_ID, NOTES, mozia } from './mozia';

export default function App() {
  const [notes, setNotes] = useState<MoziaRecord[]>([]);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    // A resolved request must not set state on an unmounted component.
    let active = true;

    (async () => {
      // Sign in first. A public key on its own reads only records whose ACL
      // grants the public; records an app user created are owner-scoped, so
      // without a session this list comes back empty rather than failing.
      const { data } = await mozia.auth.login(APP_ID, {
        email: 'ada@example.test',
        password: 'correct horse battery staple',
      });
      const client = mozia.withSession(data.session_token);
      const res = await client.records.query(APP_ID, NOTES, {
        where: { done: false },
        order: '-priority',
      });
      if (active) setNotes(res.data);
    })().catch((e: unknown) => {
      if (!active) return;
      setError(e instanceof MoziaError ? `${e.status} ${e.code ?? ''}` : String(e));
    });

    return () => {
      active = false;
    };
  }, []);

  if (error) return <p>Error: {error}</p>;

  return (
    <ul>
      {notes.map((n) => (
        <li key={n.id}>{String(n.data.title)}</li>
      ))}
    </ul>
  );
}
```

## Expected result

Two open notes render, highest priority first:

```
• Ship v1
• Buy milk
```

Verified in headless Chromium against a live Mozia Core: list rendered, **0 console
errors**, no secret-key pattern anywhere in `dist/`.

## Cleanup and unmounting

The SDK does not accept an `AbortSignal`, so a request cannot be cancelled. The
`active` flag is the next best thing: the request still completes, but it no longer
writes to state. Without it, React logs an update-on-unmounted warning in
development and you risk overwriting newer state in a fast-navigating app.

## Bundle size

A production build of this app produced a 228 kB main chunk and a **separate 61 kB
`pusher` chunk that the page never requested** — live query is behind a dynamic
import, so realtime costs nothing until you subscribe.

## Troubleshooting

Empty list, HTTP 200, no error? You are reading without a session. See
[Troubleshooting](../guide/troubleshooting).
