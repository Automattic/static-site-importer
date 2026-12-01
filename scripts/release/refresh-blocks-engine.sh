#!/usr/bin/env bash
set -euo pipefail

# SSI resolves its own Blocks Engine dependency freshness. It is never told
# about a new upstream release — Blocks Engine does not notify this
# repository, and this repository does not accept an external payload
# describing what to pin. Composer discovery, availability checks, lock
# regeneration, and rollback are all owned by the WordPress extension's
# `release.update_dependency` action; this script only supplies the
# coordinates for the two Blocks Engine packages SSI depends on.
#
# Each action writes through a temp directory and only replaces the manifests
# after a successful solve and verification. If either action fails, the
# workflow stops without committing, even if the first action succeeded.

invoke() {
  local action_payload
  action_payload="$(jq -c --arg path "$(pwd)" '.release.local_path = $path' <<<"${1}")"
  homeboy extension action wordpress release.update_dependency --payload "${action_payload}"
}

# Figma transformer is an inline monorepo-archive package, so it still needs
# exact upstream tag and commit coordinates.
resolve_coordinates() {
  local coordinates
  coordinates="$(homeboy release resolve https://github.com/Automattic/blocks-engine.git --prefix "${1}")"
  jq -cer '.data // .result.data // empty' <<<"${coordinates}"
}

dry_run() {
  if [[ "${HOMEBOY_DRY_RUN:-false}" == "true" ]]; then
    jq -c '.dependency.mode = "dry-run"' <<<"${1}"
  else
    printf '%s\n' "${1}"
  fi
}

# Composer resolves the latest stable release within the declared caret range
# without rewriting it. The lock points at the subtree mirror, not the monorepo.
php_payload='{"release":{"component_id":"static-site-importer"},"dependency":{"package":"automattic/blocks-engine-php-transformer","version":"latest","expected_source":"https://github.com/Automattic/blocks-engine-php-transformer.git"}}'
invoke "$(dry_run "${php_payload}")"

# automattic/blocks-engine-figma-transformer is an inline monorepo-archive
# package (Composer type: "package", not a registry entry), so the archive is
# pinned to the exact monorepo tag and commit.
figma="$(resolve_coordinates figma-transformer)"
figma_payload="$(jq -cn \
  --arg version "$(jq -r '.version' <<<"${figma}")" \
  --arg tag "$(jq -r '.tag' <<<"${figma}")" \
  --arg sha "$(jq -r '.commit' <<<"${figma}")" \
  '{release:{component_id:"static-site-importer"},dependency:{package:"automattic/blocks-engine-figma-transformer",version:$version,tag:$tag,sha:$sha,expected_source:"https://github.com/Automattic/blocks-engine.git",expected_source_sha:$sha}}')"
invoke "$(dry_run "${figma_payload}")"
