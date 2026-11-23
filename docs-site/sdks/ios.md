# iOS and Swift

## Status

**No released version.** The candidate source is **0.2.0**, but the repository
carries **zero git tags**, and Swift Package Manager resolves by tag — so there is no
version for `.package(url:from:)` to find. The source builds and its unit tests pass;
distribution does not exist yet.

## Runtime and platform

| | |
|---|---|
| Swift tools | 5.9 |
| iOS | 15 or newer |
| macOS | 12 or newer |
| Dependencies | **none** — Foundation only |

The API is `async`/`await` throughout.

## Install

Once the repository is public and a version is tagged:

```swift
.package(url: "https://github.com/Mozia-Platform/mozia-ios", from: "<tagged version>")
```

The repository is not public and has no tag today, so this will fail to resolve.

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

## Realtime (Beta)

A Pusher-protocol socket client for live queries is **implemented in the 0.2.0
candidate, not yet released**. It registers the subscription with Core, connects to
your Reverb server and authorises the private channel Core returns. Pass the Reverb
app key, host, port and TLS flag of your deployment explicitly. A deployment without a
transport refuses the subscription with `503 REALTIME_UNAVAILABLE`. See
[Realtime](../guide/realtime) for the delivery guarantees.

## Push and functions

Not available to a client app. Core 1.0 serves them only to a server key, and the SDK
must never hold one. In the 0.2.0 candidate, `push` and `functions` are deprecated and
fail **locally, without a request**, with `MoziaError` code `CLIENT_UNSUPPORTED` and no
HTTP status.

## Known limitations

- **No tags, so no SwiftPM installation.**
- Live verification against Core 1.0.0 on PostgreSQL 16, and simulator verification of
  the 0.2.0 candidate: **pending — MOZIA-SDK-REMEDIATION-01**. Earlier simulator runs
  used a pre-1.0 Core on PostgreSQL 18 and are not counted. **Physical-device behaviour
  is not verified**, nor is background execution.
- No Objective-C bridging header; this is a Swift-only package.

## Full API

See the [API reference](../api/). `Mozia` exposes `auth`, `records`, `files` and
live queries. `push` and `functions` remain only for source compatibility and fail
locally with `CLIENT_UNSUPPORTED` (see [Push and functions](#push-and-functions)).
