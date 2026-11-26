#!/usr/bin/env bash
# Fails when Core's own documentation (README, root policy files, docs/) repeats a claim already
# proven false. The public developer documentation lives in Mozia-Platform/mozia-docs, which has
# its own claims check.
# Run from anywhere:  bash scripts/check-docs-claims.sh
# Optional arguments: files or directories to scan instead.
set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/.." && pwd)
if [ $# -gt 0 ]; then TARGETS=("$@"); else
  TARGETS=("$ROOT/docs" "$ROOT/README.md" "$ROOT/SECURITY.md" "$ROOT/CONTRIBUTING.md" "$ROOT/CODE_OF_CONDUCT.md")
fi

# pattern<TAB>why it is false
RULES=$(cat <<'RULES'
refuses `push` and `functions` \(`501`	client SDKs get 401 from Core; they refuse push/functions locally with CLIENT_UNSUPPORTED
Core 1\.0 refuses (both|push)	client SDKs never reach push/functions; Core answers 501/503 only to a server key
no test script and no test directory	the CLI has an automated test suite
has \*\*no runtime verification\*\*	stale CLI claim; state what is verified or pending instead
disagrees with its `package\.json` on version	the JS 0.3.0 and CLI 0.2.0 lockfiles agree with package.json
\| ✅ \*\*(simulator|emulator)\*\*	device runs were against a pre-1.0 Core on PostgreSQL 18; not evidence for 1.0.0
(released|licensed) under (the )?MIT|MIT [Ll]icen[cs]e	Mozia is Apache-2.0
PostgreSQL 18 (is )?required	PostgreSQL 16 is the Core 1.0 target
PUT /api/apps/\{app\}/functions([^/]|$)	the function update route is PUT /api/apps/{app}/functions/{name}
the CLI, Flutter, iOS and Android SDKs are not published	mozia-cli 0.1.0 is on npm; only CLI 0.2.0 is unpublished
MOZIA-[A-Z]+-[A-Z]+-[0-9]+	internal project code; describe the change instead
docs-site/	the Core docs-site/ tree was removed; link to Mozia-Platform/mozia-docs
RULES
)

fail=0
while IFS=$'\t' read -r pattern why; do
  [ -z "$pattern" ] && continue
  hits=$(grep -rnE --include='*.md' --exclude-dir=node_modules --exclude-dir=.vitepress -- "$pattern" "${TARGETS[@]}" 2>/dev/null)
  if [ -n "$hits" ]; then
    echo "FALSE CLAIM ($why):"
    echo "$hits" | sed 's/^/  /'
    fail=1
  fi
done <<< "$RULES"

if [ $fail -eq 0 ]; then echo "check-claims: no known false claims found"; fi
exit $fail
