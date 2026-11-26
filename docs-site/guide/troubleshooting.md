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
docker exec -u www-data mozia-app php artisan mozia:deployment-check
```

`database` reports `OK` with the engine when the connection works.

## The list is empty, but the request succeeded

HTTP 200, `"data": []`, no error — and you know the records exist.

Almost always this is a read without a session. A record created by an app user is
**owner-scoped**: its ACL names only its creator, so anyone else reads zero rows
rather than being refused. Measured against the same three records:

| Principal | Rows |
|---|---|
| `javascript_key` (public) | 0 |
| `rest_api_key` (secret) | 0 |
| `master_key` | 3 |
| The app-user session that created them | 3 |

Fix it by signing the user in and passing the session:

```js
const { data } = await mozia.auth.login(appId, { email, password });
const client = mozia.withSession(data.session_token);
```

If you need a server-side view of every record, use a `master_key` — on a server
only, never in a bundle or a binary.

If it is still empty with a session, the record's ACL does not name that user. Pass
an explicit `acl` when creating records you intend to share.

## No account to sign in with

There is no default login, and `/register` answers `404` by default. Create the first
administrator from the server's shell:

```bash
php artisan mozia:bootstrap-admin --name="Your Name" --email=you@your-domain.com
```

It refuses `example.com`-style addresses in production, and refuses to run a second time
once an administrator exists; use `php artisan mozia:make-super-admin` for more.

## `401 UNAUTHENTICATED`

- `X-Mozia-App-Key` sent to a management route (`apps`, `keys`, `roles`, `sessions`,
  `installations`, `plugins`): those read **`X-Mozia-Api-Key`**. See
  [Authentication](/guide/authentication#headers).
- `X-Mozia-App-Key` missing, mistyped, or from a different app.
- The key was revoked or regenerated — regenerating invalidates the old value.
- A session token expired. Log in again.

## `404` on something that exists

Usually **not** a missing row. A principal without a grant gets `404` rather than `403`,
so a collection's existence is not disclosed. Check the collection's
`app_user_permissions` and `public_key_permissions`.

Granting read and create does **not** grant delete.

## `422 VALIDATION_ERROR`

Read the `errors` object — it names the field. Some that catch people out:

- Signup takes **`name`**, not `username`.
- The confirmation field is **`password_confirmation`**.
- `errors.cursor`: the cursor was not issued by this API, or was issued for a different
  `order`. Start again from the first page.
- `errors.where` on a `$regex`: over 256 characters, a backreference, a pattern PostgreSQL
  rejects, or a query that hit the 2-second limit. See [Data](/guide/data#regular-expressions).
- `errors.file`: the file is over 50 MiB.
- `public_key_permissions` with anything but `read`: public keys cannot be granted write
  access.

## `413 PAYLOAD_TOO_LARGE`, or an HTML `413` page

The request body is over the limit of some layer. A JSON `413` comes from Mozia (body over
64 MiB). An HTML page from nginx or a proxy means that layer's own limit is lower — nginx
defaults to 1 MiB. Raise it to 64 MiB; see [Files](/guide/files#size-limit).

## A collection's fields are not validated

Fields must be declared inside `schema.fields`. A top-level `fields` key, or a bare map under
`schema`, is accepted but validates nothing.

## A write is refused with a valid key

From a client, record writes and file uploads need an **app-user session token** as well
as the public key, in a collection that grants the operation. A public key alone is never
authorised to write. Server-side, use a secret key.

## Realtime returns 503

Expected when there is no transport. `BROADCAST_CONNECTION=log` has none. See
[Realtime](/guide/realtime).

## Realtime events stop arriving

Realtime is Beta and best effort. Check that a worker runs on the `realtime` queue and that
the transport is reachable: while it is not, events are dropped and the log records
`Realtime transport unreachable; event dropped.` once per event. Reload from the API after a
reconnect.

## Record version history is empty

It is written by a queued job. Run a worker on the `default` queue, or use
`QUEUE_CONNECTION=sync`.

## Missing configuration

`php artisan mozia:deployment-check` reports each capability and why it is degraded or
unavailable. Start there rather than guessing which variable is wrong.

## SDK setup

`npm install @mozia/js` and `npm install @mozia/react-native` install the versions this
documentation describes. `npm install -g mozia-cli` works but installs the **older** 0.1.0.
Flutter, iOS and Android have no published package: `flutter pub add`, Swift Package
Manager and Gradle coordinates will not resolve. See [SDK status](/sdks/). The REST API works today with any HTTP client.

A React Native app additionally needs `@react-native-community/netinfo` installed, or
Metro fails to bundle.
