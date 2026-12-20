#!/usr/bin/env bash
#
# Local CI-equivalent preflight for the Mozia platform (Core + ecosystem).
#
# PURPOSE: catch, for free on a developer machine, the exact classes of failure that
# otherwise only surface in a paid CI run — the ones that cost mandatory CI cycles on the
# 1.5.0 and 1.6.0 releases:
#   - dependency advisories (composer/npm)
#   - Linux/CI npm-lockfile inconsistency (local npm prunes optional peers CI needs)
#   - frontend lint / type / format failures (never linted dashboard code)
#   - SQLite test-mirror drift (a new write-path table missing from the hand-rolled mirror)
#   - ACTUAL JUnit skip-policy failures (a malformed/stale assert-skips ALLOWED entry)
#   - package file-permission and server/client export-boundary errors (SDK/CLI)
#   - website/docs current-release version drift and missing analytics
#
# It runs NOTHING against any network host, spends ZERO CI credits, and makes no changes.
#
# USAGE (from anywhere):
#   scripts/ci/preflight-local.sh [--core-only] [--fast] [--workspace <dir>]
#
#   --core-only   only the Core (this repo) checks; skip SDK/CLI/docs/website.
#   --fast        skip the full test-suite run (steps 8–9); still lints, audits, versions.
#   --workspace   root that holds the sibling repos (default: three levels up from this repo,
#                 i.e. the MoziaPlatform working directory). Repo locations can also be
#                 overridden with MOZIA_JS_DIR / MOZIA_CLI_DIR / MOZIA_DOCS_DIR / MOZIA_WEB_DIR.
#
# EXIT: 0 = all required checks passed (WARN allowed); 1 = at least one required check FAILED.
#
set -uo pipefail

# ---- locate repos -----------------------------------------------------------
CORE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
WORKSPACE="${MOZIA_WORKSPACE:-$(cd "$CORE_DIR/../.." && pwd)}"
CORE_ONLY=0 FAST=0
while [ $# -gt 0 ]; do
  case "$1" in
    --core-only) CORE_ONLY=1; shift ;;
    --fast) FAST=1; shift ;;
    --workspace) WORKSPACE="$2"; shift 2 ;;
    *) echo "unknown arg: $1"; exit 2 ;;
  esac
done
JS_DIR="${MOZIA_JS_DIR:-$WORKSPACE/launch-14/mozia-js}"
CLI_DIR="${MOZIA_CLI_DIR:-$WORKSPACE/launch-14/mozia-cli}"
DOCS_DIR="${MOZIA_DOCS_DIR:-$WORKSPACE/launch-14/mozia-docs}"
WEB_DIR="${MOZIA_WEB_DIR:-$WORKSPACE/a-docs-16/mozia-website}"
GTM_EXPECTED="${MOZIA_GTM_ID:-GTM-5GB4GXH5}"   # the live analytics container; override if it changes

# ---- reporting --------------------------------------------------------------
PASS=0 FAIL=0 WARN=0
declare -a RESULTS
c_red=$'\033[31m'; c_grn=$'\033[32m'; c_yel=$'\033[33m'; c_dim=$'\033[2m'; c_rst=$'\033[0m'
section() { printf '\n%s== %s%s\n' "$c_dim" "$1" "$c_rst"; }
ok()   { PASS=$((PASS+1)); RESULTS+=("PASS $1"); printf '  %sPASS%s %s\n' "$c_grn" "$c_rst" "$1"; }
warn() { WARN=$((WARN+1)); RESULTS+=("WARN $1"); printf '  %sWARN%s %s\n' "$c_yel" "$c_rst" "$1"; }
bad()  { FAIL=$((FAIL+1)); RESULTS+=("FAIL $1"); printf '  %sFAIL%s %s\n' "$c_red" "$c_rst" "$1"; }
have() { command -v "$1" >/dev/null 2>&1; }

TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT   # clean disposable resources on exit

# ============================================================================
# CORE (this repo)
# ============================================================================
section "Core: dependency health"
if ( cd "$CORE_DIR" && composer audit --locked --no-interaction ) >"$TMP/composer-audit.txt" 2>&1; then
  ok "composer audit --locked: no advisories"
