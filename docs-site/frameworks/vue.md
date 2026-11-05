# Vue

**Goal:** render notes from Mozia in a Vue 3 + Vite app, with the session, the
cleanup and the error path in place.

Verified with Vue 3.5.44, Vite 7, TypeScript 5.9, `vue-tsc` clean.

## Install

```bash
npm create vite@latest my-app -- --template vue-ts
cd my-app
npm install @mozia/js
```
::: warning The published package is older than this guide
`npm install @mozia/js` **works**, and installs the current npm latest, **0.2.0**.
The examples on this page were written against and tested with **0.3.0**, which is
**not published yet** — they were run from a locally packed build of the source.

So installing today does not reproduce what is tested here. Treat every
`npm install @mozia/js` command on this page as **pending revalidation** once 0.3.0 is
published. [SDK status](../sdks/) lists what 0.2.0 does and does not include.
:::


## The component

```vue
<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { Mozia, MoziaError, type Record as MoziaRecord } from '@mozia/js';

const notes = ref<MoziaRecord[]>([]);
const error = ref<string | null>(null);

// Only a PUBLIC key belongs in browser code.
const mozia = new Mozia({
  serverURL: import.meta.env.VITE_MOZIA_URL,
  appKey: import.meta.env.VITE_MOZIA_APP_KEY,
});
const APP_ID = Number(import.meta.env.VITE_MOZIA_APP_ID);
const NOTES = Number(import.meta.env.VITE_MOZIA_COLLECTION_ID);

let active = true;

onMounted(async () => {
  try {
    // Sign in: records an app user created are owner-scoped, so a public key
    // alone returns an empty list rather than an error.
    const { data } = await mozia.auth.login(APP_ID, {
      email: 'ada@example.test',
      password: 'correct horse battery staple',
    });
    const client = mozia.withSession(data.session_token);
    const res = await client.records.query(APP_ID, NOTES, {
      where: { done: false },
      order: '-priority',
    });
    if (active) notes.value = res.data;
  } catch (e) {
    if (!active) return;
    error.value = e instanceof MoziaError ? `${e.status} ${e.code ?? ''}` : String(e);
  }
});

onUnmounted(() => {
  active = false;
});
</script>

<template>
  <p v-if="error">Error: {{ error }}</p>
  <ul v-else>
    <li v-for="n in notes" :key="n.id">{{ n.data.title }}</li>
  </ul>
</template>
```

```bash
# .env
VITE_MOZIA_URL=https://your-mozia-server.example
VITE_MOZIA_APP_KEY=mz_js_your_public_key
VITE_MOZIA_APP_ID=1
VITE_MOZIA_COLLECTION_ID=1
```

## Expected result

```
• Ship v1
• Buy milk
```

Verified in headless Chromium against a live Mozia Core: list rendered, **0 console
errors**, no secret-key pattern in `dist/`.

## Unmounting

`onUnmounted` flips `active`, so a request that resolves after the component is gone
does not write to a ref. The SDK takes no `AbortSignal`, so the request itself still
runs to completion.

## Types

`vue-tsc --noEmit` passes with the SDK's own types. `MoziaRecord['data']` is
`Record<string, unknown>`, so narrow before use — `String(n.data.title)` in a
template, or a type guard in script.

## What was not verified

Nuxt and Vue SSR were not exercised. For SSR the Next.js guidance applies in
principle — keep secret keys on the server — but it was not tested here.

## Troubleshooting

See [Troubleshooting](../guide/troubleshooting).
