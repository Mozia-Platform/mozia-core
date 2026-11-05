# Next.js

**Goal:** read notes in a Server Component, so the key stays on the server and the
browser receives rendered HTML.

Verified with Next.js 16.4.5, App Router, React 19, TypeScript 5.9.

## Install

```bash
npx create-next-app@latest my-app --ts --app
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


## Server Component

Server Components may hold a secret key, because they never reach the browser. The
absence of a `NEXT_PUBLIC_` prefix is what keeps the value server-side.

```tsx
// app/notes/notes-list.tsx
import { connection } from 'next/server';
import { Mozia } from '@mozia/js';

// The master key is used here because this is an administrative view that must
// see every record. A record created by an app user is owner-scoped, so a
// rest_api_key reads it as an empty list, not as an error. Never let a master
// key reach a client component.
const server = new Mozia({
  serverURL: process.env.MOZIA_URL!,
  appKey: process.env.MOZIA_MASTER_KEY!,
});

const APP_ID = Number(process.env.MOZIA_APP_ID);
const NOTES = Number(process.env.MOZIA_COLLECTION_ID);

export default async function NotesList() {
  // Opt out of prerendering: the query must run per request, not at build time.
  await connection();

  const res = await server.records.query(APP_ID, NOTES, { order: '-priority' });

  return (
    <ul>
      {res.data.map((n) => (
        <li key={n.id}>{String(n.data.title)}</li>
      ))}
    </ul>
  );
}
```

## The Suspense boundary is required

This is the part that will stop your build if you skip it.

```tsx
// app/notes/page.tsx
import { Suspense } from 'react';
import NotesList from './notes-list';

export default function NotesPage() {
  // Next.js 16 streams uncached data instead of prerendering it, so the
  // component that talks to Mozia has to sit inside a Suspense boundary.
  return (
    <Suspense fallback={<p>Loading notes…</p>}>
      <NotesList />
    </Suspense>
  );
}
```

Without it, `next build` fails:

```
Error: Route "/notes": Next.js encountered uncached or runtime data during prerendering.
`fetch(...)`, `cookies()`, `headers()`, `params`, `searchParams`, or `connection()`
accessed outside of <Suspense> prevents the route from being prerendered
```

The SDK calls `fetch`, which Next.js treats as uncached data. Your options are the
`<Suspense>` boundary above, `export const instant = false` to block instead of
stream, or `"use cache"` if the data may be cached.

`export const dynamic = 'force-dynamic'` is **rejected** in Next.js 16 when
`cacheComponents` is enabled — use `connection()` as shown.

## Expected result

```
Route (app)
┌ ○ /
├ ○ /_not-found
└ ◐ /notes

◐  (Partial Prerender)  prerendered as static HTML with dynamic server-streamed content
```

Loading `/notes` renders all three notes. Verified in headless Chromium: **0 console
errors**, and **zero occurrences of the key** in the delivered HTML.

## Which access do you actually want?

The example above is the **administrative** one. It is not the default you should reach
for, and the difference matters:

| | Administrative | End-user |
| --- | --- | --- |
| Key | `master_key` | public `javascript_key` |
| Identity | none — it is not acting as anybody | an app-user session |
| Sees | **every record in the app**, bypassing the record ACL | only what that user's ACL grants |
| Belongs in | a Server Component, a route handler, a cron job | a Client Component, or a Server Component acting for a signed-in user |
| Use it for | an internal admin view, an export, a migration | anything a visitor sees |

**Prefer the end-user path.** Sign the user in and pass their session, exactly as on the
[React](./react) page — a public key plus `withSession(...)`. That way the backend
enforces who may read what, instead of your page deciding.

Reach for the master key only when the page genuinely must see records regardless of
owner, and keep it on the server.

::: danger A master key in client code is a full compromise
It bypasses the record ACL and carries write access to every record in the app. Anything
prefixed `NEXT_PUBLIC_` is inlined into the browser bundle — never give a secret key that
prefix, never pass one as a prop, and never return one from a Server Component. In the
build verified here the key is read from `process.env` at request time and appears in no
build output and no delivered HTML.
:::

## Client Components

A Client Component is browser code. Give it a **public** key and a session, exactly
as on the [React](./react) page. The server/client split is the whole point: secret
key on the server, public key plus session in the browser.

## What was not verified

Edge runtime, middleware and static export were not exercised. The SDK needs
`fetch` and nothing else, so Edge is plausible — but plausible is not tested.

## Troubleshooting

See [Troubleshooting](../guide/troubleshooting).
