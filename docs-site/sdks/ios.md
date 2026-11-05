# iOS SDK

Swift package `Mozia`. iOS 15+, macOS 12+, Swift tools 5.9.

::: warning No release tag
Swift Package Manager resolves versions from **Git tags**, and this repository has none.
There is no version to pin, so it cannot be added as a dependency yet.
:::

## Verified

- **13 unit tests** (request encoding) pass; the package compiles under Swift 6.2.
- **Runs on an iOS simulator**: 9 tests executed on **iPhone 17 Pro / iOS 26.0**, issuing
  real HTTP from inside the simulator against a live Core — client init, signup with
  `name`, typed login failure, invalid key `401`, records CRUD ending in `404`, typed JSON
  equality, pagination decoding, a refused missing collection.

Not verified: physical device, realtime, file APIs.

## Usage (unpublished draft)

```swift
import Mozia

let mozia = Mozia(config: MoziaConfig(
    serverURL: "https://your-mozia-server.com",
    appKey: "your-public-app-key"
))

let auth = try await mozia.auth.signup(
    appId: .int(1),
    params: SignupParams(
        name: "Ada Lovelace",
        email: "user@example.com",
        password: "secret",
        passwordConfirmation: "secret"
    )
)
```

## Reading record fields

Record payloads decode as `[String: AnyCodable]`, so values are behind `.value`:

```swift
let title = record.data["title"]?.value as? String
```

A plain `record.data["title"] as? String` is always `nil`. This differs from the other
SDKs, which return native values.
