# CLI

`mozia-cli` — a command-line client for apps, collections, records and keys.

::: warning Published version is behind the source
`mozia-cli` **is on npm** at version **0.1.0**. The source is **0.2.0**, which is **not**
published. `npm install -g mozia-cli` therefore succeeds and installs 0.1.0, an older
client than this page describes.
:::

## Verified

- **Automated tests**: `npm test` runs **89** tests. They run the packaged `mozia`
  entry point against a local stub server and assert output, request contracts
  (including `collections permissions`) and exit codes; 89 pass on the 0.2.0 source.
- Installed from a generated tarball: the `mozia` bin link resolves and reports its
  version correctly.
- Live against **Core 1.0.0 on PostgreSQL 16**: **pending — MOZIA-SDK-REMEDIATION-01**.
  Earlier live runs (`login`, `apps`, `collections`, `keys list`, `records query`, exit
  `1` on an unknown command and on cross-tenant access) used a pre-1.0 Core and are not
  counted.

## Usage (unpublished draft)

```bash
mozia login --server https://your-mozia-server.com
mozia apps list
mozia collections create --app 1 --name notes
mozia records query --app 1 --collection 1
mozia keys list --app 1
```

Credentials are stored in `~/.mozia/config.json`. Set `MOZIA_CONFIG_DIR` to put them
elsewhere.

Successful commands exit `0`; failures exit `1`.

The CLI is a developer tool that runs with dashboard or server credentials, so it can
reach push and cloud functions — and reports Core 1.0's refusals as they are:
`501 PUSH_UNAVAILABLE` and `503 CLOUD_CODE_DISABLED`.

## Known limitations

- 0.2.0 unpublished; the registry copy is 0.1.0.
- The `package.json` and `package-lock.json` versions agree (0.2.0).
- Licence metadata: the published 0.1.0 and the manifest on `main` say MIT, while the
  licence is Apache-2.0. The manifest must say Apache-2.0 before 0.2.0 is published.
