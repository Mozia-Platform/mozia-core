# SDK status

::: warning Read the version column before installing
Two SDKs **are** on npm, but only at versions **older** than the source documented here.
The other four have never been published at all. The REST API works today with any HTTP
client — see the [API reference](/api/).
:::

## Availability

| SDK | Source version | On its registry | Installable now |
| --- | --- | --- | --- |
| [JavaScript](/sdks/javascript) | 0.3.0 | **npm: 0.1.0, 0.2.0** — 0.3.0 is not | ⚠️ older version only |
| [CLI](/sdks/cli) | 0.2.0 | **npm: 0.1.0** — 0.2.0 is not | ⚠️ older version only |
| [React Native](/sdks/react-native) | 0.2.0 | never published | ❌ |
| [Flutter](/sdks/flutter) | 0.2.0 | never published to pub.dev | ❌ |
| [iOS](/sdks/ios) | — | no release tag, so SPM cannot resolve a version | ❌ |
| [Android](/sdks/android) | — | nothing published under `io.mozia` | ❌ |

`npm install @mozia/js` and `npm install -g mozia-cli` **do** work — they install the
older published versions, not the source this documentation describes. The other four
cannot be installed by any command.

## Verification

"Tests pass" is not the same as "ready". These are separated deliberately.

| SDK | Unit / serialization | Live HTTP vs Core | Device / runtime |
| --- | --- | --- | --- |
| JavaScript | ✅ | ✅ | browser runtime not verified |
| React Native | ❌ none | ❌ | Metro + Hermes build only |
| Flutter | ✅ | ✅ | no device run |
| iOS | ✅ | ✅ | ✅ **simulator** |
| Android | ✅ | ✅ | ✅ **emulator** |
| CLI | ❌ none | ✅ | n/a |

Live HTTP results were obtained against **PostgreSQL 18.3**, which is **not** the
certified engine. They demonstrate transport and decoding, not engine certification.

No SDK is marked stable. Passing unit tests was not treated as sufficient for that.

## Using Mozia today

Call the REST API directly. Every example in this documentation uses `curl`, and the
[API reference](/api/) lists the endpoints that exist.
