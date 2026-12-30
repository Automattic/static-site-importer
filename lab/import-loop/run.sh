#!/usr/bin/env bash
# Start the import loop on a site: every other input has a default.
#
#   LOOP_COOK_MODEL=<model route> lab/import-loop/run.sh <folder | site name | url> [slug] [homeboy workflow run options]
#
# A site name reads its URL from sites.json, and the slug defaults to the name.
# Otherwise the slug defaults to the URL's host and path. Reusing a slug continues that
# site's captures and issues; pass a new one for a fresh run. Runs land in
# $LOOP_RUNS_DIR (default ~/loop-runs). The loop keeps its own Blocks Engine
# clone there and fetches trunk into it each pass unless LOOP_BLOCKS_ENGINE_SHA
# pins a commit. LOOP_COOK_PLACEMENT overrides the workflow's default. LOOP_CORPUS (a frozen capture
# corpus, see corpus.mjs) and LOOP_CORPUS_SITES make confirm refuse any fix that
# regresses another corpus site. LOOP_WP_VERSION sets the WordPress version
# every loop site runs (default: loop.json's pinned `wp_version`, never
# Studio's latest). LOOP_NOTIFICATION_TRANSPORT and
# LOOP_NOTIFICATION_ROUTE route the chain's notifications. Any further
# arguments go to `homeboy workflow run`.
#
# The run follows $LOOP_TOOLS_REF (default origin/main) of this checkout: each
# pass pins that ref's current commit (tools.sh), so merged tool changes reach
# a running chain on its next pass. A commit is a ref too, and holds a run on
# fixed tools. The chain runs its own copy of loop.json, <runs>/<slug>-loop.json,
# which a pass replaces when loop.json changes on the ref, so that change
# reaches the chain one pass later, with the tools it was written for. A launch
# replaces the slug's copy.
set -euo pipefail
# shellcheck source=lab/import-loop/git-network.sh
. "$(dirname "$0")/git-network.sh"
url=${1:?usage: run.sh <folder | site name | url> [slug] [homeboy workflow run options]}; shift
: "${LOOP_COOK_MODEL:?set LOOP_COOK_MODEL to the model route Cook uses}"
runs=${LOOP_RUNS_DIR:-$HOME/loop-runs}
upload=
if [ -d "$url" ]; then
  key=
  if [ $# -gt 0 ] && [ "${1#-}" = "$1" ]; then key=$1; shift; fi
  snapshot=$(node "$(dirname "$0")/upload.mjs" snapshot "$url" "$runs" "$key")
  url=$(jq -er .url <<< "$snapshot")
  upload=$(jq -er .upload <<< "$snapshot")
  slug=$(jq -er .id <<< "$snapshot")
  label=$slug
elif [ "${url#*://}" = "$url" ]; then
  slug=$url
  url=$(jq -er --arg name "$url" '.[$name].url' "$(dirname "$0")/sites.json") || { echo "run.sh: no site '$slug' in sites.json" >&2; exit 2; }
else
  # shellcheck disable=SC2016 # JavaScript template literal, not shell expansion.
  slug=$(node -e 'const u = new URL(process.argv[1]); console.log(`${u.hostname}${u.pathname}`.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "").slice(0, 60))' "$url")
fi
if [ -z "$upload" ]; then
  if [ $# -gt 0 ] && [ "${1#-}" = "$1" ]; then slug=$1; shift; fi
  label=$url
fi
repo=$(cd "$(dirname "$0")/../.." && pwd)
ref=${LOOP_TOOLS_REF:-origin/main}
# tools.sh writes to $HOMEBOY_STEP_OUTPUT when set; launched from a Homeboy step
# (the supervisor), its answer belongs on stdout here.
here=$(HOMEBOY_STEP_OUTPUT='' bash "$(dirname "$0")/tools.sh" "$repo" "$ref" "$runs" | jq -r .dir)
be="$runs/clones/blocks-engine"
mkdir -p "$runs/clones"
[ -d "$be/.git" ] || git_network clone -q https://github.com/Automattic/blocks-engine.git "$be"
optional=()
[ -z "$upload" ] || optional+=(--input "upload=$upload")
[ -n "${LOOP_BLOCKS_ENGINE_SHA:-}" ] && optional+=(--input "blocks_engine_sha=$LOOP_BLOCKS_ENGINE_SHA")
[ -n "${LOOP_COOK_PLACEMENT:-}" ] && optional+=(--input "cook_placement=$LOOP_COOK_PLACEMENT")
[ -n "${LOOP_CORPUS:-}" ] && optional+=(--input "corpus=$LOOP_CORPUS")
[ -n "${LOOP_CORPUS_SITES:-}" ] && optional+=(--input "corpus_sites=$LOOP_CORPUS_SITES")
[ -n "${LOOP_WP_VERSION:-}" ] && optional+=(--input "wp_version=$LOOP_WP_VERSION")
[ -n "${LOOP_NOTIFICATION_TRANSPORT:-}" ] && optional+=(--notification-transport "$LOOP_NOTIFICATION_TRANSPORT" --notification-route "${LOOP_NOTIFICATION_ROUTE:?set LOOP_NOTIFICATION_ROUTE with LOOP_NOTIFICATION_TRANSPORT}")
# loop.json admits these, and Homeboy refuses a declared name that is unset.
# Empty means the default (studio.sh): the pin's Studio CLI and the shared home.
export IMPORT_LOOP_STUDIO=${IMPORT_LOOP_STUDIO-} IMPORT_LOOP_STUDIO_HOME=${IMPORT_LOOP_STUDIO_HOME-}
definition="$runs/$slug-loop.json"
cp "$here/loop.json" "$definition.tmp.$$"
mv -f "$definition.tmp.$$" "$definition"
echo "import loop: $label as $slug in $runs, tools following $ref" >&2
exec homeboy workflow run "$definition" --input "definition=$definition" \
  --input "url=$url" --input "slug=$slug" --input "loop_dir=$here" --input "tools_repo=$repo" --input "tools_ref=$ref" --input "runs_dir=$runs" \
  --input "blocks_engine=$be" --input "cook_model=$LOOP_COOK_MODEL" ${optional[@]+"${optional[@]}"} "$@"
