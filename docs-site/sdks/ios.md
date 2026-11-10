# iOS and Swift

## Status

**No released version.** The repository carries **zero git tags**, and Swift Package
Manager resolves by tag — so there is no version for `.package(url:from:)` to find.
The source builds and its unit tests pass; distribution does not exist yet.

## Runtime and platform

| | |
|---|---|
| Swift tools | 5.9 |
| iOS | 15 or newer |
| macOS | 12 or newer |
| Dependencies | **none** — Foundation only |

The API is `async`/`await` throughout.

## Install

Once a version is tagged:

```swift
.package(url: "https://github.com/Mozia-Platform/mozia-ios", from: "<tagged version>")
```

No tag exists today, so this will fail to resolve. Do not point SwiftPM at
a branch of a private repository as a substitute.

## Initialize

```swift
import Mozia

let mozia = Mozia(config: MoziaConfig(
    serverURL: "https://your-mozia-server.example",
    appKey: "mz_js_your_public_key"
))
```

Never ship a `rest_api_key` or `master_key` in an app binary — it can be read
straight out of the bundle.

## Authenticate

```swift
let auth = try await mozia.auth.login(
    appId: appId,
    params: LoginParams(email: "ada@example.test", password: "correct horse battery staple")
)

let client = mozia.withSession(auth.data.sessionToken)
```

`SignupParams` requires `name`, `email`, `password` and `passwordConfirmation`.

## Create and read records

```swift
_ = try await client.records.create(
    appId: appId,
    collectionId: collectionId,
    data: ["title": "From iOS", "done": false, "priority": 2]
)

let page = try await client.records.query(
    appId: appId,
    collectionId: collectionId,
    params: QueryParams(where: ["done": false], order: "-priority")
)

for record in page.data {
    print(record.data["title"] ?? "")
}
```

`record.data` is `[String: AnyCodable]`, so unwrap through the `AnyCodable` value
rather than casting straight to `String`.

A **public key alone returns an empty list** for owner-scoped records.

## Handle errors

```swift
do {
    _ = try await client.records.create(appId: appId, collectionId: collectionId, data: ["body": "no title"])
} catch let error as MoziaError {
    print(error.status, error.code ?? "", error.message)
}
```

`MoziaError` carries `message`, `status`, optional `code` and optional field
`errors`.

## Known limitations

- **No tags, so no SwiftPM installation.**
- Verified in the **iOS Simulator** only. **Physical-device behaviour is not
  verified**, nor is background execution or push delivery.
- Realtime needs a broadcaster; without one, subscribe fails with
  `REALTIME_UNAVAILABLE`.
- No Objective-C bridging header; this is a Swift-only package.

## Full API

See the [API reference](../api/). `Mozia` exposes `auth`, `records`, `files`,
`push`, `functions`, plus `livequerySubscribe(appId:collection:query:callbacks:)`. Core 1.0 refuses `push` and `functions` (`501`/`503`).