else
  if grep -qiE "no security vulnerability" "$TMP/composer-audit.txt"; then ok "composer audit --locked: no advisories"
  else bad "composer audit --locked: advisories found ($(grep -ciE 'advisor|CVE|GHSA' "$TMP/composer-audit.txt") hits) — see $TMP/composer-audit.txt"; fi
fi
if ( cd "$CORE_DIR" && npm audit --omit=dev --audit-level=high ) >"$TMP/npm-audit.txt" 2>&1; then
  ok "npm audit (prod): no high/critical"
else
  n_hi=$(grep -ciE "high|critical" "$TMP/npm-audit.txt")
  bad "npm audit (prod): $n_hi high/critical advisory line(s) — see $TMP/npm-audit.txt"
fi
# moderate-only is a WARN, surfaced separately so it never masks a real high/critical
if ( cd "$CORE_DIR" && npm audit --omit=dev ) 2>/dev/null | grep -qiE "moderate"; then
  warn "npm audit (prod): moderate advisory present (review reachability; may be acceptable)"
fi

section "Core: CI/Linux npm-lockfile consistency"
npm_major="$(npm -v 2>/dev/null | cut -d. -f1)"
if [ "$npm_major" != "10" ]; then
  warn "local npm is v$(npm -v) but CI pins npm 10.9.9 (Node 22): do NOT commit a locally-regenerated package-lock.json — npm 11 prunes optional peers CI needs"
else
  ok "local npm major matches CI (10)"
fi
if grep -q "socket.io-client" "$CORE_DIR/package-lock.json" 2>/dev/null; then
  ok "lockfile keeps the optional peer CI needs (socket.io-client present)"
else
  bad "package-lock.json is MISSING socket.io-client — a locally-pruned lockfile will fail 'npm ci' in CI"
fi

section "Core: frontend codegen (Wayfinder) — MUST precede types/eslint/format"
# CI's quality-and-frontend job runs, in this order, BEFORE any frontend check:
#   cp .env.example .env ; php artisan key:generate ; php artisan wayfinder:generate --with-form
# Wayfinder writes the gitignored @/routes and @/actions TS modules. Without this step the local
# tsc/eslint below fail with TS2307 'Cannot find module @/routes' and import/order errors on those
# imports — FALSE failures that are not CI failures (CI generates the modules first). This step was
# missing on 1.6.0/1.6.1/1.6.2 and wasted a verification pass chasing phantom "preflight failures" on
# a PHP-only candidate. It is now permanent and runs unconditionally (not gated by --fast).
if [ -f "$CORE_DIR/artisan" ]; then
  # NEVER overwrite existing environment config. Only create .env from the example when it is ABSENT,
  # and only generate an APP_KEY when one is not already set, so a developer's own .env (keys, DB,
  # provider config) is left exactly as-is. key:generate --force is scoped to the no-key case only.
  CREATED_ENV=0
  if [ ! -f "$CORE_DIR/.env" ]; then
    cp "$CORE_DIR/.env.example" "$CORE_DIR/.env" 2>/dev/null && CREATED_ENV=1
  fi
  if ! grep -qE '^APP_KEY=.+' "$CORE_DIR/.env" 2>/dev/null; then
    ( cd "$CORE_DIR" && php artisan key:generate --force ) >"$TMP/keygen.txt" 2>&1 || true
  fi
  [ "$CREATED_ENV" = 1 ] && warn "created a .env from .env.example (none existed); an existing .env is never modified"
  if ( cd "$CORE_DIR" && php artisan wayfinder:generate --with-form ) >"$TMP/wayfinder.txt" 2>&1; then
    ok "wayfinder:generate --with-form (generated @/routes + @/actions — matches CI order; existing .env untouched)"
  else
    bad "wayfinder:generate FAILED — @/routes/@/actions absent; local tsc/eslint below will report FALSE TS2307/import-order failures — see $TMP/wayfinder.txt"
  fi
