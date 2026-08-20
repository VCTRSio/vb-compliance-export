#!/usr/bin/env bash
#
# test-in-app.sh — run the Compliance Export Pest suite against a throwaway
# vctrbase-php worktree, inside the app container, using a PRIVATE test database.
#
# vb-compliance-export is an EXTERNAL, uploaded, first-party plugin — it does not live in
# the app tree. Its tests therefore run against a mounted, throwaway app worktree:
#
#   1. Restore the private DB ($DB) from the committed schema dump (shared postgres).
#   2. Run the app's in-tree migrations (`artisan migrate`) — this creates the
#      app_user role + pgsql_app connection (enforce_real_rls).
#   2b. Pre-migrate THIS plugin's own migrations, COMMITTED, before Pest starts.
#      This must not become a Pest beforeEach hook: the suite runs inside an
#      owner-connection test transaction, and migrating inside it deadlocks the
#      app_user RLS connection against that open transaction. Running it here
#      leaves the plugin tables committed and visible to both connections.
#   3. Sync this plugin's tests/ into the worktree at tests/Feature/Plugins/VbComplianceExport/
#      — a path Pest already scans, so the tests inherit the app's TestCase +
#      DatabaseTransactions + the worktree Pest.php beforeEach hooks.
#   4. Mount the plugin read-only at /plugin-src and pass the VCTRS signing key via env
#      (PLUGIN_PRIV / PLUGIN_PUB) so the signed-install boot test can sign a real ZIP.
#   5. Run Pest against the synced test path (or an optional override arg).
#
# ── CORE PIN, AND WHAT IT DOES NOT COVER ───────────────────────────────────────
#
# The worktree is pinned to $CORE_REF (default 57d0d71 (v1.0.0-rc.6)) — a binding constraint for
# all 12 tasks of this build, so gate results stay comparable across tasks. The pin
# is ENFORCED on every run, not just at worktree-creation time: an existing
# worktree that has drifted is re-checked-out to the pin, and the run aborts loudly
# if it cannot be. A stale reused worktree used to be silently accepted.
#
# THE PIN IS PARTIAL. It covers the APP TREE only. It does NOT cover the Composer
# dependency graph: vendor/ is mounted from the MAIN checkout (see the mount near
# the bottom of this file), which tracks core master and is normally well ahead of
# the pin. That mount is what the project mandate specifies and is deliberately
# left alone — there is no composer.lock check by design. The consequence to know:
# running `composer install` in $MAIN after a concurrent core lockfile bump can
# change gate results here with no commit in this plugin and no change to
# $CORE_REF. See the longer note at the mount itself.
#
# Usage:
#   scripts/test-in-app.sh                                       # whole suite
#   scripts/test-in-app.sh tests/Feature/Plugins/VbComplianceExport/MigrationsTest.php
#   scripts/test-in-app.sh tests/Feature/Plugins/VbComplianceExport "--filter=isolation"
#
# Env overrides:
#   MAIN   app repo (has the running docker compose stack)   default: ../../vctrbase-php
#   WT     throwaway app worktree to mount                    default: ../../vctrbase-php-vb-compliance-export-test
#   KEYDIR dir holding vctrs.privkey.b64 / vctrs.pubkey.b64
#   DB     private test database name                         default: vctrs_test_vb_compliance_export
set -euo pipefail

PLUGIN="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MAIN="${MAIN:-$(cd "$PLUGIN/../../vctrbase-php" && pwd)}"
WT="${WT:-$PLUGIN/../../vctrbase-php-vb-compliance-export-test}"
KEYDIR="${KEYDIR:-$(cd "$PLUGIN/../../.plugin-signing-keys" && pwd)}"
DB="${DB:-vctrs_test_vb_compliance_export}"
CORE_REF="${CORE_REF:-57d0d71}"

# Optional args: $1 = test path/dir (relative to worktree root), $2… = extra pest flags.
TARGET="${1:-tests/Feature/Plugins/VbComplianceExport}"
shift || true
EXTRA_ARGS="$*"

PRIV="$(cat "$KEYDIR/vctrs.privkey.b64")"
PUB="$(cat "$KEYDIR/vctrs.pubkey.b64")"

# ── Throwaway worktree, pinned at $CORE_REF ─────────────────────────────────────
# Pin an explicit core SHA, never HEAD: core master advances during this build from
# concurrent workstreams, and a moving target makes gate results irreproducible.
#
# The pin must be ENFORCED, not just applied at creation time. The worktree is
# reused across runs by design, so a directory left over from an earlier build sits
# at whatever ref it was created at. `git worktree list` on this machine shows
# sibling plugin worktrees still parked at 3eaaca0 and a67a848 for exactly that
# reason. A stale worktree silently invalidates every gate result in this build and
# makes results non-comparable across the 12 tasks, so we verify and re-pin below.
PIN_SHA="$(git -C "$MAIN" rev-parse --verify --quiet "${CORE_REF}^{commit}" || true)"
if [ -z "$PIN_SHA" ]; then
  echo "!! CORE_REF='$CORE_REF' does not resolve to a commit in $MAIN — aborting." >&2
  exit 1
