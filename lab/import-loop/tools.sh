#!/usr/bin/env bash
# Loop step: pin the loop's tools at the current commit of a ref, so a running
# chain picks up merged tool changes on its next pass instead of being
# relaunched. Each commit's tools live in a detached worktree at
# <runs>/loops/<commit> that nothing changes afterwards, and dependencies are
# installed once per lockfile. A commit is pinned once for every chain.
#
# Usage: tools.sh <checkout> <ref> <runs dir> [<definition>]   (ref: a branch such as origin/main, or a commit)
# Writes {"dir": "<pinned>/<loop dir>", "commit": "<sha>"}. The loop directory is
# looked up in the pinned commit, so a running chain, whose own tools.sh is an
# older pin, follows the loop when a commit moves it.
#
# <definition> is the chain's own definition file (run.sh). The pass runs what it
# holds now, and Homeboy reads it again for the next pass. When loop.json on the
# ref differs, this pass pins the newest commit on the ref that still has its
# definition, and the file moves to the ref's loop.json for the next pass. A
# change Homeboy would not admit in a running chain leaves the file as it is.
# Either way the output adds "definition": {"commit": "<ref's sha>",
# "next_pass": <whether the next pass runs it>, "reason": "..."}.
#
# Every loop site is a Studio site: the current Studio nightly CLI is
# installed (studio-install.sh) once per nightly ID under
# <runs>/loops/studio-nightly-YYYY.MM.N and linked as the pin's .studio-cli, which
# studio.sh runs. IMPORT_LOOP_STUDIO (a Studio CLI the caller supplies) skips the
# install.
set -euo pipefail
# shellcheck source=lab/import-loop/git-network.sh
. "$(dirname "$0")/git-network.sh"
repo=$1; ref=$2; runs=$3; definition=${4:-}
mkdir -p "$runs/loops"
git_network -C "$repo" fetch -q origin
commit=$(git -C "$repo" rev-parse --verify "$ref^{commit}")
loop_dir() { git -C "$repo" ls-tree -r --name-only "$1" | sed -n 's#/tools\.sh$##p' | while read -r d; do git -C "$repo" cat-file -e "$1:$d/loop.json" 2> /dev/null && echo "$d"; done | head -n1; }
# A commit's loop.json, and its parsed content in one comparable form.
loop_json() { git -C "$repo" show "$1:$(loop_dir "$1")/loop.json"; }
parsed() { loop_json "$1" 2> /dev/null | jq -ceS . 2> /dev/null; }
# What in definition $2 ends a chain that runs $1 when Homeboy admits its next
# pass: only a launch admits an environment, a program, a first Homeboy step or
# a required input. Empty when nothing does.
refusal() {
  jq -nr --argjson own "$1" --argjson new "$2" '
    def programs: [.steps[]?.exec.program // empty | select(startswith("/") | not)];
    def homeboy: any(.steps[]?; .cook or .homeboy);
    def required: [.inputs // {} | to_entries[] | select(.value.required and .value.default == null) | .key];
    (($new | programs) - ($own | programs)) as $programs
    | (($new | required) - ($own.inputs // {} | keys)) as $required
    | if $new.env != $own.env then "another environment"
      elif $programs != [] then "program \($programs | unique | join(", "))"
      elif ($new | homeboy) and ($own | homeboy | not) then "Homeboy steps"
      elif $required != [] then "required input \($required | join(", "))"
      else "" end'
}
changed='' adopt=false reason=''
# A ref that is a commit holds the tools itself.
if [ -n "$definition" ] && [[ $commit != "$ref"* ]]; then
  own=$(jq -ceS . "$definition")
  new=$(parsed "$commit") || new=
  if [ "$own" != "$new" ]; then
    changed=$commit
    if [ -z "$new" ]; then refused='no readable definition'; else refused=$(refusal "$own" "$new"); fi
    # The newest commit with this definition is the parent of one that changed it.
    while read -r change; do
      if [ "$(parsed "$change^")" = "$own" ]; then commit=$(git -C "$repo" rev-parse "$change^"); break; fi
    done < <(git -C "$repo" log --first-parent --format=%H "$changed" -- ':(top,glob)**/loop.json')
    if [ "$commit" != "$changed" ]; then reason="loop.json changed on $ref: this pass keeps its definition and the newest tools that match it"
    else reason="loop.json on $ref differs and no commit there has this pass's definition: this pass uses the ref's tools"; fi
    if [ -z "$refused" ]; then adopt=true; reason+="; the next pass runs the new definition"
    else reason+="; the new definition has $refused, which Homeboy does not admit in a running chain, so the next pass keeps this one until a new launch"; fi
    echo "tools.sh: $reason" >&2
  fi
fi
# Writes the step's output ($1: the pin). The definition file moves last, by
# rename: a pin that fails is retried, and must still find the pass's own.
finish() {
  # Not `> /dev/stdout`: that cannot be opened when stdout is a socket.
  jq -n --argjson pin "$1" --arg commit "$changed" --argjson next_pass "$adopt" --arg reason "$reason" \
    '$pin + if $commit == "" then {} else {definition: {commit: $commit, next_pass: $next_pass, reason: $reason}} end' |
    if [ -n "${HOMEBOY_STEP_OUTPUT:-}" ]; then cat > "$HOMEBOY_STEP_OUTPUT"; else cat; fi
  if [ "$adopt" = true ]; then
    loop_json "$changed" > "$definition.tmp.$$"
    mv -f "$definition.tmp.$$" "$definition"
  fi
}
pinned="$runs/loops/$commit"
# Chains pin concurrently: each builds under its own name and the first to
# finish renames it into place; the others discard theirs. rename(2) onto a
# directory another chain already installed fails, where mv would move into it.
rename() { node -e 'require("fs").renameSync(process.argv[1], process.argv[2])' "$1" "$2" 2> /dev/null; }
if [ ! -d "$pinned" ]; then
  tmp="$pinned.tmp.$$"
  trap '[ -d "$tmp" ] && git -C "$repo" worktree remove --force "$tmp"' EXIT
  git -C "$repo" worktree add -q --detach "$tmp" "$commit"
  # A commit can track its own node_modules entry (a stray symlink once landed
  # on main); the shared dependencies below replace it.
  rm -rf "$tmp/node_modules"
  # Shared per lockfile. The directory must be named node_modules: Node
  # resolves a package's own imports from its real path's node_modules.
  deps="$runs/loops/deps-$(git -C "$repo" rev-parse "$commit:package-lock.json")"
  if [ ! -d "$deps/node_modules" ]; then
    (cd "$tmp" && npm ci --silent)
    mkdir -p "$deps"
    rename "$tmp/node_modules" "$deps/node_modules" || rm -rf "$tmp/node_modules"
  fi
  ln -s "$deps/node_modules" "$tmp/node_modules"
  rename "$tmp" "$pinned" && git -C "$repo" worktree repair "$pinned" 2> /dev/null
fi
loop=$(loop_dir "$commit")
[ -n "$loop" ] || { echo "tools.sh: no import loop (tools.sh with loop.json) in $commit" >&2; exit 1; }
# Callers run an older tools.sh (a chain's previous pin, a cadence's checkout):
# the pinned commit's own tools.sh finishes the pin, so what a commit adds to
# its pin (its Studio CLI) is installed by the first caller that pins it. It gets
# the chosen commit and no definition, so it cannot choose another.
own_tools="$pinned/$loop/tools.sh"
if [ -z "${IMPORT_LOOP_TOOLS_PINNED:-}" ] && ! cmp -s "$0" "$own_tools"; then
  pin=$(HOMEBOY_STEP_OUTPUT='' IMPORT_LOOP_TOOLS_PINNED=1 bash "$own_tools" "$repo" "$commit" "$runs")
  finish "$pin"
  exit
fi
# The pin's Studio CLI: the current Studio nightly when the pin is made, kept for
# the pin's life. Shared per nightly ID, installed as dependencies are. A nightly that
# cannot be installed fails the pin; the next pass tries again.
if [ -z "${IMPORT_LOOP_STUDIO:-}" ]; then
  if [ ! -e "$pinned/.studio-cli/node_modules/wp-studio/dist/cli/main.mjs" ]; then
    nightly=$(bash "$pinned/$loop/studio-install.sh" --latest-with-id)
    IFS=$'\t' read -r archive id <<< "$nightly"
    studio="$runs/loops/studio-nightly-$id"
    if [ ! -e "$studio/node_modules/wp-studio/dist/cli/main.mjs" ]; then
      staged="$studio.tmp.$$"
      bash "$pinned/$loop/studio-install.sh" "$staged" "$archive" || { rm -rf "$staged"; exit 1; }
      rename "$staged" "$studio" || rm -rf "$staged"
    fi
    ln -sfn "$studio" "$pinned/.studio-cli"
  fi
  # In use, like the pin below: an install ages from its last pass.
  touch "$pinned/.studio-cli/"
fi
# A pass outlives no workflow's 36h deadline, so a pin no pass has used for two
# days serves no chain: remove it.
touch "$pinned"
find "$runs/loops" -mindepth 1 -maxdepth 1 -type d -name '[0-9a-f]*' ! -name 'deps-*' ! -name '*.tmp.*' -mtime +2 -print | while read -r stale; do
  git -C "$repo" worktree remove --force "$stale" 2> /dev/null || rm -rf "$stale"
done
# A nightly appears daily: remove the installs no remaining pin links to, by the
# same age. A running Cook may still be copying a recent one.
find "$runs/loops" -mindepth 1 -maxdepth 1 -type d -name 'studio-*' -mtime +2 -print | while read -r stale; do
  for link in "$runs/loops"/*/.studio-cli; do [ "$link" -ef "$stale" ] && continue 2; done
  rm -rf "$stale"
done
finish "$(jq -n --arg dir "$pinned/$loop" --arg commit "$commit" '{dir:$dir, commit:$commit}')"
