#!/usr/bin/env bash
set -euo pipefail
# Source-only fixture, never wp-load.php and never a developer WordPress install.
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
version=7.2-beta3
revision=716e0856735658fa5a5966a9640674bc72e5a5f0 # WordPress/WordPress $version
destination="$root/vendor/wordpress-core"
if [[ -n "${STATIC_SITE_IMPORTER_WP_ROOT:-}" ]]; then
  test -r "$STATIC_SITE_IMPORTER_WP_ROOT/wp-includes/html-api/class-wp-html-tag-processor.php"
  exit 0
fi
marker="$destination/ssi-fixture-source.txt"
if test -r "$marker" && ! grep -qx "WordPress/WordPress $version $revision" "$marker"; then
  # A fixture this script provisioned at an older pin: replace it.
  rm -rf "$destination"
fi
if test -r "$destination/wp-includes/html-api/class-wp-html-tag-processor.php"; then
  exit 0
fi
test ! -e "$destination" || { printf 'Existing fixture directory is incomplete: %s\n' "$destination" >&2; exit 2; }
test -d "$root/vendor" || { printf 'Run composer install first.\n' >&2; exit 2; }
work="$(mktemp -d "$root/vendor/.wordpress-core-fixture.XXXXXX")"
trap 'rm -rf "$work"' EXIT
(
  # Ignore inherited Git configuration and repository state, including config
  # injected through the environment. Only this temporary repo's config applies.
  for variable in "${!GIT_@}"; do unset "$variable"; done
  export GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1
  export GIT_TERMINAL_PROMPT=0
  export GIT_HTTP_LOW_SPEED_LIMIT=1024 GIT_HTTP_LOW_SPEED_TIME=30

  # Checkout lazily fetches the selected blobs. Cap both steps when timeout
  # is available; otherwise Git's low-speed check still bounds stalled transfers.
  # Do not retry: the next invocation starts fresh if provisioning fails.
  bounded_git() {
    local step="$1" status
    local -a runner=(git)
    shift
    if command -v timeout >/dev/null 2>&1; then
      runner=(timeout --kill-after=5s 120s git)
    fi
    "${runner[@]}" "$@" || {
      status=$?
      if [[ "${runner[0]}" == timeout && ( "$status" == 124 || "$status" == 137 ) ]]; then
        printf 'WordPress fixture %s timed out after 120 seconds; check network access to GitHub and try again.\n' "$step" >&2
      else
        printf 'WordPress fixture %s failed (exit %s); check the Git error above.\n' "$step" "$status" >&2
      fi
      exit "$status"
    }
  }

  mkdir "$work/core"
  cd "$work/core"
  git init --quiet --template=
  git remote add origin https://github.com/WordPress/WordPress.git
  # Fetch the commit and trees first; sparse checkout then asks only for PHP blobs.
  bounded_git fetch fetch --quiet --depth=1 --filter=blob:none --no-tags origin "$revision"
  git sparse-checkout set --no-cone '/wp-includes/**/*.php' '/wp-admin/includes/**/*.php'
  bounded_git checkout -c core.attributesFile=/dev/null checkout --quiet --detach "$revision"
)
rm -rf "$work/core/.git"
test -r "$work/core/wp-includes/html-api/class-wp-html-tag-processor.php"
printf 'WordPress/WordPress %s %s\n' "$version" "$revision" > "$work/core/ssi-fixture-source.txt"
mv "$work/core" "$destination"
