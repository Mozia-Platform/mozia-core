# React Native

`@mozia/js` plus a provider and two hooks: `MoziaProvider`, `useMozia`,
`useLiveQuery` and `useLiveQueryState`.

::: warning Not installable yet
`@mozia/react-native` has never been published to npm, and it needs
`@mozia/js@>=0.3.0`, which is also unpublished — npm latest is `0.2.0`. **Both** have
to ship before `npm install` works. The source compiles and the examples below are
type-checked against it. See [packaging status](#packaging-status).
:::

**Requires React 18+, React Native 0.72+, and the `@react-native-community/netinfo`
native module.**

`netinfo` is not optional: `pusher-js` resolves its React Native build through it, so
without it the bundle fails to resolve. Being a native module, it needs a rebuild of the
app after installation — a Metro restart is not enough.

## Install

Once both packages are published:

```bash
npm install @mozia/react-native @mozia/js @react-native-community/netinfo
cd ios && pod install && cd ..   # iOS only
```

## Initialize

Wrap the tree once. `MoziaProvider` builds the client and shares it.

```tsx
import { MoziaProvider } from '@mozia/react-native';

export default function App() {
  return (
    <MoziaProvider
      config={{
        serverURL: 'https://your-mozia-server.example',
        appKey: 'mz_js_your_public_key',
      }}
    >
      <Notes />
    </MoziaProvider>
  );
}
```

`useMozia()` returns the `Mozia` client **directly** — not an object wrapping it:

```tsx
const mozia = useMozia();        // correct
const { mozia } = useMozia();    // wrong: this is not the shape
```

## Authenticate

```tsx
import { useMozia } from '@mozia/react-native';

const mozia = useMozia();

const { data } = await mozia.auth.login(APP_ID, {
  email: 'ada@example.test',
  password: 'correct horse battery staple',
});
const client = mozia.withSession(data.session_token);
```

`signup` takes `name`, `email`, `password` and `passwordConfirmation`.

## Create and read records

```tsx
await client.records.create(APP_ID, NOTES, { title: 'From React Native', done: false });

const res = await client.records.query(APP_ID, NOTES, {
  where: { done: false },
  order: '-priority',
});
```

A **public key alone returns an empty list** for records created by an app user,
because those are owner-scoped. Sign in before you read.

## Handle errors

```tsx
import { MoziaError } from '@mozia/react-native';

try {
  await client.records.create(APP_ID, NOTES, { body: 'no title' });
} catch (e) {
  if (e instanceof MoziaError) console.warn(e.status, e.code, e.message);
  else throw e;
}
```

Live query reports failures through state rather than throwing:

```tsx
const { records, error, status } = useLiveQueryState(APP_ID, 'notes', {
  where: { done: false },
  onError: (e) => console.warn('subscription lost', e),
});
```

## Known limitations

- **Compilation is not execution.** Metro bundling and Hermes compilation have been
  exercised; **behaviour on a physical device has not been verified**. Treat device
  support as untested.
- **Realtime needs a broadcaster.** Without one, `realtime/subscribe` answers
  `503 REALTIME_UNAVAILABLE` and `useLiveQueryState` surfaces that through `error`.
- **Push and functions** come from `@mozia/js` and fail locally with
  `CLIENT_UNSUPPORTED` — Core 1.0 serves them only to a server key, which an app must
  never hold.
- Live verification against Core 1.0.0 on PostgreSQL 16: **pending —
  MOZIA-SDK-REMEDIATION-01**.
- The package is not installable — see below.

## Packaging status

Release blockers, not usage problems. They do not affect the code above.

| | |
|---|---|
| npm | `@mozia/react-native` never published |
| Dependency | requires `@mozia/js@>=0.3.0`; npm latest is `0.2.0`, so **JS must ship first** |
| Contents | ships `src` only — your bundler compiles it |

## Full API

The client is `@mozia/js`, so [the JavaScript guide](../frameworks/javascript) and
the [API reference](../api/) both apply. This package adds only `MoziaProvider`,
`useMozia`, `useLiveQuery` and `useLiveQueryState`.
