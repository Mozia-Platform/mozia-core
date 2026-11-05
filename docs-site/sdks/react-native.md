# React Native

## Status

**Not installable from a registry.** `@mozia/react-native` has never been published
to npm, and it requires `@mozia/js@>=0.3.0`, which has not been published either —
the newest published JS SDK is `0.2.0`. Both have to ship before `npm install`
works. Source exists and compiles; distribution does not.

## Runtime and platform

| | |
|---|---|
| React | 18 or newer |
| React Native | 0.72 or newer |
| Peer dependency | `@react-native-community/netinfo` >= 9.0.0 |

`netinfo` is a **native module**, not optional. `pusher-js` resolves its React
Native build through it, so without it the bundle fails to resolve. It needs a
rebuild of the native app after installation — a Metro restart is not enough.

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

- **Unpublished.** Blocked on `@mozia/js@0.3.0` reaching npm.
- **Compilation is not execution.** Metro bundling and Hermes compilation have been
  exercised; **behaviour on a physical device has not been verified**. Treat device
  support as untested.
- **Realtime needs a broadcaster.** Without one, `realtime/subscribe` answers
  `503 REALTIME_UNAVAILABLE` and `useLiveQueryState` surfaces that through `error`.
- The package ships `src` only — your bundler compiles it.

## Full API

The client is `@mozia/js`, so [the JavaScript guide](../frameworks/javascript) and
the [API reference](../api/) both apply. This package adds only `MoziaProvider`,
`useMozia`, `useLiveQuery` and `useLiveQueryState`.
