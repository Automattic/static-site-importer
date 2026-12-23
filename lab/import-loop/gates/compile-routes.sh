#!/usr/bin/env bash
# Compile routes of a retained import with another php-transformer, and compare
# them with the output that import kept. No WordPress site is needed.
#
# Usage: compile-routes.sh [--prepare] <retained run> <php-transformer> <out> <route>...
#   <retained run>  a completed import's .ssi-artifact-run-* directory
#                   (retain_replay); it is only read
#   <route>         a source route (/about/) or a page id (website/about/index.html)
#   --prepare       redo the shared preparation with this transformer. Without it
#                   the retained plan is reused, and a change to that stage does
#                   not show.
# Env: SSI_ZIP (Static Site Importer release zip), COMPILE_ROUTES_JOBS (pages
#      compiled at once, by default 4 or the processor count if that is lower)
#
# Writes <out>/<page id>/{trunk,candidate}/ with blocks.html, styles/,
# diagnostics.json and facts.json (what else the page hands to composition),
# <out>/<page id>/changes.diff, and <out>/summary.json, which it also prints
# after one line on the shared plan. Exits non-zero when a route has no result.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
prepare=0
if [ "${1:-}" = --prepare ]; then prepare=1; shift; fi
[ $# -ge 4 ] || { sed -n 's/^# \(Usage: .*\)/\1/p' "$0" >&2; exit 2; }
run=$(cd "$1" && pwd -P); transformer=$(cd "$2" && pwd -P)
out=$(realpath -m "$3"); shift 3
case "$out/" in "$run"/*) echo 'compile-routes: the output directory is inside the retained run' >&2; exit 2 ;; esac
scratch=$(mktemp -d)
cleanup() {
  trap - EXIT; trap '' INT TERM HUP
  local pids; pids=$(jobs -pr)
  # shellcheck disable=SC2086 # One word per process.
  if [ -n "$pids" ]; then kill $pids 2> /dev/null || true; wait 2> /dev/null || true; fi
  chmod -R u+w "$scratch" 2> /dev/null || true; rm -rf "$scratch"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM HUP

listed=$(node "$here/../compile-routes.mjs" pages "$run" "$@")
mapfile -t pages <<< "$listed"
# In the background, so a signal stops the wait and cleanup stops the child.
bash "$here/stage-importer.sh" "$transformer" "$scratch/importer" & wait $!
node "$here/../performance-replay.mjs" benchmark "$transformer/tools/benchmarks/compile-page-steps.php" "$scratch/bench.php" \
  "import_loop_write_route(\$receipts[\$argv[2]], getenv('IMPORT_LOOP_ROUTE_OUT') . '/candidate');"
export IMPORT_LOOP_AUTOLOAD="$scratch/importer/static-site-importer/vendor/autoload.php"
export IMPORT_LOOP_PREPARED_PAGE="$here/route-output.php" IMPORT_LOOP_RETAINED_RUN="$run" COMPILE_STEPS_SAMPLE=''
php=(php -d display_errors=stderr -d log_errors=0)

plan=$run shared=reused
if [ "$prepare" = 1 ]; then
  "${php[@]}" -d memory_limit=-1 "$here/prepare-run.php" "$IMPORT_LOOP_AUTOLOAD" "$run" "$scratch/run" "${pages[@]}" > "$scratch/prepared" & wait $!
  plan="$scratch/run" shared="prepared again, $(< "$scratch/prepared")"
  echo "shared plan: $shared with this transformer"
else
  echo 'shared plan: reused from the retained run; a change to the shared preparation does not show here (--prepare redoes it)'
fi

jobs=${COMPILE_ROUTES_JOBS:-$(n=$(getconf _NPROCESSORS_ONLN); echo $((n < 4 ? n : 4)))}
compile() {
  local status=0
  IMPORT_LOOP_ROUTE_OUT="$out/${pages[$1]}" "${php[@]}" -d memory_limit=2G "$scratch/bench.php" "$plan" "${pages[$1]}" \
    > "$scratch/$1.stdout" 2> "$scratch/$1.stderr" & php_pid=$!
  trap 'kill "$php_pid" 2> /dev/null; wait "$php_pid" 2> /dev/null; exit 143' TERM
  wait "$php_pid" || status=$?
  echo "$status" > "$scratch/$1.status"
}
for i in "${!pages[@]}"; do
  rm -rf "${out:?}/${pages[i]}"; mkdir -p "$out/${pages[i]}"
  while [ "$(jobs -pr | wc -l)" -ge "$jobs" ]; do wait -n; done
  compile "$i" &
done
wait
node "$here/../compile-routes.mjs" summary "$out" "$scratch" "$shared" "${pages[@]}"
