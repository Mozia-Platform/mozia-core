# Frameworks

Mozia's JavaScript SDK is a thin `fetch` wrapper with no framework bindings, so it
works anywhere `fetch` does. These pages are the versions that were actually built
and run against a live Mozia Core, not a list of frameworks we expect to work.

## What was verified

Each row below was installed from a locally packed `@mozia/js` 0.3.0 tarball (the
version now on npm) into a clean project, type-checked, built for production, and — for the browser targets — loaded
in headless Chromium and checked for rendered rows and console errors.

| Target | Install | Types | Prod build | Live data | Console errors |
|---|---|---|---|---|---|
| [Node ESM](./javascript) | pass | n/a | n/a | pass | n/a |
| [React + Vite](./react) | pass | pass | pass | pass (browser) | 0 |
| [Next.js App Router](./nextjs) | pass | pass | pass | pass (server-rendered) | 0 |
| [Vue 3 + Vite](./vue) | pass | pass | pass | pass (browser) | 0 |

Versions used: Node 24.12.0, React 19 with Vite 7, Next.js 16.4.5, Vue 3.5.44.
Other versions are untested rather than unsupported.

## What this does not tell you

- **No bundler plugin, framework adapter or official binding exists.** You construct
  a client and call it; there is nothing to configure.
- **React Native is not in this table.** It has its own constraints and its own
  [page](../sdks/react-native).
- **Realtime was not exercised in any fixture.** The test deployment had no
  broadcaster, so `realtime/subscribe` answers `503 REALTIME_UNAVAILABLE`. See
  [Realtime](../guide/realtime).

## The two things that catch people

**1. A public key is not a login.** Records created by an app user are owner-scoped,
so a client holding only a `javascript_key` reads them as an **empty list** — HTTP
200, zero rows, no error. This is the single most common "why is my list empty?".

Measured against the same three records on a live server:

| Principal | Rows returned |
|---|---|
| `javascript_key` (public) | 0 |
| `rest_api_key` (secret) | 0 |
| `master_key` | 3 |
| App-user session (the creator) | 3 |

**2. Secret keys belong on a server.** `rest_api_key`, `master_key`, `webhook_key`
and `file_key` carry broad access and must never be bundled into client code. The
browser fixtures use a public key; the Next.js fixture keeps its key server-side.

## Package shape

`@mozia/js` is **ESM-only**. There is no CommonJS build, so `require('@mozia/js')`
will not work — use `import`, or a dynamic `await import()` from CommonJS.

`pusher-js` is a dependency but is loaded through a **dynamic import** inside the
live-query code. It was confirmed absent from the initial page load of both browser
fixtures, so it costs nothing until you subscribe.
