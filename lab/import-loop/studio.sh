#!/usr/bin/env bash
# The loop's Studio CLI: every import-loop site is a Studio site, and every
# loop step reaches it through this script (`studio.sh wp --path=<site> …`,
# `studio.sh site create …`), never through a global `studio`.
#
# The binary is the Studio nightly tools.sh installed into <checkout>/.studio-cli
# (by hand: `bash lab/import-loop/studio-install.sh .studio-cli`), or
# IMPORT_LOOP_STUDIO: an executable, or a Studio CLI entry (`…/main.mjs`) run with node.
#
# Studio keeps its config and site registry under $HOME/.studio. Loop steps and
# Cook gates run under private HOMEs, so Studio runs with HOME set to one
# directory every loop process of this account shares: IMPORT_LOOP_STUDIO_HOME,
# by default <the account's home>/.import-loop-studio (read from the password
# database, not $HOME). `studio wp --path=<site>` then finds every loop site.
#
# Every loop site runs one pinned WordPress version, never Studio's moving
# `latest`: `site create` gets `--wp <version>` unless the caller passes its own.
# The version is IMPORT_LOOP_WP_VERSION (the loop's `wp_version` input), or,
# when that is empty, loop.json's `wp_version` default: the one place the pin
# lives. `studio.sh wp-version` prints the version a site created now gets.
#
# Loop sites whose directory was removed without `site delete` stay registered,
# and their PHP servers keep running. Before every `site create` or `site start`,
# studio.sh reaps them: it reads `site list --format json` and unregisters every
# site whose `path` is no longer a directory with one `site delete --no-files`,
# which also stops its server. Sites whose directory exists are left alone. A
# failed reap is ignored; it never blocks the create or start that triggered it.
#
# One Studio daemon per HOME runs the PHP servers of every site. Studio starts it
# from whichever command needs it first, and Homeboy kills everything a job
# started when the job ends, so that job would take every other site's server
# with it. Where systemd user units exist, studio.sh starts the daemon as one
# before a `site` command, outside every job. Elsewhere Studio starts it.
#
# `studio.sh count [--one-process] <json> --path=<site> <wp-cli arguments>` runs
# that WP-CLI command as `studio.sh wp` does, and writes the user-space
# instructions its PHP processes ran to <json>: {"instructions": N,
# "php": "<version> <binary digest>", "platform": "<os>-<machine>"}, or
# {"unmeasured": "<why>"}. Studio starts PHP from Node, whose own work must not be
# counted, so PHP is asked for the arguments and environment Studio gives it
# (/proc/self; process-args.pl on macOS) and the counter starts it the same way.
# Linux perf counts every child too: the importer runs each step and page compile
# in its own PHP process. macOS has /usr/bin/time -l, which needs no extra rights
# but leaves every child out (and counts the kernel's work too, 0.1%), so it is
# used only for a command the caller says runs in one process (--one-process).
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
wp_version() {
  local version=${IMPORT_LOOP_WP_VERSION:-} loop
  if [ -z "$version" ]; then
    loop=$(< "$here/loop.json")
    [[ $loop =~ \"wp_version\"[^}]*\"default\":[[:space:]]*\"([^\"]*)\" ]] && version=${BASH_REMATCH[1]}
  fi
  [ -n "$version" ] || { echo "wp_version_missing: set IMPORT_LOOP_WP_VERSION or loop.json's wp_version default" >&2; return 2; }
  echo "$version"
}
if [ "${1:-}" = wp-version ]; then wp_version; exit; fi
if [ "${1:-}" = site ] && [ "${2:-}" = create ]; then
  pinned=1
  for arg in "$@"; do case $arg in --wp | --wp=*) pinned=0 ;; esac; done
  if [ "$pinned" = 1 ]; then version=$(wp_version); set -- "$@" --wp "$version"; fi
fi
bin=${IMPORT_LOOP_STUDIO:-$here/../../.studio-cli/node_modules/wp-studio/dist/cli/main.mjs}
[ -e "$bin" ] || { echo "studio_missing: no Studio CLI at $bin; run tools.sh, or bash $here/studio-install.sh $(cd "$here/../.." && pwd)/.studio-cli, or set IMPORT_LOOP_STUDIO" >&2; exit 127; }
home=${IMPORT_LOOP_STUDIO_HOME:-$(node -p 'require("os").userInfo().homedir')/.import-loop-studio}
mkdir -p "$home"
# Studio (including its PHP server and WP-CLI) never needs GitHub auth.
while IFS= read -r key; do
  case "$key" in GH_* | GITHUB_TOKEN | GITHUB_ENTERPRISE_TOKEN | XDG_CONFIG_HOME) unset "$key" ;; esac
