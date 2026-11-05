---
layout: home
hero:
  name: Mozia
  text: A backend you host yourself
  tagline: Apps, collections, typed records, app users, API keys, file storage and a dashboard — on PHP 8.4, Laravel 12 and PostgreSQL.
  actions:
    - theme: brand
      text: Quick Start
      link: /guide/quick-start
    - theme: alt
      text: API reference
      link: /api/
    - theme: alt
      text: SDK status
      link: /sdks/
features:
  - title: Collections and typed records
    details: Define fields with types. Queries respect them — a boolean never matches the string that spells it, and a stored JSON null is distinguishable from a missing field.
    link: /guide/data
  - title: Authentication that separates concerns
    details: Dashboard users run the platform. App users belong to your application. API keys are scoped by type, and public keys can never write.
    link: /guide/authentication
  - title: Closed by default
    details: A new collection grants nothing. App users and public keys each get their own permissions, and neither is granted until you grant it.
    link: /guide/concepts
  - title: File storage
    details: Upload and download through the API, on local disk or any S3-compatible backend.
    link: /guide/files
  - title: Self-hosted, no hosted tier required
    details: Core runs standalone. It requires no private package and no external service beyond a database.
    link: /guide/deployment
  - title: Honest about its limits
    details: What is verified, what is not, and which database engine is actually certified — stated on the page rather than implied.
    link: /guide/compatibility
---

## What Mozia is

A backend you run on your own infrastructure. You create an **app**, define **collections**
with typed fields, and read and write **records** over a REST API. Your application's end
users are **app users**, authenticated separately from the people who administer the
platform. Access is controlled per collection, for app users and public keys
independently.

There is a web dashboard for creating apps, collections and API keys, and a REST API for
everything your application does at runtime.

## What this documentation covers

Everything here describes **self-hosted Mozia Core**. Hosted and commercial functionality
is a separate, private product and is not documented here.

Start with the [Quick Start](/guide/quick-start) — it goes from a fresh checkout to a
successful authenticated API request. If you would rather read the contracts first, the
[API reference](/api/) lists the endpoints that actually exist.

::: warning Current status
Mozia has not had a public release. The SDKs are **not published** to their registries
yet — see [SDK status](/sdks/) for exactly what is and is not available. The REST API is
usable today with any HTTP client.
:::
