# Android SDK

Kotlin library, namespace `io.mozia.sdk`. `minSdk` 24, `compileSdk` 34, JVM target 17.

::: warning No Maven distribution
There is **nothing published under `io.mozia`**, and the module declares no `group`,
`version` or publishing configuration. A Gradle coordinate cannot resolve it today.
:::

## Verified

- **8 JVM unit tests** pass (request contracts, and paginated decoding).
- **Runs on an Android emulator**: 9 tests executed on **Pixel_9_Pro_XL_2, API 36**,
  issuing real HTTP against a live Core — client init, signup with `name`, typed login
  failure, invalid key `401`, records CRUD ending in `404`, typed JSON equality,
  pagination decoding, a refused missing collection.

Not verified: physical device, realtime, file APIs.

## A defect found on the emulator, now fixed

Paginated responses deserialized with an erased generic, so `data` came back full of
Gson's `LinkedTreeMap`. Parsing succeeded and the `ClassCastException` landed at the
caller's first element access — **any app iterating a query result crashed**. It was
invisible to tests that only checked `data.size`.

Fixed, and pinned by a regression test that runs without an emulator.

## Usage (unpublished draft)

```kotlin
import io.mozia.sdk.Mozia
import io.mozia.sdk.MoziaConfig
import io.mozia.sdk.QueryParams

val mozia = Mozia(
    MoziaConfig(
        serverURL = "https://your-mozia-server.com",
        appKey = "your-public-app-key",
    )
)

val page = mozia.records.query(appId = 1, collectionId = 1, params = QueryParams(limit = 10))
```

Suspending functions — call them from a coroutine. Errors are raised as `MoziaError`
carrying `status`, `code` and `errors`.

## Emulator networking

Inside an emulator, `localhost` is the emulator. Reach a Core running on your machine at
**`10.0.2.2`**. Plain HTTP additionally needs `usesCleartextTraffic` in a development
build.
