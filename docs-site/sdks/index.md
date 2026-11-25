# SDK status

::: warning Read the version column before installing
`@mozia/js` **0.3.0** and `@mozia/react-native` **0.2.0** are on npm, at the versions
documented here. The CLI is on npm only at an **older** version, and Flutter, iOS and
Android are not published yet. The REST API works today with any HTTP client — see the
[API reference](/api/).
:::

## Availability

| SDK | Source version (candidate) | On its registry | Installable now |
| --- | --- | --- | --- |
| [JavaScript](/sdks/javascript) | 0.3.0 | **npm: 0.3.0** (`latest`) | ✅ `npm install @mozia/js` |
| [CLI](/sdks/cli) | 0.2.0 | **npm: 0.1.0** — 0.2.0 is not | ⚠️ older version only |
| [React Native](/sdks/react-native) | 0.2.0 | **npm: 0.2.0** (`latest`) | ✅ `npm install @mozia/react-native` |
| [Flutter](/sdks/flutter) | 0.2.0 | never published to pub.dev | ❌ |
| [iOS](/sdks/ios) | 0.2.0 | no release tag, so SPM cannot resolve a version | ❌ |
| [Android](/sdks/android) | 0.2.0 | nothing published under `io.mozia` | ❌ |

`npm install @mozia/js` and `npm install @mozia/react-native` install the versions this
documentation describes. `npm install -g mozia-cli` works but installs the older 0.1.0,
not the 0.2.0 source described here. Flutter, iOS and Android cannot be installed from a
registry yet. No SDK is versioned 1.0.

Checked against the registries on 2026-11-25: npm lists `@mozia/js` 0.1.0, 0.2.0 and
0.3.0 (`latest` 0.3.0), `@mozia/react-native` 0.2.0 (`latest`; the registry also lists a
`0.0.0-stage` placeholder created by npm's staged publishing) and `mozia-cli` 0.1.0;
pub.dev `mozia_flutter` and Maven `io.mozia` return not found; the iOS repository has no
tags.

## Core 1.0 support

**No SDK is part of the Core 1.0 support contract.** Each SDK gets its own release gate:
a published, installable package whose examples run against a released Core. Until then,
the REST API is the supported interface.

### Push, functions and installations

Core 1.0 serves push, cloud functions, hooks and device installations **only** to a
caller holding a server key (`X-Mozia-Api-Key`) or a dashboard session — never to an
app key. Even then, `push/send` answers `501 PUSH_UNAVAILABLE` and creating, activating
or invoking a function answers `503 CLOUD_CODE_DISABLED`
([Supported features](/guide/features)).

A client app must never hold a server key, so the client SDKs (JavaScript, React
Native, Flutter, iOS, Android) do not offer these features. In the 0.3.0 / 0.2.0
candidates their `push` and `functions` methods are kept for source compatibility,
are marked deprecated, and **fail locally without sending a request**, with the SDK's
error type, code `CLIENT_UNSUPPORTED` and no HTTP status. The CLI is a developer tool
that runs with server credentials; it reports Core's `501`/`503` as they are.

### Realtime per SDK

Realtime is **Beta** ([Realtime](/guide/realtime)). Every SDK registers the
subscription with Core, then joins the private channel Core returns over a
Pusher-protocol socket (Reverb). Pass the transport settings explicitly — the Reverb
app key, host, port and TLS flag of your deployment; there is no safe default.

| SDK | Live queries |
| --- | --- |
| JavaScript | socket client (`pusher-js`); without a transport, subscribe fails with `503 REALTIME_UNAVAILABLE` |
| React Native | the JavaScript client; failures surface through `useLiveQueryState().error` |
| Flutter | own Pusher-protocol socket client; see the [Flutter page](/sdks/flutter#known-limitations) for how a missing transport surfaces |
| iOS | socket client **implemented in the 0.2.0 candidate, not yet released** |
| Android | socket client **implemented in the 0.2.0 candidate, not yet released** |
| CLI | none |

## Verification

"Tests pass" is not the same as "ready". These are separated deliberately.

| SDK | Unit / contract tests | Live HTTP vs Core 1.0.0 on PostgreSQL 16 | Device / runtime |
| --- | --- | --- | --- |
| JavaScript | ✅ | pending — MOZIA-SDK-REMEDIATION-01 | browser runtime not verified |
| React Native | type-level contract check only | pending — MOZIA-SDK-REMEDIATION-01 | Metro + Hermes build only |
| Flutter | ✅ | pending — MOZIA-SDK-REMEDIATION-01 | pending — MOZIA-SDK-REMEDIATION-01 |
| iOS | ✅ | pending — MOZIA-SDK-REMEDIATION-01 | pending — MOZIA-SDK-REMEDIATION-01 |
| Android | ✅ | pending — MOZIA-SDK-REMEDIATION-01 | pending — MOZIA-SDK-REMEDIATION-01 |
| CLI | ✅ 89 tests | pending — MOZIA-SDK-REMEDIATION-01 | n/a |

Earlier live, simulator and emulator runs were made against a pre-1.0 Core on
PostgreSQL 18.3. They showed transport and decoding at the time, but they are not
evidence for Core 1.0.0 on PostgreSQL 16 and are not counted here.

No SDK is marked stable. Passing unit tests was not treated as sufficient for that.

## Using Mozia today

Call the REST API directly. Every example in this documentation uses `curl`, and the
[API reference](/api/) lists the endpoints that exist.
