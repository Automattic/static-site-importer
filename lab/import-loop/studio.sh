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
# `studio.sh count <json> --path=<site> <wp-cli arguments>` runs that WP-CLI
# command as `studio.sh wp` does, and writes the user-space instructions its PHP
# processes ran to <json>: {"instructions": N, "php": "<version> <binary digest>"},
# or {"unmeasured": "<why>"}. Studio starts PHP from Node, whose own work must
# not be counted, so PHP is asked for the arguments and environment Studio gives
# it (/proc/self) and perf starts it the same way. perf counts every child too:
# the importer runs each step and page compile in its own PHP process.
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
# Keep the lock and registry outside Studio HOME and the job's private TMPDIR.
# Reserve disjoint 100-port blocks, starting Studio's upward search at each
# block's base. Studio does not take an upper bound, so the identity check
# below is still needed for spillover, existing sites, and caller overrides.
# Reclaim a block once its home directory is gone.
base_port() (
  umask 077
  mkdir -p "$port_state" || exit 1
  flock -x -w 30 9 || exit 1
  node - "$port_state" "$home" <<'JS'
const fs = require('node:fs');
const [state, home] = process.argv.slice(2);
const file = `${state}/homes.json`;
const root = fs.realpathSync(home);
function identity(path) {
  try {
    const s = fs.statSync(path, { bigint: true });
    return s.isDirectory() ? `${s.dev}:${s.ino}` : null;
  } catch (error) {
    if (['ENOENT', 'ENOTDIR'].includes(error.code)) return null;
    throw error;
  }
}
const id = identity(root);
const homes = (fs.existsSync(file) ? JSON.parse(fs.readFileSync(file)) : [])
  .filter(entry => identity(entry.root) === entry.id);
let entry = homes.find(entry => entry.root === root && entry.id === id);
if (!entry) {
  for (let port = 10000; port + 99 <= 32767; port += 100) {
    if (homes.some(entry => entry.port === port)) continue;
    entry = { root, id, port };
    homes.push(entry);
    fs.writeFileSync(`${file}.tmp`, JSON.stringify(homes));
    fs.renameSync(`${file}.tmp`, file);
    break;
  }
}
if (!entry) throw new Error('no free Studio port blocks');
console.log(entry.port);
JS
) 9> "$port_state.lock"

