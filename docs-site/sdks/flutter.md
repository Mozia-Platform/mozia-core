# Flutter

The Dart client for Mozia: auth, records, files and live queries.

::: warning Not installable yet
`mozia_flutter` is **not on pub.dev** — `flutter pub add mozia_flutter` will not work.
The source exists and its tests pass in CI, and the examples below are checked against
it with `dart analyze`, but there is no release to install. See
[packaging status](#packaging-status) for the detail.
:::

**Requires Dart `>=3.3.0 <4.0.0`.**

## Install

Once a version is published to pub.dev (none is today; the source is 0.2.0):

```yaml
dependencies:
  mozia_flutter: ^<published version>
```

Do not treat the private Git repository as an installation channel.

## Initialize

```dart
import 'package:mozia_flutter/mozia_flutter.dart';

final mozia = Mozia(
  config: const MoziaConfig(
    serverURL: 'https://your-mozia-server.example',
    appKey: 'mz_js_your_public_key',
  ),
);
```

`MoziaConfig` also accepts `reverbKey`, `reverbHost`, `reverbPort` and
`reverbSecure` for realtime. Set all four to your deployment's Reverb values; do not
rely on defaults.

## Authenticate

`SignupParams` requires **`name`** alongside the credentials — the server rejects a
signup without it.

```dart
final signed = await mozia.auth.signup(
  appId,
  const SignupParams(
    name: 'Ada Lovelace',
    email: 'ada@example.test',
    password: 'correct horse battery staple',
    passwordConfirmation: 'correct horse battery staple',
  ),
);

final client = mozia.withSession(signed.data.sessionToken);
```

Use `mozia.auth.login(appId, LoginParams(...))` for an existing account.

## Create and read records

```dart
await client.records.create(appId, collectionId, {
  'title': 'From Flutter',
  'done': false,
  'priority': 2,
});

final page = await client.records.query(
  appId,
  collectionId,
  const QueryParams(where: {'done': false}, order: '-priority'),
);

for (final record in page.data) {
  print(record.data['title']);
}
```

A **public key alone returns an empty list** for owner-scoped records. Sign in first.

## Handle errors

```dart
try {
  await client.records.create(appId, collectionId, {'body': 'no title'});
} on MoziaError catch (e) {
  print('${e.status} ${e.code}: ${e.message}');
}
```

Live query failures arrive **once**, through the stream — the `ready` future is
handled internally so a connection failure does not also escape to the Dart zone as
an unhandled error.

## Push and functions

Not available to a client app. Core 1.0 serves them only to a server key, and the SDK
must never hold one. In the 0.2.0 candidate, `push` and `functions` are deprecated and
fail **locally, without a request**, with `MoziaError` code `CLIENT_UNSUPPORTED` and no
HTTP status.

## Known limitations

- **Realtime (Beta) requires a Reverb-compatible broadcaster.** The Flutter client
  opens the socket **before** it registers the subscription with Core. So when no
  transport is running, the failure is a transport error — in the 0.2.0 candidate a
  `MoziaError` with status 0 and code `REALTIME_TRANSPORT_UNAVAILABLE` — not Core's
  `503 REALTIME_UNAVAILABLE`; the `503` is only seen when a socket connects but Core
  itself has no transport configured. Missing Reverb settings fail locally with
  `REALTIME_NOT_CONFIGURED`. See
  [Realtime](../guide/realtime#what-happens-without-a-transport).
- Live verification against Core 1.0.0 on PostgreSQL 16, and any device run:
  **pending — MOZIA-SDK-REMEDIATION-01**.
- The package is not installable — see below.

## Packaging status

These are release blockers, not usage problems. They do not affect the code above.

| | |
|---|---|
| pub.dev | not published — `pub.dev/api/packages/mozia_flutter` returns 404 |
| Declared version | 0.1.0 on `main`; the candidate is 0.2.0 |
| Licence | Apache-2.0. `main` has **no LICENSE file**, and pub.dev derives the licence from that file, so a publish from `main` today would carry none. The 0.2.0 candidate carries the Apache-2.0 LICENSE. |
| Metadata URLs | `homepage`, `repository` and `issue_tracker` on `main` point at a repository that does not exist; the candidate points them at `Mozia-Platform/mozia-flutter` |

## Full API

See the [API reference](../api/). The Dart surface mirrors it: `auth`, `records`,
`files`, `livequery`. `push` and `functions` remain only for source compatibility and
fail locally with `CLIENT_UNSUPPORTED` (see [Push and functions](#push-and-functions)).
