#!/usr/bin/env bash
# Install a Studio nightly CLI for the loop, at the path studio.sh and the gates
# read: <dir>/node_modules/wp-studio/dist/cli. Studio publishes a nightly for
# every platform from its trunk; it carries the optimized PHP before a release does.
#
# Usage: studio-install.sh <dir> [<archive URL>]   install the archive (default: the current nightly)
#        studio-install.sh --latest                print the current nightly's archive URL
#
# An archive URL (…/studio-cli-<platform>-<build>.tgz) names one build. One made
# for another platform installs the same build for this one. The installed
# package.json records the URL as `archive` and the build in `version`: the CLI's
# own version string is the same for every nightly.
set -euo pipefail
fail() { echo "studio_install_failed: $*" >&2; exit 1; }
[ $# -ge 1 ] && [ $# -le 2 ] || { echo 'usage: studio-install.sh <dir> [<archive URL>] | --latest' >&2; exit 2; }
case "$(uname -s)-$(uname -m)" in
  Linux-x86_64) slug=linux-x64 platform=linux-x64 ;;
  Linux-aarch64 | Linux-arm64) slug=linux-arm64 platform=linux-arm64 ;;
  Darwin-arm64) slug=mac-silicon platform=darwin-arm64 ;;
  Darwin-x86_64) slug=mac-intel platform=darwin-x64 ;;
  *) fail "no Studio nightly for $(uname -sm)" ;;
esac
archive=${2:-}
if [ -z "$archive" ]; then
  nightly="https://appscdn.wordpress.com/downloads/wordpress-com-studio-cli/$slug/nightly/full-install"
  archive=$(curl -fsS --retry 3 --connect-timeout 30 --max-time 60 -o /dev/null -w '%{redirect_url}' "$nightly") || fail "could not resolve the current nightly at $nightly"
fi
[[ $archive =~ ^(.*/studio-cli-)[^/]+-([A-Za-z0-9.]+)\.tgz$ ]] || fail "not a Studio nightly archive URL: '$archive'"
build=${BASH_REMATCH[2]}
archive="${BASH_REMATCH[1]}$platform-$build.tgz"
if [ "$1" = --latest ]; then echo "$archive"; exit; fi

mkdir -p "$1/node_modules"
tmp=$(mktemp -d "$1/.install.XXXXXX")
trap 'rm -rf "$tmp"' EXIT
curl -fsSL --retry 3 --connect-timeout 30 --speed-limit 1024 --speed-time 60 -o "$tmp/studio.tgz" "$archive" || fail "could not download $archive"
tar -xzf "$tmp/studio.tgz" -C "$tmp" || fail "could not extract $archive"
[ -f "$tmp/cli/main.mjs" ] || fail "no cli/main.mjs in $archive"
# Only cli/: the loop runs it with its own Node, not the bundled one in bin/.
mkdir -p "$tmp/wp-studio/dist"
mv "$tmp/cli" "$tmp/wp-studio/dist/cli"
printf '{"name":"wp-studio","version":"0.0.0-nightly.%s","archive":"%s"}\n' "$build" "$archive" > "$tmp/wp-studio/package.json"
rm -rf "$1/node_modules/wp-studio"
mv "$tmp/wp-studio" "$1/node_modules/wp-studio"
