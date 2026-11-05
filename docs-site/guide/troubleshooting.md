# Troubleshooting

## The build fails

Build from the repository root so the `Dockerfile` finds its context. The build needs
network access to fetch Composer and npm dependencies.

## The app cannot reach the database

Inside a container, `localhost` means **the container**, not your machine. Use the
service name on the shared Docker network — `mozia-pg` in the Quick Start — or the host's
address.

Check what the app resolved:

```bash
docker exec mozia-app php artisan mozia:deployment-check
```

`database` reports `OK` with the engine when the connection works.

## `401 UNAUTHENTICATED`

- `X-Mozia-App-Key` missing, mistyped, or from a different app.
- The key was revoked or regenerated — regenerating invalidates the old value.
- A session token expired. Log in again.

## `404` on something that exists

Usually **not** a missing row. A principal without a grant gets `404` rather than `403`,
so a collection's existence is not disclosed. Check the collection's
`app_user_permissions` and `public_key_permissions`.

Granting read and create does **not** grant delete.

## `422 VALIDATION_ERROR`

Read the `errors` object — it names the field. Two that catch people out:

- Signup takes **`name`**, not `username`.
- The confirmation field is **`password_confirmation`**.

## A write is refused with a valid key

Record writes and file uploads need an **app-user session token** as well as the key. A
public key alone is never authorised to write.

## Realtime returns 503

Expected when there is no transport. `BROADCAST_CONNECTION=log` has none. See
[Realtime](/guide/realtime).

## Missing configuration

`php artisan mozia:deployment-check` reports each capability and why it is degraded or
unavailable. Start there rather than guessing which variable is wrong.

## SDK setup

The SDKs are **not published** — `npm install`, `flutter pub add` and Gradle coordinates
will not resolve. See [SDK status](/sdks/). The REST API works today with any HTTP client.

A React Native app additionally needs `@react-native-community/netinfo` installed, or
Metro fails to bundle.
