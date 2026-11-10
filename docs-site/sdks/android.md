# Android and Kotlin

## Status

**No published artifact.** The library is not on Maven Central or any other
repository, and the Gradle build declares **no `group` and no `version`**, so it
cannot be published as it stands. The source compiles, lints and its unit tests
pass in CI.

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

## Known limitations

- **No published artifact, no `group`, no `version`.**
- Verified on an **emulator** only. **Physical-device behaviour is not verified.**
  An emulator reaches a host machine's server at `10.0.2.2`, not `localhost`.
- Realtime needs a broadcaster; without one, subscribe fails with
  `REALTIME_UNAVAILABLE`.
- Paginated responses decode into their element type — a fix for a generic-erasure
  bug that previously produced `LinkedTreeMap` and crashed consumers. Make sure you
  are past that change before relying on typed iteration.

## Full API

See the [API reference](../api/). `Mozia` exposes `auth`, `records`, `files`,
`push`, `functions` and `livequery`. Core 1.0 refuses `push` and `functions` (`501`/`503`).
