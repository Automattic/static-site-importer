#!/usr/bin/env bash
# Push the tested pin commit at HEAD to main.
#
# PRs keep merging while the pins are tested. When main moved, it receives the
# pin commit through a merge, so the commit that was tested keeps its SHA and is
# the one that gets released.
#
# Prints `pushed`, or `superseded` when main changed the pins itself; the run for
# that change then owns the release.
set -euo pipefail

base="$(git rev-parse HEAD^)"
for _ in 1 2 3 4 5; do
  git fetch --quiet origin main
  main="$(git rev-parse FETCH_HEAD)"
  if ! git diff --quiet "${base}" "${main}" -- composer.json composer.lock; then
    echo superseded
    exit 0
  fi
  target="$(git rev-parse HEAD)"
  if [[ "${main}" != "${base}" ]]; then
    tree="$(git merge-tree --write-tree "${main}" "${target}")"
    target="$(git commit-tree "${tree}" -p "${main}" -p "${target}" -m 'Merge refreshed Blocks Engine pins into main')"
  fi
  if git push --quiet origin "${target}:refs/heads/main"; then
    echo pushed
    exit 0
  fi
done
echo 'main kept moving; the refreshed pins were not pushed.' >&2
exit 1
