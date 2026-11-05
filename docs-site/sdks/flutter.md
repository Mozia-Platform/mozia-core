# Flutter SDK

`mozia_flutter` — a pure Dart package (no Flutter dependency), Dart `>=3.3.0`.

::: warning Not on pub.dev
`flutter pub add mozia_flutter` will not resolve. The package is **not published**.
:::

## Verified

- **27 unit/serialization tests** pass on Dart **3.12.0** and Dart **3.4.4** (near the
  declared floor); `dart analyze` clean on both.
- **Live HTTP against Core**: signup with `name`, typed login failure, default-deny,
  records CRUD ending in `404`, typed JSON equality, pagination decoding, `401`, `404`,
  file upload.
- Consumer project compiles against an isolated artifact; `pub publish --dry-run` reports
  0 warnings.

Not verified: device or simulator execution; realtime delivery.

## Usage (unpublished draft)

```dart
import 'package:mozia_flutter/mozia_flutter.dart';

final mozia = Mozia(
  config: const MoziaConfig(
    serverURL: 'https://your-mozia-server.com',
    appKey: 'your-public-app-key',
  ),
);

final auth = await mozia.auth.login(
  1,
  const LoginParams(email: 'user@example.com', password: 'secret'),
);

final client = mozia.withSession(auth.data.sessionToken);
final records = await client.records.query(1, 1, const QueryParams(limit: 10));
```

## Known limitations

- Not published; its `pubspec` URLs currently point at a repository that does not resolve.
- **Realtime differs from the REST contract.** `livequery.subscribe` dials a WebSocket
  from the `reverb*` configuration and does not receive Core's `503`; a setup failure
  arrives as a transport exception.
- No device verification.
