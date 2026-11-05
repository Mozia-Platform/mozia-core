---
layout: home
title: Mozia — Your Backend. Your Database. Your Hosting.
titleTemplate: false
hero:
  name: Mozia
  text: Your Backend. Your Database. Your Hosting.
  tagline: Build freely. Deploy on your terms. An open-source, self-hosted Backend-as-a-Service — you own the backend, the database and the infrastructure it runs on.
  actions:
    - theme: brand
      text: Get Started
      link: /guide/quick-start
    - theme: alt
      text: Explore Documentation
      link: /guide/concepts
    - theme: alt
      text: API reference
      link: /api/
features:
  - title: Your backend
    details: Apps, collections, typed records, app users, API keys and file storage, behind a REST API you run. No proprietary hosted service is required, and none is assumed.
    link: /guide/concepts
  - title: Your database
    details: Mozia connects to a PostgreSQL 16 instance you control. Your data stays in your database, reachable with the tools you already use.
    link: /guide/compatibility
  - title: Your hosting
    details: Docker, a server, or your own infrastructure. The image is built from source and the application has no external dependency beyond its database.
    link: /guide/deployment
  - title: Typed, predictable queries
    details: Field types are enforced where it counts — a boolean never matches the string that spells it, and a stored JSON null stays distinguishable from a missing field.
    link: /guide/data
  - title: Closed by default
    details: A new collection grants nothing. App users and public keys are permitted separately, and neither is granted until you say so.
    link: /guide/concepts#acl-and-roles
  - title: Honest about its limits
    details: What is verified, what is not, and which database engine is actually certified — written on the page rather than implied.
    link: /guide/compatibility
---

## Build freely. Deploy on your terms.

Mozia is an open-source, self-hosted **Backend-as-a-Service**. You create an **app**,
define **collections** with typed fields, and read and write **records** over a REST API.
Your application's end users are **app users**, authenticated separately from the people
who administer the platform.

The point is control. The backend is yours to run, the database is yours to connect, and
the hosting is yours to choose.

## Start here

- **[Get Started](/guide/quick-start)** — from a clean machine to your first authenticated
  API request, in copy-paste steps.
- **[Explore Documentation](/guide/concepts)** — apps, collections, records, app users,
  permissions and keys.
- **[API reference](/api/)** — the endpoints that actually exist, taken from the
  application's own route table.

## Use it from your stack

One Notes collection, the same four fields, read and written from each of these:

| Web | Native |
|---|---|
| [JavaScript / Node](/frameworks/javascript) | [React Native](/sdks/react-native) |
| [React](/frameworks/react) | [Flutter](/sdks/flutter) |
| [Next.js](/frameworks/nextjs) | [iOS / Swift](/sdks/ios) |
| [Vue](/frameworks/vue) | [Android / Kotlin](/sdks/android) |
| [REST](/api/) · [CLI](/sdks/cli) | |

The four web versions were installed, built and run against a live server — see
[what was verified](/frameworks/). The native snippets come from each SDK's public
API but could not be executed, because none of those packages is installable yet.

## Scope of this documentation

Everything here describes **self-hosted Mozia Core**. Hosted and commercial functionality
is a separate, private product and is not documented here.

::: warning Current status
Mozia has not had a public release. Most SDKs are not installable yet, and two are
published only at **older versions** than the source documented here — see
[SDK status](/sdks/) for exactly what is available. The REST API is usable today with any
HTTP client.
:::
