#!/usr/bin/env bash
# Launch an import-loop chain and record the launch in the interventions
# ledger (<runs>/interventions.jsonl). This replaces the operator scripts that
# lived outside the repository.
#
#   ops/launch.sh [--by supervisor] <site name | url> [slug] [homeboy workflow run options]
#
# The supervisor calls this with `--by supervisor` for its own relaunches;
# every other line is `by: "human"`. Launch refuses while an
# import-findings-loop instance is running (one chain at a time), checks out
# $LOOP_TOOLS_REF (default origin/main) in the checkout this script lives in
# unless it is already there, and starts run.sh with the remaining arguments.
# A start that fails is still recorded, with `instance: null`. Configuration
# comes from the environment, then the operator's env file (ops/env.sh),
# then the loop's defaults: LOOP_RUNS_DIR (default ~/loop-runs) holds the ledger and the runs;
# LOOP_TOOLS_REF is both the ref checked out here and the ref the chain
# follows; run.sh documents the rest (LOOP_COOK_MODEL, LOOP_CORPUS, ...). No
# site names or paths are hardcoded.
set -euo pipefail
# shellcheck source=lab/import-loop/ops/env.sh
. "$(dirname "$0")/env.sh"
by=human
if [ "${1:-}" = --by ]; then
  case "${2:-}" in
    supervisor) by=supervisor ;;
    *) echo "launch.sh: --by takes 'supervisor' (the supervisor's own relaunches); every other line is human" >&2; exit 2 ;;
  esac
  shift 2
fi
[ $# -ge 1 ] || { echo "usage: launch.sh [--by supervisor] <site name | url> [slug] [homeboy workflow run options]" >&2; exit 2; }
here=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=lab/import-loop/ops/homeboy.sh
. "$here/homeboy.sh"
# shellcheck source=lab/import-loop/git-network.sh
. "$here/../git-network.sh"
repo=$(cd "$here/../.." && pwd)
runs=${LOOP_RUNS_DIR:-$HOME/loop-runs}
ref=${LOOP_TOOLS_REF:-origin/main}
mkdir -p "$runs"
# One chain at a time: an import-findings-loop instance that has not reached a
# terminal status is still running.
workflows=$(checked_homeboy runs list --kind workflow)
running=$(jq '[.data.entities // [] | .[]
  | select(.workflow == "import-findings-loop")
  | select(.status != "succeeded" and .status != "failed" and .status != "cancelled" and .status != "budget_exhausted")] | length' <<<"$workflows")
[ "$running" -eq 0 ] || { echo "launch.sh: $running import-findings-loop instance(s) still running; refusing" >&2; exit 1; }
site=$1; shift
if [ "${site#*://}" = "$site" ]; then
  slug=$site
else
  # shellcheck disable=SC2016 # JavaScript template literal, not shell expansion.
  slug=$(node -e 'const u = new URL(process.argv[1]); console.log(`${u.hostname}${u.pathname}`.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-|-$/g, "").slice(0, 60))' "$site")
fi
if [ $# -gt 0 ] && [ "${1#-}" = "$1" ]; then slug=$1; shift; fi
# Run the loop's current tools, like the chain it starts will. A pin or
# checkout already at the ref (the supervisor's, a refetch that found nothing
# new) is not moved, so pins stay immutable in practice.
git_network -C "$repo" fetch -q origin
target=$(git -C "$repo" rev-parse --verify "$ref^{commit}")
if [ "$(git -C "$repo" rev-parse HEAD)" != "$target" ]; then git -C "$repo" checkout -q "$target"; fi
status=0
out=$(bash "$here/../run.sh" "$site" "$slug" "$@") || status=$?
instance=$(printf '%s' "$out" | grep -o 'wf-import-findings-loop-[0-9a-f]\{12\}' | head -1 || true)
jq -cn --arg at "$(date -u +%Y-%m-%dT%H:%M:%SZ)" --arg slug "$slug" --arg instance "$instance" --arg by "$by" \
  '{at: $at, action: "launch", slug: $slug, instance: (if $instance == "" then null else $instance end), by: $by}' \
  >> "$runs/interventions.jsonl"
printf '%s\n' "$out"
[ "$status" -eq 0 ] && [ -n "$instance" ]
