#!/usr/bin/env bash
# Usage: stage-importer.sh <php-transformer> <unzip-directory>
set -euo pipefail
# One list for both the replay overlay and its shipped-code fingerprint.
engine_paths=(php-transformer.php src resources VERSION composer.json)
if [ "$1" = --engine-paths ]; then
  printf '%s\n' "${engine_paths[@]}"
  exit
fi
mkdir -p "$2"
# The release, with the candidate transformer in its vendor slot. PSR-4 then
# resolves every transformer class from the candidate: drop the classmap
# entries that pin the bundled copy's files.
unzip -q "${SSI_ZIP:?}" -d "$2"
ssi="$2/static-site-importer"
# Overlay the candidate sources (repos.json `candidate.paths`). Keep the
# release vendor unless the candidate supplies different Composer inputs.
if [ -n "${SSI_SOURCE:-}" ]; then
  rebuild_vendor=0
  for entry in "$SSI_SOURCE"/*; do
    name=$(basename "$entry")
    case "$name" in
      composer.json|composer.lock)
        if cmp -s "$entry" "$ssi/$name"; then continue; fi
        rebuild_vendor=1 ;;
    esac
    rm -rf "${ssi:?}/$name"; cp -a "$entry" "$ssi/"
  done
  if [ "$rebuild_vendor" = 1 ]; then
    if [ ! -f "$SSI_SOURCE/composer.json" ] || [ ! -f "$SSI_SOURCE/composer.lock" ]; then
      echo 'Candidate dependency changes require both composer.json and composer.lock' >&2
      exit 1
    fi
    rm -rf "$ssi/vendor"
    # The replay needs the packages, not candidate-supplied Composer hooks.
    (cd "$ssi" && composer install --no-dev --no-interaction --no-progress --no-plugins --no-scripts) >&2
  fi
fi
slot="$ssi/vendor/automattic/blocks-engine-php-transformer"
rm -rf "$slot"; mkdir -p "$slot"
engine_sources=()
for entry in "${engine_paths[@]}"; do engine_sources+=("$1/$entry"); done
cp -a "${engine_sources[@]}" "$slot/"
# `-i.bak` is the in-place form both GNU and BSD (macOS) sed accept.
sed -i.bak '/blocks-engine-php-transformer\/src\//d' "$ssi/vendor/composer/autoload_classmap.php" "$ssi/vendor/composer/autoload_static.php"
rm -f "$ssi/vendor/composer/autoload_classmap.php.bak" "$ssi/vendor/composer/autoload_static.php.bak"
