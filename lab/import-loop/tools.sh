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
# Every loop site is a Studio site: the current Studio nightly CLI is
# installed (studio-install.sh) once per build under
# <runs>/loops/studio-nightly-<build> and linked as the pin's .studio-cli, which
# studio.sh runs. IMPORT_LOOP_STUDIO (a Studio CLI the caller supplies) skips the
# install.
set -euo pipefail
# shellcheck source=lab/import-loop/git-network.sh
. "$(dirname "$0")/git-network.sh"
repo=$1; ref=$2; runs=$3
mkdir -p "$runs/loops"
git_network -C "$repo" fetch -q origin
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
# The pin's Studio CLI: the current Studio nightly when the pin is made, kept for
# the pin's life. Shared per build, installed as dependencies are. A nightly that
# cannot be installed fails the pin; the next pass tries again.
if [ -z "${IMPORT_LOOP_STUDIO:-}" ]; then
  if [ ! -e "$pinned/.studio-cli/node_modules/wp-studio/dist/cli/main.mjs" ]; then
    archive=$(bash "$pinned/$loop/studio-install.sh" --latest)
    build=${archive##*-}
    studio="$runs/loops/studio-nightly-${build%.tgz}"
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
# Not `> /dev/stdout`: that cannot be opened when stdout is a socket.
jq -n --arg dir "$pinned/$loop" --arg commit "$commit" '{dir:$dir, commit:$commit}' |
  if [ -n "${HOMEBOY_STEP_OUTPUT:-}" ]; then cat > "$HOMEBOY_STEP_OUTPUT"; else cat; fi