verify_site() {
  local target=$1 status listing=''
  status=$(studio site status --path "$target" --format json 2> /dev/null) || status=''
  # A custom domain's URL does not expose the underlying Studio server port.
  if [[ ! $status =~ \"siteUrl\"[[:space:]]*:[[:space:]]*\"http://(localhost|127\.0\.0\.1):[0-9]+ ]]; then
    listing=$(studio site list --format json 2> /dev/null) || listing=''
  fi
  node - "$target" "$status" "$listing" <<'JS'
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { randomUUID } = require('node:crypto');
const [target, status, listing] = process.argv.slice(2);
let port = 'unknown';
const token = randomUUID();
const name = `studio-probe-${randomUUID()}.txt`;
const marker = path.join(target, name);
let created = false;
function probe(host, address) {
  return new Promise((resolve, reject) => {
    const req = http.get({ hostname: address, port, path: `/${name}`, headers: { Host: `${host}:${port}` } }, res => {
      if (res.statusCode !== 200) return req.destroy(new Error(`HTTP ${res.statusCode}`));
      let body = '';
      res.setEncoding('utf8');
      res.on('data', data => {
        body += data;
        if (!token.startsWith(body)) req.destroy(new Error('wrong probe body'));
      });
      res.on('end', () => body === token ? resolve() : reject(new Error('wrong probe body')));
      res.on('error', reject);
    });
    const deadline = setTimeout(() => req.destroy(new Error('probe timed out')), 5000);
    req.on('close', () => clearTimeout(deadline));
    req.on('error', reject);
  });
}
async function verify() {
  try {
    if (listing) {
      const sites = JSON.parse(listing.slice(listing.indexOf('[')));
      port = sites.find(site => path.resolve(site.path) === path.resolve(target))?.port ?? 'unknown';
    } else {
      const url = new URL(JSON.parse(status.slice(status.indexOf('{'))).siteUrl);
      if (['localhost', '127.0.0.1'].includes(url.hostname) && url.port) port = Number(url.port);
    }
    if (!Number.isInteger(port) || port < 1 || port > 65535) throw new Error();
  } catch { throw new Error('Studio did not report a site port'); }
  // A static request avoids booting WordPress, triggering options, or running plugins.
  const fd = fs.openSync(marker, 'wx', 0o644);
  created = true;
  try { fs.writeFileSync(fd, token); } finally { fs.closeSync(fd); }
  try { await probe('127.0.0.1', '127.0.0.1'); }
  catch (error) { throw new Error(`127.0.0.1: ${error.message}`); }
  // localhost may use a different Host header or pick IPv6 before IPv4.
  const addresses = new Set(['127.0.0.1', '::1']);
  for (const { address } of await require('node:dns').promises.lookup('localhost', { all: true })) {
    if (address === '::1' || address.startsWith('127.')) addresses.add(address);
    else throw new Error(`localhost resolved to non-loopback ${address}`);
  }
  for (const address of addresses) {
    try { await probe('localhost', address); }
    catch (error) {
      // With no IPv6 listener, localhost clients fall back to IPv4.
      if (address === '::1' && ['ECONNREFUSED', 'EAFNOSUPPORT', 'EADDRNOTAVAIL'].includes(error.code)) continue;
      throw new Error(`localhost (${address}): ${error.message}`);
    }
  }
}
function cleanup() { if (created) fs.unlinkSync(marker); }
for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) process.once(signal, () => {
  cleanup();
  process.exit(1);
});
verify().finally(cleanup).catch(error => {
  console.error(`studio_site_mismatch: ${JSON.stringify(target)} port ${port}: ${error.message.replace(/[\r\n]+/g, ' ')}`);
  process.exitCode = 1;
});
JS
}
if [ "${1:-} ${2:-}" = 'site create' ] && [ -z "${STUDIO_BASE_PORT+x}" ]; then
  port_state=$(node -p 'require("os").userInfo().homedir')/.import-loop-studio-ports
  STUDIO_BASE_PORT=$(base_port) || { echo "studio_port_allocation_failed: $home" >&2; exit 1; }
  export STUDIO_BASE_PORT
fi
if [ "${1:-}" = site ]; then daemon || true; fi
if [ "${1:-}" = site ] && { [ "${2:-}" = create ] || [ "${2:-}" = start ]; }; then
  reap || true
  target=$PWD verify=1 prev=''
  for arg in "${@:3}"; do
    if [ "$prev" = --path ]; then target=$arg; prev=''; continue; fi
    if [ "$prev" = --start ] && [ "$arg" = false ]; then verify=0; fi
    prev=''
    case $arg in
      --path) prev=$arg ;;
      --path=*) target=${arg#--path=} ;;
      --no-start | --start=false) [ "$2" != create ] || verify=0 ;;
      --start) if [ "$2" = create ]; then verify=1; prev=$arg; fi ;;
      --start=true) [ "$2" != create ] || verify=1 ;;
      --help | -h | --version) verify=0; break ;;
    esac
  done
  if [ "$verify" = 1 ]; then
    case $target in '~') target=$HOME ;; '~/'*) target=$HOME/${target#\~/} ;; esac
    # A false success must not leak a URL or credentials to consumers.
    logs=$(mktemp -d)
    trap 'rm -rf -- "$logs"' EXIT
    result=0
    studio "$@" > "$logs/out" 2> "$logs/err" || result=$?
    if [ "$result" = 0 ]; then verify_site "$target"; fi
    cat "$logs/out"
    cat "$logs/err" >&2
    exit "$result"
  fi
fi
count() {
  local json=$1 site=${2#--path=} dir php=() pair counted='' status=0 why
  shift
  dir=$(mktemp -d)
  why="perf stat -e instructions:u needs Linux perf and kernel.perf_event_paranoid at 2 or lower (here: $(cat /proc/sys/kernel/perf_event_paranoid 2> /dev/null || echo none))"
  if [[ $(perf stat -x, -e instructions:u -- true 2>&1) =~ (^|$'\n')[0-9]+, ]]; then
    studio wp "$1" eval "foreach ( array( 'cmdline', 'environ' ) as \$f ) { file_put_contents( '$dir/' . \$f, file_get_contents( '/proc/self/' . \$f ) ); } file_put_contents( '$dir/version', PHP_VERSION . ' sha256:' . substr( hash_file( 'sha256', PHP_BINARY ), 0, 12 ) );" --skip-wordpress > /dev/null 2>&1 || true
    why="Studio's PHP command could not be read from /proc/self"
  fi
  if [ -s "$dir/cmdline" ] && [ -s "$dir/environ" ] && [ -s "$dir/version" ]; then
    mapfile -d '' -t php < "$dir/cmdline"
    (
      while IFS= read -r -d '' pair; do export "${pair?}" 2> /dev/null || true; done < "$dir/environ"
      cd "$site"
      # Everything before `eval <code> --skip-wordpress` is Studio's.
      exec perf stat -x, -o "$dir/perf" -e instructions:u -- "${php[@]:0:${#php[@]}-3}" "${@:2}"
    ) || status=$?
  else
    studio wp "$@" || status=$?
  fi
  # A CPU with two kinds of core reports one line for each.
  [ ! -s "$dir/perf" ] || counted=$(awk -F, '/^[0-9]/ { n += $1 } END { if (n) printf "%.0f", n }' "$dir/perf")
  if [ -n "$counted" ]; then
    printf '{"instructions":%s,"php":"%s"}\n' "$counted" "$(< "$dir/version")"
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
