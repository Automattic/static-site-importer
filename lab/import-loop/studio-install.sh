#!/usr/bin/env bash
# Install a Studio nightly CLI for the loop, at the path studio.sh and the gates
# read: <dir>/node_modules/wp-studio/dist/cli. Studio publishes a nightly for
# every platform from its trunk; it carries the optimized PHP before a release does.
#
# Usage: studio-install.sh <dir> [<archive URL>]   install the archive (default: the current nightly)
#        studio-install.sh --latest                print the current nightly's archive URL
#        studio-install.sh --latest-with-id        print the URL and nightly ID, tab-separated
#
# Nightlies are uploaded to /wp-content/uploads/YYYY/MM/studio-cli-<platform>[-N].tgz.
# The media library adds N on a filename collision; it is not a build number.
# package.json records the URL as `archive` and YYYY.MM.N in `version`, with
# N=0 for an unsuffixed archive. Platform changes preserve the month and suffix.
# The matching file may not exist: upload suffixes can differ between platforms.
set -euo pipefail
fail() { echo "studio_install_failed: $*" >&2; exit 1; }
[ $# -ge 1 ] && [ $# -le 2 ] || { echo 'usage: studio-install.sh <dir> [<archive URL>] | --latest | --latest-with-id' >&2; exit 2; }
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
[[ $archive =~ ^(https?://[A-Za-z0-9.:-]+/wp-content/uploads/([0-9]{4})/(0[1-9]|1[0-2])/studio-cli-)([a-z][a-z0-9]*-[a-z][a-z0-9]*)(-([1-9][0-9]*))?\.tgz$ ]] || fail "not a Studio nightly archive URL: '$archive'"
id="${BASH_REMATCH[2]}.${BASH_REMATCH[3]}.${BASH_REMATCH[6]:-0}"
platform_hint=
if [ "${BASH_REMATCH[4]}" != "$platform" ]; then platform_hint=' (upload suffixes can differ between platforms)'; fi
archive="${BASH_REMATCH[1]}$platform${BASH_REMATCH[5]}.tgz"
case "$1" in
  --latest) printf '%s\n' "$archive"; exit ;;
  --latest-with-id) printf '%s\t%s\n' "$archive" "$id"; exit ;;
esac

mkdir -p "$1/node_modules"
tmp=$(mktemp -d "$1/.install.XXXXXX")
trap 'rm -rf "$tmp"' EXIT
curl -fsSL --retry 3 --connect-timeout 30 --speed-limit 1024 --speed-time 60 -o "$tmp/studio.tgz" "$archive" || fail "could not download $archive$platform_hint"
tar -xzf "$tmp/studio.tgz" -C "$tmp" || fail "could not extract $archive"
[ -f "$tmp/cli/main.mjs" ] || fail "no cli/main.mjs in $archive"
# Only cli/: the loop runs it with its own Node, not the bundled one in bin/.
mkdir -p "$tmp/wp-studio/dist"
mv "$tmp/cli" "$tmp/wp-studio/dist/cli"
printf '{"name":"wp-studio","version":"0.0.0-nightly.%s","archive":"%s"}\n' "$id" "$archive" > "$tmp/wp-studio/package.json"
rm -rf "$1/node_modules/wp-studio"
mv "$tmp/wp-studio" "$1/node_modules/wp-studio"
