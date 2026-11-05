# SDK status

::: danger No SDK is installable today
Every Mozia SDK is **unpublished**. Install commands for them will not resolve. The REST
API works now with any HTTP client — see the [API reference](/api/).
:::

## Availability

| SDK | Source version | Published | Installable now |
| --- | --- | --- | --- |
| [JavaScript](/sdks/javascript) | 0.3.0 | npm has **0.2.0** only | ⚠️ older version only |
| [React Native](/sdks/react-native) | 0.2.0 | **not published** | ❌ |
| [Flutter](/sdks/flutter) | 0.2.0 | **not on pub.dev** | ❌ |
| [iOS](/sdks/ios) | — | **no release tag** | ❌ |
| [Android](/sdks/android) | — | **no Maven distribution** | ❌ |
| [CLI](/sdks/cli) | 0.2.0 | npm has **0.1.0** only | ⚠️ older version only |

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
