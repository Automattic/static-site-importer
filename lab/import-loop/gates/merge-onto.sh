#!/usr/bin/env bash
# Write <path>... of commit <onto> with the own change of commit <rev> to <out>,
# without touching any worktree, index or ref. Fetches <onto> when it is not yet
# local. The own change is the difference from the newest trunk commit <rev>
# contains, so trunk commits made after <onto> are not judged with it. When that
# difference does not apply to <onto> alone, all of <rev> is merged, and one line
# on stderr counts the trunk commits that includes. Exit 3 when that conflicts.
# IMPORT_LOOP_TRUNK_BRANCH names the trunk branch on origin (repos.json
# `branch`); it is required unless <rev> is <onto>. IMPORT_LOOP_OWN_TESTS_FILE,
# when set, receives a NUL-separated list of test paths in the own diff.
# Usage: merge-onto.sh <git dir> <onto> <rev> <out> <path>...
set -euo pipefail
# shellcheck source=lab/import-loop/git-network.sh
. "$(dirname "$0")/../git-network.sh"
repo=$1; onto=$2; rev=$3; out=$4; shift 4
git -C "$repo" cat-file -e "$onto^{commit}" 2>/dev/null || git_network -C "$repo" fetch -q origin "$onto"
merge() { git -C "$repo" merge-tree --write-tree --name-only --no-messages "$@" "$onto" "$rev"; }
say() { echo "merge-onto: $*" >&2; }
# The trunk commits known here, one per line. Origin is asked each time: with a
# stale tracking ref, newer trunk commits would pass for the candidate's own.
trunk_tips() {
  local branch=$1 tracking tip
  tracking=$(git -C "$repo" rev-parse -q --verify "refs/remotes/origin/$branch^{commit}") || tracking=
  if tip=$(git_network -C "$repo" ls-remote --exit-code origin "refs/heads/$branch") && tip=${tip%%[[:space:]]*} &&
    { git -C "$repo" cat-file -e "$tip^{commit}" 2>/dev/null || git_network -C "$repo" fetch -q --no-write-fetch-head origin "$tip"; }; then
    echo "$tip"
  elif [ -n "$tracking" ]; then
    say "cannot read $branch from origin; using the local origin/$branch at ${tracking:0:8}, and any newer trunk commit in the candidate counts as its own change"
  else
    say "cannot find trunk: no $branch on origin and no local origin/$branch"; return 1
  fi
  if [ -n "$tracking" ]; then echo "$tracking"; fi
}
merged=; base=$onto
if [ "$rev" != "$onto" ]; then
  tips=$(trunk_tips "${IMPORT_LOOP_TRUNK_BRANCH:?merge-onto needs the trunk branch name}")
  # shellcheck disable=SC2086 # one argument per commit
  base=$(git -C "$repo" merge-base "$rev" $tips) || base=
  newer=0
  if [ -n "$base" ]; then newer=$(git -C "$repo" rev-list --count "$base" "^$onto"); fi
  if [ "$newer" -gt 0 ]; then
    status=1; why="is already on trunk"
    # A commit that is on trunk itself has no own change to separate.
    if [ "$base" != "$(git -C "$repo" rev-parse "$rev^{commit}")" ]; then
      status=0; why="has an own change that does not apply to ${onto:0:8} alone"
      merged=$(merge --merge-base="$base") || status=$?
    fi
    if [ "$status" -gt 1 ]; then exit 1; fi
    if [ "$status" -eq 1 ]; then
      merged=
      say "the candidate $why; merged whole, with $newer newer trunk commit(s) up to ${base:0:8}"
    fi
  fi
fi
if [ -z "$merged" ] && ! merged=$(merge); then
  files=$(tail -n +2 <<<"$merged" | sort -u | paste -sd, -)
  echo "import_failed: head conflicts with ${onto:0:8} in ${files}: merge ${onto} into the branch and resolve them" >&2; exit 3
fi
tree=${merged%%$'\n'*}
if [ -n "${IMPORT_LOOP_MERGED_TREE_FILE:-}" ]; then printf '%s\n' "$tree" > "$IMPORT_LOOP_MERGED_TREE_FILE"; fi
if [ -n "${IMPORT_LOOP_OWN_TESTS_FILE:-}" ]; then
  mkdir -p "$(dirname "$IMPORT_LOOP_OWN_TESTS_FILE")"
  if [ -n "$base" ]; then git -C "$repo" diff --no-renames --name-only -z --diff-filter=AM "$base" "$rev" -- '*.test.ts' > "$IMPORT_LOOP_OWN_TESTS_FILE"
  else : > "$IMPORT_LOOP_OWN_TESTS_FILE"; fi
fi
mkdir -p "$out"
# A release archive deliberately export-ignores lab/ and a package's tools/. When
# the caller names either, those are read from the merged tree through a private
# index instead, without touching either checkout: the loop tools (repos.json
# tools.paths) with everything named beside them, a package's tools on their own.
lab=0; archived=(); indexed=()
for p in "$@"; do
  case $p in
    lab | lab/*) lab=1; archived+=("$p") ;;
    */tools | */tools/*) indexed+=("$p") ;;
    *) archived+=("$p") ;;
  esac
done
if [ "$lab" = 1 ]; then indexed=("$@"); archived=(); fi
if [ ${#indexed[@]} -gt 0 ]; then
  prefix=$(cd "$out" && pwd)/
  index=$(mktemp -d)
  trap 'rm -rf "$index"' EXIT
  export GIT_INDEX_FILE="$index/index"
  git -C "$repo" read-tree "$tree"
  git -C "$repo" ls-files -z -- "${indexed[@]}" | git -C "$repo" checkout-index --prefix="$prefix" --stdin -z
fi
if [ ${#archived[@]} -gt 0 ]; then git -C "$repo" archive "$tree" "${archived[@]}" | tar -x -C "$out"; fi
