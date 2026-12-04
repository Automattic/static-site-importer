#!/usr/bin/env bash
# Cancel a running import-loop chain and record the intervention in the
# interventions ledger (<runs>/interventions.jsonl). This replaces the
# operator scripts that lived outside the repository.
#
#   ops/cancel.sh <chain slug | workflow instance> [reason ...]
#
# Resolves the chain from its last scored pass (`<runs>/<slug>-scoreboard.jsonl`,
# or the scoreboard whose last pass recorded the given `wf-…` instance), walks
# to its newest child instance (a retried pass re-parents), and cancels it
# with `homeboy runs cancel`. Refuses when the newest instance already ended:
# a cancellation that changes nothing is not an intervention. Every line is
# `by: "human"`. Configuration comes from the environment with the loop's
# defaults: LOOP_RUNS_DIR (default ~/loop-runs) holds the ledger and the
# scoreboards. No site names or paths are hardcoded.
set -euo pipefail
[ $# -ge 1 ] || { echo "usage: cancel.sh <chain slug | workflow instance> [reason ...]" >&2; exit 2; }
runs=${LOOP_RUNS_DIR:-$HOME/loop-runs}
arg=$1; shift
mkdir -p "$runs"
slug=; instance=
if [ -f "$runs/$arg-scoreboard.jsonl" ]; then
  slug=$arg
  instance=$(tail -n 1 "$runs/$slug-scoreboard.jsonl" | jq -r '.instance // empty')
elif [ "${arg#wf-}" != "$arg" ]; then
  for board in "$runs"/*-scoreboard.jsonl; do
    [ -f "$board" ] || continue
    if [ "$(tail -n 1 "$board" | jq -r '.instance // empty')" = "$arg" ]; then
      slug=$(basename "${board%-scoreboard.jsonl}")
      instance=$arg
      break
    fi
  done
  [ -n "$slug" ] || { echo "cancel.sh: no chain's last scored pass is $arg" >&2; exit 2; }
else
  echo "cancel.sh: no chain '$arg' in $runs" >&2; exit 2
fi
[ -n "$instance" ] || { echo "cancel.sh: $slug's last scored pass has no workflow instance" >&2; exit 2; }
# Walk parent links to the newest child instance.
entities=$(homeboy runs list --kind workflow | jq -c '[.data.entities // [] | .[] | {instance, parent, status}]')
newest=$instance
while child=$(jq -re --arg parent "$newest" 'map(select(.parent == $parent)) | if length > 0 then .[0].instance else empty end' <<<"$entities"); do
  newest=$child
done
status=$(jq -r --arg instance "$newest" 'map(select(.instance == $instance))[0].status // empty' <<<"$entities")
case $status in
  succeeded | failed | cancelled | budget_exhausted) echo "cancel.sh: $slug's newest instance $newest already ended ($status)" >&2; exit 1 ;;
  "") echo "cancel.sh: cannot read $newest's status; refusing" >&2; exit 1 ;;
esac
homeboy runs cancel "$newest" >/dev/null
jq -cn --arg at "$(date -u +%Y-%m-%dT%H:%M:%SZ)" --arg slug "$slug" --arg instance "$newest" --arg reason "$*" \
  '{at: $at, action: "cancel", slug: $slug, instance: (if $instance == "" then null else $instance end), by: "human"}
   | (if $reason == "" then . else . + {reason: $reason} end)' \
  >> "$runs/interventions.jsonl"
echo "cancelled $slug: $newest"