done < <(compgen -e)
export HOME=$home
# Studio's PHP server keeps files it reads on every request (its
# auto_prepend_file) under the TMPDIR of the `site` command that started it,
# and outlives that command. A Homeboy step's TMPDIR is removed when the step
# ends, after which every page is a PHP fatal error, so servers get a directory
# that stays. `wp` ends with its command and keeps the caller's.
if [ "${1:-}" = site ]; then
  mkdir -p "$home/tmp"
  export TMPDIR=$home/tmp TMP=$home/tmp TEMP=$home/tmp
fi
studio() {
  case $bin in
    *.mjs | *.js) node "$bin" "$@" ;;
    *) "$bin" "$@" ;;
  esac
}
daemon() {
  local script socket=$home/.studio/daemon/daemon.sock runtime=/run/user/$UID node try
  script=$(dirname "$bin")/process-manager-daemon.mjs
  [ -f "$script" ] && [ -S "$runtime/bus" ] && command -v systemd-run > /dev/null || return 0
  node=$(command -v node) || return 0
  answers() { node -e 'require("net").connect(process.argv[1]).on("connect", () => process.exit(0)).on("error", () => process.exit(1))' "$socket"; }
  answers && return 0
  # A unit of this name that already runs is another command starting the same daemon.
  XDG_RUNTIME_DIR=$runtime systemd-run --user --quiet --collect --unit="import-loop-studio-$(cksum <<< "$home" | cut -d' ' -f1)" \
    --setenv=HOME="$home" --setenv=PATH="$PATH" --setenv=TMPDIR="$home/tmp" --setenv=TMP="$home/tmp" --setenv=TEMP="$home/tmp" \
    "$node" "$script" > /dev/null 2>&1 || true
  for try in {1..50}; do answers && return 0; sleep 0.1; done
}
reap() {
  local listing gone=()
  listing=$(studio site list --format json 2> /dev/null) || return 0
  mapfile -t gone < <(node -e '
    const fs = require("fs");
    const text = fs.readFileSync(0, "utf8");
    const sites = JSON.parse(text.slice(text.indexOf("[")));
    for (const site of sites) {
      const path = site && site.path;
      if (typeof path !== "string" || path === "" || path.includes("\n")) continue;
      let dir = false;
      try { dir = fs.statSync(path).isDirectory(); } catch {}
      if (!dir) console.log(path);
    }' <<< "$listing" 2> /dev/null) || return 0
  [ "${#gone[@]}" -gt 0 ] || return 0
  studio site delete --no-files "${gone[@]}" > /dev/null 2>&1 < /dev/null || return 0
}
# Allocate only for new sites; Studio keeps the ports in existing registries.
# Reserve 500-port blocks across this account, independent of each job's HOME
# or TMPDIR. Studio searches upward from the base and does not take an upper bound.
base_port() (
  umask 077
  if command -v flock > /dev/null; then
    flock -x -w 30 9 || exit 1
  else
    # macOS has flock(2) but not the flock command. Lock the same inherited fd.
    perl -e 'alarm 30; open(my $lock, "<&=9") or exit 1; flock($lock, 2) or exit 1' || exit 1
  fi
  mkdir -p "$port_state" || exit 1
  node - "$port_state/homes.json" "$home" <<'JS'
const fs = require('node:fs');
const [file, home] = process.argv.slice(2);
const root = fs.realpathSync(home);
function identity(path) {
  try {
    const stat = fs.statSync(path, { bigint: true });
    return stat.isDirectory() ? `${stat.dev}:${stat.ino}` : null;
  } catch (error) {
    if (['ENOENT', 'ENOTDIR'].includes(error.code)) return null;
    throw error;
  }
}
const id = identity(root);
if (!id) throw new Error('Studio home disappeared during port allocation');
// A removed (or replaced) home no longer holds a reservation.
const homes = (fs.existsSync(file) ? JSON.parse(fs.readFileSync(file)) : [])
  .filter(entry => identity(entry.root) === entry.id);
let port = homes.find(entry => entry.root === root)?.port;
if (port === undefined) {
  const blockSize = 500;
  port = 10000;
  while (homes.some(entry => entry.port === port)) port += blockSize;
  if (port + blockSize - 1 > 32767) throw new Error('no free Studio port blocks');
  homes.push({ root, id, port });
  fs.writeFileSync(`${file}.tmp`, JSON.stringify(homes));
  fs.renameSync(`${file}.tmp`, file);
}
console.log(port);
JS
) 9> "$port_state.lock"
if [ "${1:-} ${2:-}" = 'site create' ] && [ -z "${STUDIO_BASE_PORT+x}" ]; then
  port_state=$(node -p 'require("os").userInfo().homedir')/.import-loop-studio-ports
  STUDIO_BASE_PORT=$(base_port) || { echo "studio_port_allocation_failed: $home" >&2; exit 1; }
  export STUDIO_BASE_PORT
fi
if [ "${1:-}" = site ]; then daemon || true; fi
if [ "${1:-}" = site ] && { [ "${2:-}" = create ] || [ "${2:-}" = start ]; }; then reap || true; fi
count() {
  local json site dir php=() pair counted='' status=0 why one=0 counter=() arguments
  if [ "$1" = --one-process ]; then one=1; shift; fi
  json=$1 site=${2#--path=}
  shift
  dir=$(mktemp -d)
  why="perf stat -e instructions:u needs Linux perf and kernel.perf_event_paranoid at 2 or lower (here: $(cat /proc/sys/kernel/perf_event_paranoid 2> /dev/null || echo none))"
  if [[ $(perf stat -x, -e instructions:u -- true 2>&1) =~ (^|$'\n')[0-9]+, ]]; then
    counter=(perf stat -x, -o "$dir/perf" -e instructions:u --)
  elif [ "$(uname)" = Darwin ]; then
    if [ "$one" = 0 ]; then
      why='macOS counts only the process it starts, and this command starts others'
    elif [[ $(/usr/bin/time -l true 2>&1) =~ [1-9][0-9]*\ +instructions\ retired ]]; then
      counter=(/usr/bin/time -l -o "$dir/time")
    else
      why='/usr/bin/time -l reports no instructions on this Mac'
    fi
  fi
  if [ -n "${counter[*]}" ]; then
    arguments="foreach ( array( 'cmdline', 'environ' ) as \$f ) { file_put_contents( '$dir/' . \$f, file_get_contents( '/proc/self/' . \$f ) ); }"
    [ -e /proc/self/cmdline ] || arguments="exec( 'perl ' . escapeshellarg( '$here/process-args.pl' ) . ' ' . getmypid() . ' $dir' );"
    studio wp "$1" eval "$arguments file_put_contents( '$dir/version', PHP_VERSION . ' sha256:' . substr( hash_file( 'sha256', PHP_BINARY ), 0, 12 ) ); file_put_contents( '$dir/platform', strtolower( PHP_OS_FAMILY ) . '-' . php_uname( 'm' ) );" --skip-wordpress > /dev/null 2>&1 || true
    why="Studio's PHP command could not be read"
  fi
  if [ -s "$dir/cmdline" ] && [ -s "$dir/environ" ] && [ -s "$dir/version" ]; then
    mapfile -d '' -t php < "$dir/cmdline"
    (
      while IFS= read -r -d '' pair; do export "${pair?}" 2> /dev/null || true; done < "$dir/environ"
      cd "$site"
      # Everything before `eval <code> --skip-wordpress` is Studio's.
      exec "${counter[@]}" "${php[@]:0:${#php[@]}-3}" "${@:2}"
    ) || status=$?
  else
    studio wp "$@" || status=$?
  fi
  # A CPU with two kinds of core reports one line for each.
  [ ! -s "$dir/perf" ] || counted=$(awk -F, '/^[0-9]/ { n += $1 } END { if (n) printf "%.0f", n }' "$dir/perf")
  [ ! -s "$dir/time" ] || counted=$(awk '/instructions retired/ { print $1 }' "$dir/time")
  if [ -n "$counted" ]; then
    printf '{"instructions":%s,"php":"%s","platform":"%s"}\n' "$counted" "$(< "$dir/version")" "$(cat "$dir/platform" 2> /dev/null || true)"
  else
    printf '{"unmeasured":"user-space instructions were not counted: %s"}\n' "$why"
  fi > "$json"
  rm -rf "$dir"
  return "$status"
}
if [ "${1:-}" = count ]; then shift; count "$@"; exit; fi
case $bin in
  *.mjs | *.js) exec node "$bin" "$@" ;;
  *) exec "$bin" "$@" ;;
esac
