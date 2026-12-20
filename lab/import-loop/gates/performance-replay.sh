#!/usr/bin/env bash
# Compare one retained phase with two engines using the same driver and inputs.
# Usage: performance-replay.sh <target.json> <run> <base-transformer> <candidate-transformer>
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
target=$1 run=$2 base=$3
engines=("$3" "$4")
sides=(base candidate)
scratch=$(mktemp -d)
studio() { bash "$here/../studio.sh" "$@"; }
cleanup() {
  for side in "${sides[@]}"; do
    if [ -d "$scratch/$side-site" ]; then studio site delete --path "$scratch/$side-site" --no-files >/dev/null 2>&1 || true; fi
  done
  chmod -R u+w "$scratch"; rm -rf "$scratch"
}
trap cleanup EXIT
mode=$(jq -er '.mode | select(. == "page" or . == "compose")' "$target")
for i in "${!sides[@]}"; do
  side=${sides[i]}
  overlay=''
  if [ "$side" = candidate ]; then overlay=${SSI_CANDIDATE:-}; fi
  SSI_SOURCE="$overlay" bash "$here/stage-importer.sh" "${engines[i]}" "$scratch/$side"
done
if [ "$mode" = page ]; then
  node "$here/../performance-replay.mjs" benchmark "$base/tools/benchmarks/compile-page-steps.php" "$scratch/bench.php"
  export IMPORT_LOOP_PREPARED_PAGE="$here/prepared-page.php"
  page=$(jq -er .page "$target")
else
  import_id=$(jq -er '.payload.import_id | select(test("^[a-f0-9]{64}$"))' "$run/run.json")
  for side in "${sides[@]}"; do
    site="$scratch/$side-site"
    studio site create --path "$site" --start=false --skip-browser --skip-log-details >&2
    bash "$here/../no-auto-updates.sh" "$site"
    content="$site/wp-content"
    checkpoints="$content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-$import_id"
    plugin="$content/plugins/static-site-importer"
    mkdir -p "$checkpoints"
    cp -R "$run/." "$checkpoints"; chmod -R u+w "$checkpoints"
    mv "$scratch/$side/static-site-importer" "$plugin"
    cp "$here/compose-measure.php" "$content/mu-plugins/compose-measure.php"
    studio wp --path="$site" plugin activate static-site-importer >&2
  done
fi
replay() {
  local side=$1 site="$scratch/$1-site"
  echo "import-loop-performance: replay $side ($mode)" >&2
  if [ "$mode" = page ]; then
    IMPORT_LOOP_AUTOLOAD="$scratch/$side/static-site-importer/vendor/autoload.php" COMPILE_STEPS_SAMPLE='' \
      php -d memory_limit=2G "$scratch/bench.php" "$run" "$page" > "$scratch/$side.json"
  else
    studio wp --path="$site" static-site-importer recompose --import-id="$import_id" --output="$scratch/$side-plan.json" >&2
    node -e 'const fs = require("fs"); const [report, plan] = process.argv.slice(1); console.log(JSON.stringify({ ...JSON.parse(fs.readFileSync(report)), sha256: require("crypto").createHash("sha256").update(fs.readFileSync(plan)).digest("hex") }));' \
      "$site/wp-content/mu-plugins/compose-measure.json" "$scratch/$side-plan.json" > "$scratch/$side.json"
  fi
}
# Start the two isolated processes together, after both environments are ready.
replay base & base_pid=$!
replay candidate & candidate_pid=$!
status=0
wait "$base_pid" || status=1
wait "$candidate_pid" || status=1
[ "$status" = 0 ] || exit 2
node "$here/../performance-replay.mjs" compare "$target" "$scratch/base.json" "$scratch/candidate.json"