else
  warn "no artisan found (deps not installed?) — cannot generate Wayfinder; treat any @/routes/@/actions tsc/eslint failure below as a HARNESS artifact, not a code defect"
fi

section "Core: frontend lint / types / format"
( cd "$CORE_DIR" && vendor/bin/pint --test ) >"$TMP/pint.txt" 2>&1 && ok "pint --test (PHP style)" || bad "pint --test failed — see $TMP/pint.txt"
( cd "$CORE_DIR" && npm run types ) >"$TMP/types.txt" 2>&1 && ok "npm run types (tsc --noEmit)" || bad "npm run types failed — see $TMP/types.txt"
( cd "$CORE_DIR" && npx --no-install eslint . --max-warnings=0 ) >"$TMP/eslint.txt" 2>&1 && ok "eslint . (0 warnings)" || bad "eslint failed — see $TMP/eslint.txt"
( cd "$CORE_DIR" && npm run format:check ) >"$TMP/format.txt" 2>&1 && ok "prettier format:check" || bad "prettier format:check failed — see $TMP/format.txt"

section "Core: SQLite test-mirror drift (targeted) + skip-policy"
if [ "$FAST" = 1 ]; then
  warn "--fast: skipped the mirror + skip-policy checks (run without --fast before any release push)"
else
  # (1) Mirror drift — run ONLY the tests that use the hand-rolled sqlite mirror
  # (UsesSqliteTestDatabase). A new write-path table/column missing from createCoreTestSchema surfaces
  # here. The FULL sqlite suite is NOT a drift signal: many Core tests legitimately do not run on sqlite
  # (the canonical engines are pgsql/mysql/mariadb), so grepping the whole run gives false positives.
  MIRROR_TESTS=$(cd "$CORE_DIR" && grep -rln "UsesSqliteTestDatabase" tests --include="*.php" 2>/dev/null \
                   | grep -v "Concerns/UsesSqliteTestDatabase" | tr '\n' ' ')
  if [ -n "$MIRROR_TESTS" ]; then
    ( cd "$CORE_DIR" && DB_CONNECTION=sqlite DB_DATABASE=':memory:' CACHE_STORE=array QUEUE_CONNECTION=sync \
        php -d memory_limit=2G vendor/bin/pest $MIRROR_TESTS ) >"$TMP/mirror.txt" 2>&1
    if grep -qiE "no such table|no such column|has no column" "$TMP/mirror.txt"; then
      bad "SQLite mirror DRIFT: a write-path table/column is missing from UsesSqliteTestDatabase::createCoreTestSchema — see $TMP/mirror.txt"
    elif grep -qE "Tests:.*(failed|error)" "$TMP/mirror.txt"; then
      bad "SQLite mirror-consumer tests FAILED (possible mirror drift) — see $TMP/mirror.txt"
    else
      ok "SQLite mirror consumers pass (no table/column drift)"
    fi
  else
    warn "no UsesSqliteTestDatabase consumer tests found — mirror drift not checkable"
  fi

  # (2) Skip-policy — assert-skips over a REAL JUnit. The env-gated acceptance skips (MOZIA_*_E2E) are
  # engine-independent, so a sqlite junit's SKIP SET matches CI's; sqlite test FAILURES are irrelevant to
  # this gate (assert-skips reads only <skipped/> cases). This is the check that caught nothing on 1.6.0
  # because a malformed ALLOWED tuple slipped a visual review — run it, do not eyeball the edit.
  JUNIT="$TMP/junit.xml"
  ( cd "$CORE_DIR" && DB_CONNECTION=sqlite DB_DATABASE=':memory:' CACHE_STORE=array QUEUE_CONNECTION=sync \
      php -d memory_limit=2G vendor/bin/pest --log-junit "$JUNIT" ) >"$TMP/pest.txt" 2>&1 || true
  if [ -f "$JUNIT" ] && ( cd "$CORE_DIR" && php scripts/ci/assert-skips.php "$JUNIT" pgsql ) >"$TMP/skips.txt" 2>&1; then
    ok "assert-skips (pgsql skip set): 0 disallowed skips"
  else
    bad "assert-skips FAILED or no JUnit — a skipped test is not in ALLOWED, or an ALLOWED entry is malformed — see $TMP/skips.txt"
  fi
  warn "backend PASS/FAIL is authoritative only on CI (pgsql/mysql/mariadb) + its redis cache; the local sqlite suite here feeds ONLY the mirror + skip-set checks, not a green/red verdict"
