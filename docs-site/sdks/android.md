# Android and Kotlin

## Status

**No published artifact.** The candidate source is **0.2.0**. The library is not on
Maven Central or any other repository. The Maven coordinates (`io.mozia` /
`mozia-android`) are **provisional** until the owner decides the group. The source
compiles, lints and its unit tests pass.

## Runtime and platform

| | |
|---|---|
| `minSdk` | 24 |
| `compileSdk` | 34 |
| JVM target | 17 |
| HTTP | OkHttp |
| JSON | Gson |

The API is built on Kotlin coroutines — every call is a `suspend` function.

## Install

Once an artifact is published:

```kotlin
dependencies {
    implementation("io.mozia:mozia-android:<published version>")
}
```

No artifact exists under `io.mozia` today, so this will not resolve. Do not substitute a Git dependency on the private
repository.

## Initialize

```kotlin
import io.mozia.sdk.Mozia
import io.mozia.sdk.MoziaConfig

val mozia = Mozia(
    MoziaConfig(
        serverURL = "https://your-mozia-server.example",
        appKey = "mz_js_your_public_key",
    )
)
```

Never ship a `rest_api_key` or `master_key` in an APK — it can be read out of the
shipped binary and carries write access to every record in the app.

## Authenticate

```kotlin
val auth = mozia.auth.login(
    appId,
    LoginParams(email = "ada@example.test", password = "correct horse battery staple"),
)

val client = mozia.withSession(auth.data.sessionToken)
```

`SignupParams` requires `name`, `email`, `password` and `passwordConfirmation`
(sent as `password_confirmation`).

## Create and read records

```kotlin
client.records.create(
    appId, collectionId,
    mapOf("title" to "From Android", "done" to false, "priority" to 2),
)

val page = client.records.query(
    appId, collectionId,
    QueryParams(where = mapOf("done" to false), order = "-priority"),
)

page.data.forEach { println(it.data["title"]) }
```

Call these from a coroutine scope — `lifecycleScope` or `viewModelScope`, not the
main thread directly.

A **public key alone returns an empty list** for owner-scoped records.

## Handle errors

```kotlin
try {
    client.records.create(appId, collectionId, mapOf("body" to "no title"))
} catch (e: MoziaError) {
    Log.w("Mozia", "${e.status} ${e.code}: ${e.message}")
}
```

`MoziaError` is an `Exception` carrying `status`, optional `code` and optional field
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

- **No published artifact**; the Maven group is a pending owner decision.
- Live verification against Core 1.0.0 on PostgreSQL 16, and emulator verification of
  the 0.2.0 candidate: **pending — MOZIA-SDK-REMEDIATION-01**. Earlier emulator runs
  used a pre-1.0 Core on PostgreSQL 18 and are not counted. **Physical-device
  behaviour is not verified.** An emulator reaches a host machine's server at
  `10.0.2.2`, not `localhost`.
- Paginated responses decode into their element type — a fix for a generic-erasure
  bug that previously produced `LinkedTreeMap` and crashed consumers. Make sure you
  are past that change before relying on typed iteration.

## Full API

See the [API reference](../api/). `Mozia` exposes `auth`, `records`, `files` and
`livequery`. `push` and `functions` remain only for source compatibility and fail
locally with `CLIENT_UNSUPPORTED` (see [Push and functions](#push-and-functions)).
