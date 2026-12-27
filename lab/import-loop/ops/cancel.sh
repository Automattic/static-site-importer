#!/usr/bin/env bash
# Cancel a running import-loop chain and record the intervention in the
# interventions ledger (<runs>/interventions.jsonl).
#
#   ops/cancel.sh <chain slug | any workflow instance in the chain> [reason ...]
#
# A slug resolves to its last scored pass's instance
# (`<runs>/<slug>-scoreboard.jsonl`). From there the script follows child links
# to the newest instance (each pass hands off to the next) and cancels it with
# `homeboy workflow cancel`, which stops every step it runs. It refuses when the
# newest instance already ended: a cancellation that changes nothing is not an
# intervention. Every line is `by: "human"`. Configuration comes from the
# environment, then the operator's env file (ops/env.sh): LOOP_RUNS_DIR
# (default ~/loop-runs) holds the ledger and the scoreboards.
set -euo pipefail
# shellcheck source=lab/import-loop/ops/env.sh
. "$(dirname "$0")/env.sh"
# shellcheck source=lab/import-loop/ops/homeboy.sh
. "$(dirname "$0")/homeboy.sh"
[ $# -ge 1 ] || { echo "usage: cancel.sh <chain slug | workflow instance> [reason ...]" >&2; exit 2; }
runs=${LOOP_RUNS_DIR:-$HOME/loop-runs}
arg=$1; shift
instance=$arg
if [ "${arg#wf-}" = "$arg" ]; then
  board="$runs/$arg-scoreboard.jsonl"
  [ -f "$board" ] || { echo "cancel.sh: no scoreboard for chain '$arg' in $runs; pass one of its workflow instances" >&2; exit 2; }
  instance=$(tail -n 1 "$board" | jq -er '.instance') || { echo "cancel.sh: $arg's last scored pass names no instance" >&2; exit 2; }
fi
show() {
  local out
  out=$(checked_homeboy runs show "$1") || return "$?"
  jq -c '.data | {children, status, slug: .inputs.slug}' <<<"$out"
}
run=$(show "$instance")
while child=$(jq -er '.children[-1] // empty' <<<"$run"); do instance=$child; run=$(show "$instance"); done
slug=$(jq -er '.slug' <<<"$run")
status=$(jq -r '.status' <<<"$run")
case $status in
  succeeded | failed | cancelled | budget_exhausted) echo "cancel.sh: $slug's newest instance $instance already ended ($status)" >&2; exit 1 ;;
esac
checked_homeboy workflow cancel "$instance" >/dev/null
mkdir -p "$runs"
jq -cn --arg at "$(date -u +%Y-%m-%dT%H:%M:%SZ)" --arg slug "$slug" --arg instance "$instance" --arg reason "$*" \
  '{at: $at, action: "cancel", slug: $slug, instance: $instance, by: "human"} + (if $reason == "" then {} else {reason: $reason} end)' \
  >> "$runs/interventions.jsonl"
echo "cancelled $slug: $instance"
