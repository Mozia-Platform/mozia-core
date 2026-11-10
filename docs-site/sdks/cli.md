# CLI

`mozia-cli` — a command-line client for apps, collections, records and keys.

::: warning Published version is behind the source
`mozia-cli` **is on npm** at version **0.1.0**. The source is **0.2.0**, which is **not**
published. `npm install -g mozia-cli` therefore succeeds and installs 0.1.0, an older
client than this page describes.
:::

## Verified

- **Live against Core**: `login`, `apps create`, `apps list`, `collections create`,
  `collections list`, `keys list`, `records query` all succeed; an unknown command and a
  cross-tenant access attempt each exit **1**.
- Installed from a generated tarball: the `mozia` bin link resolves and reports its
  version correctly.

::: danger No test suite
This package has **no test script and no test directory**. Its green CI means it
typechecks and builds — not that it works. The verification above was performed
separately.
:::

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

## Known limitations

- 0.2.0 unpublished; the registry copy is 0.1.0.
- No automated test suite.
- Licence metadata in the manifest disagrees with the bundled licence file — unresolved.
