# Example: a Notes app

One data model, four front ends. Every snippet on the framework pages reads and
writes the same collection, so you can start in Node and finish in Next.js without
changing the backend.

## The model

A single collection called `notes`:

```json
{
  "fields": [
    { "name": "title",    "type": "string",  "required": true },
    { "name": "body",     "type": "string",  "required": false },
    { "name": "done",     "type": "boolean", "required": false },
    { "name": "priority", "type": "number",  "required": false }
  ],
  "strict": false
}
```

The schema wrapper matters: fields go **inside a `fields` array**, not at the top
level. A bare list is silently ignored and nothing is validated.

With `strict: false`, fields outside the schema are allowed through. Set it to
`true` to reject them: a create or update that carries a field the schema does not
declare answers `422 VALIDATION_ERROR`, for example
`"errors":{"data.colour":["The colour field is not allowed by the schema."]}`.

Core 1.0.0 ignored `strict` when it saved a collection, so collections created there
accept unknown fields. To turn strict mode on for one of them, update its schema with
`"strict": true`.

## What the schema buys you

Validation happens on write, and failures come back as `422`:

```bash
# missing the required title
{"success":false,"message":"Validation failed.","code":"VALIDATION_ERROR",
 "errors":{"data.title":["The title field is required."]}}

# done sent as a string
{"success":false,"message":"Validation failed.","code":"VALIDATION_ERROR",
 "errors":{"data.done":["The done field must be of type boolean."]}}
```

Both responses are copied from a live server.

## Grant access

A new collection is closed to everyone. For this example the `notes` collection
grants app users all four actions, and public keys read only:

```json
{
  "app_user_permissions": { "create": true, "read": true, "update": true, "delete": true },
  "public_key_permissions": { "read": true }
}
```

Without a grant, reads return **404**, not 403 — a collection's existence is not
revealed to a caller who cannot read it.

## Who sees what

Granting `read` is not the end of it. A record created by an app user is
**owner-scoped**: its ACL names only its creator. Measured against the same three
records:

| Principal | Rows |
|---|---|
| `javascript_key` (public) | 0 |
| `rest_api_key` (secret) | 0 |
| `master_key` | 3 |
| The app-user session that created them | 3 |

This is why every client example signs in before reading, and why the Next.js
server example uses a master key for its administrative view.

To share a record, pass an explicit `acl` when you create it.

## The same app, four ways

| | What it shows |
|---|---|
| [JavaScript / Node](../frameworks/javascript) | login, create, query, error, delete |
| [React](../frameworks/react) | session in `useEffect`, cleanup on unmount |
| [Next.js](../frameworks/nextjs) | Server Component, key stays on the server |
| [Vue](../frameworks/vue) | `<script setup>`, cleanup in `onUnmounted` |

The native SDK pages use the same collection and the same fields.

## What was actually run

The Node, React, Next.js and Vue versions were each installed into a clean project
from a locally packed `@mozia/js` tarball, type-checked, built for production, and —
for the three browser targets — loaded in headless Chromium against a live Mozia
Core. The native snippets are drawn from each SDK's public API but **were not
executed** by this page.
