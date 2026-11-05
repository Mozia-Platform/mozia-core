# Flutter

## Status

**Not on pub.dev.** `pub.dev/api/packages/mozia_flutter` returns 404. The package
source exists and its tests pass in CI, but there is no published release, so
`flutter pub add mozia_flutter` does not work.

## Runtime and platform

| | |
|---|---|
| Dart SDK | `>=3.3.0 <4.0.0` |
| Declared version | 0.1.0 on `main`, 0.2.0 on the stabilization branch |
| License | **No LICENSE file on `main`.** pub.dev derives the licence from that file, so a publish from `main` today would carry none. |

## Install

There is no supported installation path yet. When the package is published:

```yaml
dependencies:
  mozia_flutter: ^1.0.0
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
`reverbSecure` for realtime.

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

## Known limitations

- **Unpublished**, and `main` has no LICENSE file.
- `homepage`, `repository` and `issue_tracker` in `pubspec.yaml` on `main` point at
  a repository that does not exist. A correction is in an open draft PR.
- **Realtime requires a Reverb-compatible broadcaster.** Without one, subscribe
  fails with `REALTIME_UNAVAILABLE`.
- Verification so far is unit and serialization tests. **No live end-to-end run
  against a Mozia Core has been recorded for this SDK**, and no physical-device run.

## Full API

See the [API reference](../api/). The Dart surface mirrors it: `auth`, `records`,
`files`, `push`, `functions`, `livequery`.