fi

if [ ! -d "$WT" ]; then
  echo ">> creating throwaway worktree $WT at $CORE_REF ($PIN_SHA)"
  git -C "$MAIN" worktree add -f --detach "$WT" "$PIN_SHA" >/dev/null 2>&1
fi
WT="$(cd "$WT" && pwd)"

WT_SHA="$(git -C "$WT" rev-parse HEAD)"
if [ "$WT_SHA" != "$PIN_SHA" ]; then
  echo "!! worktree pin mismatch in $WT"
  echo "!!   expected CORE_REF=$CORE_REF -> $PIN_SHA"
  echo "!!   actual   HEAD               -> $WT_SHA"
  echo ">> re-checking out the worktree to the pin (it is a throwaway; local edits are discarded)"
  if ! git -C "$WT" checkout --detach --force "$PIN_SHA"; then
    echo "!! could not re-checkout $WT to $PIN_SHA — aborting rather than testing against the wrong core." >&2
    exit 1
  fi
  WT_SHA="$(git -C "$WT" rev-parse HEAD)"
  if [ "$WT_SHA" != "$PIN_SHA" ]; then
    echo "!! $WT is STILL at $WT_SHA, not the pin $PIN_SHA — aborting." >&2
    exit 1
  fi
  echo ">> worktree re-pinned to $PIN_SHA"
fi
echo ">> core pin verified: $WT @ $WT_SHA (CORE_REF=$CORE_REF)"

DEST="$WT/tests/Feature/Plugins/VbComplianceExport"

echo ">> syncing plugin tests → $DEST"
rm -rf "$DEST"
mkdir -p "$DEST"
cp -R "$PLUGIN/tests/." "$DEST/"

# Remove the in-tree vb-compliance-export plugin from the throwaway worktree so the in-tree
# copy does not shadow the uploaded install (its manifest declares nav key
# `vb-compliance-export` + the /dashboard/certifications routes, which would collide with the
# uploaded plugin installed in-process). Removing it keeps the harness reproducible
# (the worktree is a throwaway test mount).
if [ -d "$WT/plugins/vb-compliance-export" ]; then
  echo ">> removing in-tree plugins/vb-compliance-export from worktree ($WT)"
  rm -rf "$WT/plugins/vb-compliance-export"
fi

cd "$MAIN"

echo ">> restoring $DB from the schema dump (shared postgres, private DB)…"
docker compose exec -T postgres sh -c \
  "dropdb -U postgres --if-exists $DB >/dev/null 2>&1; \
   createdb -U postgres $DB && \
   psql -q -U postgres -d $DB -f /docker-entrypoint-initdb.d/01-schema.sql >/dev/null 2>&1 && \
   echo '   '$DB' ready'"

echo ">> running pest ($TARGET) in worktree ($WT)…"
# ── THE PIN IS PARTIAL. READ THIS BEFORE DEBUGGING A MYSTERIOUS GATE CHANGE. ────
#
# The `-v "$MAIN/vendor:/var/www/html/vendor"` mount two lines below is the seam.
#
#   PINNED:     the APP TREE. The worktree mounted at /var/www/html is verified to
#               sit at $CORE_REF above, and the run aborts if it does not.
#   NOT PINNED: the COMPOSER DEPENDENCY GRAPH. vendor/ is mounted from the MAIN
#               checkout, which tracks core master and is normally many commits
#               ahead of the pin. Nothing here pins, checks, or reports it.
#
# This is deliberate and is NOT a defect to fix: mounting vendor/ from the main
# checkout is what the project mandate specifies. There is intentionally no
# composer.lock check. Do not "fix" it without changing the mandate first.
#
# The cost of that choice, stated plainly so the next person finds it: a plain
# `composer install` in $MAIN — after a concurrent core workstream bumps core's
# composer.lock — silently swaps library versions underneath a pinned app tree.
# Gate results can therefore change with NO commit in this plugin, NO change to
# $CORE_REF, and NO change to the worktree. If a gate result moves and nothing in
# this repo explains it, check `git -C "$MAIN" log --oneline -- composer.lock`
# and the vendor/ mtimes BEFORE suspecting the plugin.
# --no-deps is REQUIRED, not cosmetic: without it `compose run` recreates the shared
# postgres service, which dangles a network endpoint and takes the whole stack down
# for every other plugin and session using it.
docker compose run --rm --no-deps -T \
  -v "$WT:/var/www/html" \
  -v "$MAIN/vendor:/var/www/html/vendor" \
  -v "$PLUGIN:/plugin-src:ro" \
  -e DB_DATABASE="$DB" -e APP_ENV=testing \
  -e PLUGIN_SRC=/plugin-src -e PLUGIN_PRIV="$PRIV" -e PLUGIN_PUB="$PUB" \
  app sh -c "rm -rf database/schema 2>/dev/null || true; \
             touch .env; \
             php artisan migrate --force --no-interaction >/dev/null 2>&1 || true; \
             php artisan migrate --force --no-interaction --realpath --path=/plugin-src/database/migrations; \
             php -d memory_limit=1024M ./vendor/bin/pest $TARGET $EXTRA_ARGS"
