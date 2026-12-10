#!/usr/bin/env bash
# Write <path>... of commit <rev> merged onto commit <onto> to <out>, the way
# the change would ship, without touching any worktree or index. Fetches <onto>
# when it is not yet local. Exit 3 when the merge conflicts.
# Usage: merge-onto.sh <git dir> <onto> <rev> <out> <path>...
set -euo pipefail
# shellcheck source=lab/import-loop/git-network.sh
. "$(dirname "$0")/../git-network.sh"
repo=$1; onto=$2; rev=$3; out=$4; shift 4
git -C "$repo" cat-file -e "$onto^{commit}" 2>/dev/null || git_network -C "$repo" fetch -q origin "$onto"
if ! merged=$(git -C "$repo" merge-tree --write-tree --name-only --no-messages "$onto" "$rev"); then
  files=$(tail -n +2 <<<"$merged" | sort -u | paste -sd, -)
  echo "import_failed: head conflicts with ${onto:0:8} in ${files}: merge ${onto} into the branch and resolve them" >&2; exit 3
fi
tree=${merged%%$'\n'*}
if [ -n "${IMPORT_LOOP_MERGED_TREE_FILE:-}" ]; then printf '%s\n' "$tree" > "$IMPORT_LOOP_MERGED_TREE_FILE"; fi
mkdir -p "$out"
lab=0
for p in "$@"; do [[ $p == lab || $p == lab/* ]] && lab=1; done
if [[ $lab == 1 ]]; then
  # The release archive deliberately export-ignores lab/, so the loop tools
  # (repos.json tools.paths) are read from the merged tree through a private
  # index instead, without touching either checkout.
  prefix=$(cd "$out" && pwd)/
  index=$(mktemp -d)
  trap 'rm -rf "$index"' EXIT
  export GIT_INDEX_FILE="$index/index"
  git -C "$repo" read-tree "$tree"
  git -C "$repo" ls-files -z -- "$@" | git -C "$repo" checkout-index --prefix="$prefix" --stdin -z
else
  git -C "$repo" archive "$tree" "$@" | tar -x -C "$out"
fi
