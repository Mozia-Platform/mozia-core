# React Native SDK

`@mozia/react-native` — provider and hooks over the JavaScript SDK.

::: danger Not installable, and not verified
This package is **not published**, and it requires `@mozia/js@^0.3.0`, which is **also
not published**. `npm install @mozia/react-native` fails. It has **no runtime
verification at all** — no unit tests, no live HTTP.
:::

## What has been verified

Only that it **builds**:

- Metro bundling for **android** and **ios** from a clean consumer fixture.
- **Hermes** bytecode compilation of the resulting bundle.
- Consumer TypeScript against the real artifacts.

No device or simulator execution. No functional testing.

## A required peer dependency

`@mozia/js` depends on `pusher-js`, which Metro resolves to its React Native build — and
that build imports `@react-native-community/netinfo`. Without it:

```
error Unable to resolve module @react-native-community/netinfo
```

It is a native module, so it must be installed in the app:

```bash
npm install @react-native-community/netinfo
```

## Usage (unpublished draft)

```tsx
import { MoziaProvider, useMozia } from '@mozia/react-native';

function App() {
  return (
    <MoziaProvider config={{ serverURL: 'https://your-mozia-server.com', appKey: 'key' }}>
      <MyScreen />
    </MoziaProvider>
  );
}

function MyScreen() {
  // useMozia() returns the client itself, not an object wrapping it.
  const mozia = useMozia();
  return null;
}
```

`useLiveQuery` and `useLiveQueryState` are also exported. `useLiveQueryState` returns
`{ records, error, status }`, so a failure renders as a failure rather than an empty list.