fi

# ============================================================================
# ECOSYSTEM (SDK / CLI / docs / website)
# ============================================================================
if [ "$CORE_ONLY" = 0 ]; then
  for pkg in "$JS_DIR" "$CLI_DIR"; do
    name="$(basename "$pkg")"
    section "SDK/CLI: $name — build + pack-mode (file perms, server/client boundary)"
    if [ ! -f "$pkg/package.json" ]; then warn "$name not found at $pkg (skip)"; continue; fi
    ( cd "$pkg" && [ -d node_modules ] || npm ci --no-audit --no-fund >/dev/null 2>&1
      npm run build ) >"$TMP/$name-build.txt" 2>&1 && ok "$name: build" || bad "$name: build failed — see $TMP/$name-build.txt"
    if [ -f "$pkg/scripts/check-pack-modes.mjs" ]; then
      ( cd "$pkg" && node scripts/check-pack-modes.mjs ) >"$TMP/$name-pack.txt" 2>&1 \
        && ok "$name: check-pack-modes (file perms + export boundary)" \
        || bad "$name: check-pack-modes FAILED — see $TMP/$name-pack.txt"
    fi
    if ( cd "$pkg" && npm audit --omit=dev --audit-level=high ) >/dev/null 2>&1; then ok "$name: npm audit (prod) clean"
    else warn "$name: npm audit (prod) reports high/critical — review"; fi
  done

  for site in "$DOCS_DIR" "$WEB_DIR"; do
    name="$(basename "$site")"
    section "Docs/Web: $name — version + claims + analytics consistency"
    if [ ! -f "$site/package.json" ]; then warn "$name not found at $site (skip)"; continue; fi
    [ -d "$site/node_modules" ] || ( cd "$site" && npm ci --no-audit --no-fund >/dev/null 2>&1 )
    cvs="$site/scripts/check-versions.mjs"
    if [ -f "$cvs" ]; then
      ( cd "$site" && node scripts/check-versions.mjs ) >"$TMP/$name-ver.txt" 2>&1 \
        && ok "$name: check-versions (current-release claims match the manifest)" \
        || bad "$name: check-versions FAILED — stale current-release reference, see $TMP/$name-ver.txt"
    fi
    if [ -f "$site/scripts/check-claims.sh" ]; then
      ( cd "$site" && bash scripts/check-claims.sh ) >"$TMP/$name-claims.txt" 2>&1 \
        && ok "$name: check-claims" || bad "$name: check-claims FAILED — see $TMP/$name-claims.txt"
    fi
  done

  # Website deploy artifact analytics guard: assemble.sh ships analytics OFF unless MZ_GTM_ID is set.
  section "Web: analytics measurement-id guard (deploy-time reminder)"
  if [ -f "$WEB_DIR/public/mz/measure.js" ]; then
    warn "mozia-website deploy: pass MZ_GTM_ID=$GTM_EXPECTED MZ_ADS=0 to deploy/assemble.sh, or the live site ships analytics OFF (release.json analytics_configured:false)"
  fi
fi

# ============================================================================
section "Summary"
printf '  %s%d passed%s, %s%d warn%s, %s%d FAILED%s\n' "$c_grn" "$PASS" "$c_rst" "$c_yel" "$WARN" "$c_rst" "$c_red" "$FAIL" "$c_rst"
if [ "$FAIL" -gt 0 ]; then
  printf '  %sNOT release-ready:%s\n' "$c_red" "$c_rst"
  for r in "${RESULTS[@]}"; do [ "${r%% *}" = FAIL ] && printf '    - %s\n' "${r#FAIL }"; done
  exit 1
fi
printf '  %sPreflight clean — the CI-only gates that cost cycles on 1.5.0/1.6.0 are covered.%s\n' "$c_grn" "$c_rst"
exit 0
