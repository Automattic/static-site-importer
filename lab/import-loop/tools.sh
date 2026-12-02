#!/usr/bin/env bash
# Loop step: pin the loop's tools at the current commit of a ref, so a running
# chain picks up merged tool changes on its next pass instead of being
# relaunched. Each commit's tools live in a detached worktree at
# <runs>/loops/<commit> that nothing changes afterwards, and dependencies are
# installed once per lockfile. A commit is pinned once for every chain.
#
# Usage: tools.sh <checkout> <ref> <runs dir>   (ref: a branch such as origin/main, or a commit)
# Writes {"dir": "<pinned>/<loop dir>", "commit": "<sha>"}. The loop directory is
# looked up in the pinned commit, so a running chain, whose own tools.sh is an
# older pin, follows the loop when a commit moves it.
#
# Every loop site is a Studio site: the latest wp-studio release is installed
# once per version under <runs>/loops/studio-<version> and linked as the pin's
# .studio-cli, which studio.sh runs. IMPORT_LOOP_STUDIO (a Studio CLI the
# caller supplies) skips the install.
set -euo pipefail
repo=$1; ref=$2; runs=$3
mkdir -p "$runs/loops"
# Concurrent fetches into one checkout race on its ref locks: retry.
for try in 1 2 3 4 5; do git -C "$repo" fetch -q origin 2> /dev/null && break; [ $try = 5 ] && git -C "$repo" fetch -q origin; sleep $((RANDOM % 5 + 1)); done
commit=$(git -C "$repo" rev-parse --verify "$ref^{commit}")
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
loop=$(git -C "$repo" ls-tree -r --name-only "$commit" | sed -n 's#/tools\.sh$##p' | while read -r d; do git -C "$repo" cat-file -e "$commit:$d/loop.json" 2> /dev/null && echo "$d"; done | head -n1)
[ -n "$loop" ] || { echo "tools.sh: no import loop (tools.sh with loop.json) in $commit" >&2; exit 1; }
# Callers run an older tools.sh (a chain's previous pin, a cadence's checkout):
# the pinned commit's own tools.sh finishes the pin, so what a commit adds to
# its pin (its Studio CLI) is installed by the first caller that pins it.
own="$pinned/$loop/tools.sh"
if [ -z "${IMPORT_LOOP_TOOLS_PINNED:-}" ] && ! cmp -s "$0" "$own"; then
  IMPORT_LOOP_TOOLS_PINNED=1 exec bash "$own" "$repo" "$commit" "$runs"
fi
# The pin's Studio CLI: the newest wp-studio release when the pin is made, kept
# for the pin's life. Shared per version, installed as dependencies are.
# Triage hands the install to Cook as a gate input, which must hold only regular
# files and directories: --no-bin-links leaves out node_modules/.bin symlinks
# (studio.sh runs main.mjs directly). The -nb directory name keeps an earlier
# install that has them from being reused.
if [ -z "${IMPORT_LOOP_STUDIO:-}" ] && [ ! -e "$pinned/.studio-cli/node_modules/wp-studio/dist/cli/main.mjs" ]; then
  version=$(npm view wp-studio version)
  studio="$runs/loops/studio-$version-nb"
  if [ ! -e "$studio/node_modules/wp-studio/dist/cli/main.mjs" ]; then
    staged="$studio.tmp.$$"
    npm install --silent --no-audit --no-fund --no-bin-links --prefix "$staged" "wp-studio@$version" || { rm -rf "$staged"; exit 1; }
    rename "$staged" "$studio" || rm -rf "$staged"
  fi
  ln -sfn "$studio" "$pinned/.studio-cli"
fi
# A pass outlives no workflow's 36h deadline, so a pin no pass has used for two
# days serves no chain: remove it.
touch "$pinned"
find "$runs/loops" -mindepth 1 -maxdepth 1 -type d -name '[0-9a-f]*' ! -name 'deps-*' ! -name '*.tmp.*' -mtime +2 -print | while read -r stale; do
  git -C "$repo" worktree remove --force "$stale" 2> /dev/null || rm -rf "$stale"
done
# Not `> /dev/stdout`: that cannot be opened when stdout is a socket.
jq -n --arg dir "$pinned/$loop" --arg commit "$commit" '{dir:$dir, commit:$commit}' |
  if [ -n "${HOMEBOY_STEP_OUTPUT:-}" ]; then cat > "$HOMEBOY_STEP_OUTPUT"; else cat; fi
