#!/usr/bin/env bash
# Scores the sites in Blocks Engine's fixtures/generated-sites with the newest
# released importer and the engine it ships, then compares with the scores of the
# version before. The checkouts and scores stay in <dir>.
#   score-released.sh <dir> <wp-codebox-bin> [pause-while]
set -euo pipefail
dir=$1 codebox=$2 pause=${3:-}
tools=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$dir/scores"
cd "$dir"
for repo in static-site-importer blocks-engine; do
  [ -d "$repo" ] || git clone -q --filter=blob:none "https://github.com/Automattic/$repo" "$repo"
  git -C "$repo" fetch -q --tags origin
done
release=$(git -C static-site-importer tag -l 'v*' --sort=-v:refname | head -1)
git -C static-site-importer checkout -q --force "$release"
(cd static-site-importer && npm ci --silent --no-audit --no-fund --ignore-scripts && composer install -q --no-interaction)
engine=$(jq -r '.packages[] | select(.name == "automattic/blocks-engine-php-transformer") | .version' static-site-importer/composer.lock)
git -C blocks-engine checkout -q --force "php-transformer-$engine"
# The sites are those of today's trunk, so both versions meet the same ones.
rm -rf sites && mkdir sites
git -C blocks-engine archive origin/trunk fixtures/generated-sites | tar x -C sites --strip-components=2
echo "importer $release, engine $engine"
previous=$(ls -t scores/*.jsonl 2>/dev/null | grep -v "/$(git -C static-site-importer rev-parse --short=12 HEAD)+" | head -1 || true)
node "$tools/score-sites.mjs" --sites "$dir/sites" --importer "$dir/static-site-importer" --engine "$dir/blocks-engine" --wp-codebox-bin "$codebox" --out "$dir/scores" ${pause:+--pause-while "$pause"}
current=$(ls -t scores/*.jsonl | head -1)
[ -z "$previous" ] || node "$tools/score-sites.mjs" --compare "$previous" "$current"
