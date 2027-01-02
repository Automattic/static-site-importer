import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { importFailure } from '../corpus.mjs';

const repo = path.resolve(new URL('../../..', import.meta.url).pathname);
const gate = path.join(repo, 'lab', 'import-loop', 'gates', 'reimport.sh');

// A stand-in Studio CLI (IMPORT_LOOP_STUDIO, the seam studio.sh runs): `site
// create` serves a blank site; `wp plugin install` records the candidate zip
// (or a wordpress.org slug at its --version), `wp plugin list` reports those
// slugs, and `wp static-site-importer import` leaves what FAKE_IMPORT_MODE
// names (`jetpack`: installs Jetpack's newest, 16.5, unless one is installed).
// `site create` writes the WP_DEVELOPMENT_MODE Studio defines, and `wp config`
// reads and sets it (FAKE_IMPORT_MODE=read-only: the setting does not hold).
// The server uses an index.php that mimics
// wp_maintenance() from `php -S`; `site status` reports the URL; `site stop`
// and `site delete` stop the server.
const FAKE_STUDIO = `#!/usr/bin/env bash
set -eu
cmd="$1 $2"
path=''
if [ "$1" = wp ]; then path=\${2#--path=}; fi
shift 2
args=("$@")
while [ $# -gt 0 ]; do
  case $1 in
    --path) path=$2; shift ;; --path=*) path=\${1#--path=} ;;
  esac
  shift
done
echo "$cmd \${args[*]}" >> "$FAKE_STUDIO_LOG"
case $cmd in
  'site create')
    [ ! -e "$path" ] || { echo "directory not empty" >&2; exit 1; }
    mkdir -p "$path"
    printf '%s\\n' "\${args[@]}" > "$path/.fake-create-args"
    printf '%s\\n' '<?php' "define( 'WP_DEVELOPMENT_MODE', 'theme' );" > "$path/wp-config.php"
    cat > "$path/index.php" <<'PHP'
<?php
if ( file_exists( __DIR__ . '/.fake-maintenance-screen' ) ) { http_response_code( 503 ); header( 'Retry-After: 600' ); echo 'Maintenance'; return; }
echo 'home';
PHP
    port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
    python3 -c 'import os, sys; os.setsid(); os.execvp(sys.argv[1], sys.argv[1:])' php -S "127.0.0.1:$port" -t "$path" > /dev/null 2>&1 < /dev/null &
    echo $! > "$path/.fake-server.pid"; echo "$port" > "$path/.fake-port"
    for _ in $(seq 100); do curl -s -o /dev/null "http://127.0.0.1:$port/" && break; sleep 0.1; done
    echo "Site URL:  http://localhost:$port" ;;
  'wp --path='*)
    case "\${args[0]} \${args[1]}" in
      'plugin install')
        if [ -f "\${args[2]}" ]; then unzip -q "\${args[2]}" -d "$path/plugin"
        else mkdir -p "$path/wp-content/plugins/\${args[2]}"; echo "\${args[3]#--version=}" > "$path/wp-content/plugins/\${args[2]}/version"; fi ;;
      'plugin list')
        echo 'Loading site…'; printf '['; sep=''
        for dir in "$path"/wp-content/plugins/*/; do [ -d "$dir" ] || continue; printf '%s{"name":"%s","version":"%s","status":"active"}' "$sep" "$(basename "$dir")" "$(cat "$dir/version")"; sep=,; done
        echo ']' ;;
      'config get') echo 'Loading site…'; sed -n "s/.*'WP_DEVELOPMENT_MODE', '\\(.*\\)'.*/\\"\\1\\"/p" "$path/wp-config.php" ;;
      'config set') [ "\${FAKE_IMPORT_MODE:-}" = read-only ] || sed -i.bak "s/'WP_DEVELOPMENT_MODE', '.*'/'WP_DEVELOPMENT_MODE', '\${args[3]}'/" "$path/wp-config.php" ;;
      'static-site-importer import')
        request=\${args[2]#--request=}
        input="$(dirname "$request")/capture"
        if [ "\${FAKE_UPLOAD:-}" = 1 ]; then
          test ! -e "$input/capture-receipt.json"
          diff -r "$FAKE_UPLOAD_FILES" "$input"
        else
          test -f "$input/capture-receipt.json"
        fi
        cp "$request" "$path/.fake-request.json"
        case \${FAKE_IMPORT_MODE:-} in
          maintenance) echo '<?php $upgrading = 1; ?>' > "$path/.maintenance" ;;
          maintenance-screen) touch "$path/.fake-maintenance-screen" ;;
          failed) echo '{"code":"static_site_importer_import_failed"}'; exit 1 ;;
          quality) echo '{"code":"static_site_importer_quality_failed"}'; exit 1 ;;
          jetpack) [ -d "$path/wp-content/plugins/jetpack" ] || { mkdir -p "$path/wp-content/plugins/jetpack"; echo 16.5 > "$path/wp-content/plugins/jetpack/version"; } ;;
        esac
        echo '{"status":"imported"}' ;;
    esac ;;
  'site status') [ -f "$path/.fake-port" ] || exit 1; printf 'Loading site…\\n{\\n  "siteUrl": "http://127.0.0.1:%s/"\\n}\\n' "$(cat "$path/.fake-port")" ;;
  'site stop' | 'site delete') [ -f "$path/.fake-server.pid" ] && kill -- "-$(cat "$path/.fake-server.pid")" 2> /dev/null; [ -d "$path" ] || exit 1 ;;
  'site start')
    case \${FAKE_IMPORT_MODE:-} in
      port-taken)
        port=$(< "$path/.fake-port")
        echo "Another WordPress Studio site is using port $port, which this site needs. Quit it and try again: listen EADDRINUSE: address already in use 127.0.0.1:$port" >&2
        exit 1 ;;
      maintenance-screen) echo 'Readiness check failed: HTTP 503' >&2; exit 1 ;;
    esac ;;
  *) echo "unexpected: $cmd" >&2; exit 1 ;;
esac
`;

function fixture() {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'reimport-refusal-'));
  const studio = path.join(root, 'studio');
  fs.writeFileSync(studio, FAKE_STUDIO, { mode: 0o755 });
  const transformer = path.join(root, 'php-transformer');
  for (const dir of ['src', 'resources']) fs.mkdirSync(path.join(transformer, dir), { recursive: true });
  for (const file of ['php-transformer.php', 'composer.json']) fs.writeFileSync(path.join(transformer, file), '');
  fs.writeFileSync(path.join(transformer, 'VERSION'), 'candidate\n');
  const capture = path.join(root, 'capture');
  fs.mkdirSync(capture);
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ title: 'Fixture' }));
  // A read-only gate input: Studio imports a writable copy.
  fs.chmodSync(path.join(capture, 'capture-receipt.json'), 0o444);
  const plugin = path.join(root, 'zip', 'static-site-importer', 'vendor', 'composer');
  fs.mkdirSync(plugin, { recursive: true });
  fs.mkdirSync(path.join(root, 'zip', 'static-site-importer', 'vendor', 'automattic', 'blocks-engine-php-transformer'), { recursive: true });
  fs.writeFileSync(path.join(root, 'zip', 'static-site-importer', 'vendor', 'automattic', 'blocks-engine-php-transformer', 'VERSION'), 'bundled\n');
  for (const file of ['autoload_classmap.php', 'autoload_static.php']) fs.writeFileSync(path.join(plugin, file), "<?php\n'x' => $vendorDir . '/automattic/blocks-engine-php-transformer/src/X.php',\n");
  const zip = path.join(root, 'ssi.zip');
  assert.equal(spawnSync('zip', ['-qr', zip, 'static-site-importer'], { cwd: path.join(root, 'zip') }).status, 0);
  return { root, studio, transformer, capture, zip, site: path.join(root, 'site'), log: path.join(root, 'studio.log') };
}

function reimport(mode, before, inspect) {
  const f = fixture();
  const env = { ...process.env, IMPORT_LOOP_STUDIO: f.studio, IMPORT_LOOP_STUDIO_HOME: path.join(f.root, 'studio-home'), FAKE_STUDIO_LOG: f.log, SSI_ZIP: f.zip, SSI_SOURCE: '', FAKE_IMPORT_MODE: mode };
  try {
    before?.(f, env);
    return runReimport(f, env, inspect);
  } finally {
    fs.rmSync(f.root, { recursive: true, force: true });
  }
}

function runReimport(f, env, inspect) {
  const run = spawnSync('bash', [gate, f.transformer, f.capture, f.site], { encoding: 'utf8', env });
  const pidFile = path.join(f.site, '.fake-server.pid');
  if (fs.existsSync(pidFile)) try { process.kill(-Number(fs.readFileSync(pidFile, 'utf8'))); } catch {}
  const read = (file) => fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : null;
  run.createArgs = read(path.join(f.site, '.fake-create-args'))?.trim().split('\n') ?? null;
  run.request = JSON.parse(read(path.join(f.site, '.fake-request.json')) ?? 'null');
  run.calls = read(f.log)?.trim().split('\n') ?? [];
  run.slot = read(path.join(f.site, 'plugin', 'static-site-importer', 'vendor', 'automattic', 'blocks-engine-php-transformer', 'VERSION'));
  run.classmap = read(path.join(f.site, 'plugin', 'static-site-importer', 'vendor', 'composer', 'autoload_classmap.php'));
  run.receipt = read(path.join(f.site, '.studio-import', 'receipt.log'));
  run.f = f;
  inspect?.(path.join(f.site, 'plugin', 'static-site-importer'), run);
  return run;
}

test('reimport.sh refuses a site left with .maintenance before it is served', () => {
  const run = reimport('maintenance');
  assert.notEqual(run.status, 0);
  assert.equal(run.stdout.trim(), '');
  assert.match(run.stderr, /site_not_serving: .*\.maintenance exists after import/);
  assert.match(run.stderr, /"status":"imported"/, 'prints the receipt tail');
  assert.match(importFailure(run.stderr, 'reimport.log'), /^import refused \(reimport\.log\): site_not_serving: /);
  assert.ok(run.calls.some((call) => call.startsWith('site stop')), 'stops the refused site');
});

test('reimport.sh still diagnoses the Maintenance screen after a failed readiness check', () => {
  const run = reimport('maintenance-screen');
  assert.notEqual(run.status, 0);
  assert.match(run.stderr, /site_not_serving: .* answers 503 with Retry-After/);
});

test('reimport.sh stops before looking up or opening the URL when Studio reports a port collision', () => {
  const run = reimport('port-taken', (f, env) => {
    // Allow the fake Studio's readiness probe, but record the gate's HTTP probe.
    const curl = execFileSync('sh', ['-c', 'command -v curl'], { encoding: 'utf8' }).trim();
    fs.writeFileSync(path.join(f.root, 'curl'), `#!/bin/sh\ncase " $* " in *' -D '*) echo gate-curl >> "$FAKE_STUDIO_LOG" ;; esac\nexec ${JSON.stringify(curl)} "$@"\n`, { mode: 0o755 });
    env.PATH = `${f.root}${path.delimiter}${env.PATH}`;
  });
  assert.equal(run.status, 1);
  assert.equal(run.stdout, '');
  assert.match(run.stderr, /^Error: gate transport failed: .*Another WordPress Studio site is using port (\d+), which this site needs\. Quit it and try again: listen EADDRINUSE: address already in use 127\.0\.0\.1:\1$/m);
  assert.ok(!run.calls.some((call) => /^(site status|gate-curl)/.test(call)), run.calls.join('\n'));
});

test('reimport.sh refuses an import Studio failed, with the importer reasons', () => {
  const run = reimport('failed');
  assert.notEqual(run.status, 0);
  assert.equal(run.stdout.trim(), '');
  assert.match(run.stderr, /"code":"static_site_importer_import_failed"/);
});

test('reimport.sh serves a quality-gate refusal Studio kept as a preview', () => {
  const run = reimport('quality');
  assert.equal(run.status, 0, run.stderr);
  assert.match(run.stdout.trim(), /^http:\/\/127\.0\.0\.1:\d+$/);
});

test('reimport.sh serves a healthy import and prints its URL', () => {
  const run = reimport('');
  assert.equal(run.status, 0, run.stderr);
  assert.match(run.stdout.trim().split('\n').at(-1), /^http:\/\/127\.0\.0\.1:\d+$/);
  assert.match(run.receipt, /"status":"imported"/, 'keeps the receipt beside the site');
});

test('reimport.sh creates the site with Studio from the capture and the candidate zip', () => {
  const run = reimport('', (f) => fs.mkdirSync(path.join(f.root, 'site', 'stale'), { recursive: true }));
  assert.equal(run.status, 0, run.stderr);
  // An earlier site at the path is dropped from Studio before it is created again.
  assert.ok(run.calls.findIndex((call) => call.startsWith('site delete')) < run.calls.findIndex((call) => call.startsWith('site create')));
  // studio.sh adds the pinned WordPress version (wordpress-pin.test.mjs).
  assert.deepEqual(run.createArgs.filter((arg) => arg.startsWith('--')), ['--path', '--start=false', '--skip-browser', '--skip-log-details', '--wp']);
  assert.deepEqual(run.request.source, { type: 'files', ref: 'request-bundle:capture' });
  assert.equal(run.request.client_script_policy, 'inert');
  assert.equal(run.request.client_script_isolated, undefined);
  assert.equal(run.slot, 'candidate\n', 'the candidate transformer fills the vendor slot');
  assert.doesNotMatch(run.classmap, /blocks-engine-php-transformer\/src\//, 'the classmap no longer pins the bundled transformer');
});

for (const opened of ['captured', 'no_scripts', 'incomplete', 'failed']) {
  test(`reimport.sh opens the expected upload files: ${opened}`, () => {
    const run = reimport('', (f, env) => {
      const raw = path.join(f.capture, '.loop-upload'), website = path.join(f.capture, 'website');
      fs.mkdirSync(raw);
      fs.mkdirSync(website);
      const added = '<section>Script-added section</section>';
      const script = opened === 'no_scripts' ? '<script type="application/ld+json">{}</script>' : `<script>document.body.insertAdjacentHTML('beforeend', ${JSON.stringify(added)})</script>`;
      fs.writeFileSync(path.join(raw, 'index.html'), `<h1>Home</h1>${script}`);
      fs.writeFileSync(path.join(website, 'index.html'), `<h1>Home</h1>${added}`);
      // Even a receipt claiming completeness must cover every supplied page.
      if (opened === 'incomplete') fs.writeFileSync(path.join(raw, 'about.html'), '<h1>About</h1>');
      fs.unlinkSync(path.join(f.capture, 'capture-receipt.json'));
      if (opened !== 'failed') fs.writeFileSync(path.join(f.capture, 'capture-receipt.json'), JSON.stringify({
        title: 'Do not pass this name', source: { url: 'http://127.0.0.1:12345/' }, summary: { complete: true },
        routes: [{ url: 'http://127.0.0.1:12345/', path: 'website/index.html' }],
      }));
      fs.writeFileSync(path.join(f.capture, '.loop-upload-input'), '');
      env.FAKE_UPLOAD = '1';
      env.FAKE_UPLOAD_FILES = opened === 'captured' ? website : raw;
    }, (_plugin, run) => {
      assert.equal(run.status, 0, run.stderr);
      assert.equal(fs.readFileSync(path.join(run.f.site, '.studio-import/upload-opened'), 'utf8').trim(), opened);
    });
    assert.equal(run.request.name, undefined, 'the capture title must not reach SSI');
  });
}

test('reimport.sh refuses to import the web capture if the original files are missing', () => {
  const run = reimport('', (f) => fs.writeFileSync(path.join(f.capture, '.loop-upload-input'), ''));
  assert.notEqual(run.status, 0);
  assert.match(run.stderr, /upload snapshot missing/);
  assert.equal(run.request, null);
});

// #3788: the acceptance gate's re-import installed Jetpack 16.5 where the pass's
// import had 16.4, and the served <title> changed with no candidate change.
test('reimport.sh pins the plugin versions the base import recorded', () => {
  const run = reimport('jetpack', (f, env) => {
    const base = path.join(f.root, 'base-plugins.json');
    fs.writeFileSync(base, JSON.stringify([{ name: 'jetpack', version: '16.4' }]));
    env.IMPORT_LOOP_BASE_PLUGINS = base;
  }, (_, run) => {
    run.plugins = JSON.parse(fs.readFileSync(path.join(run.f.site, '.studio-import', 'plugins.json'), 'utf8'));
  });
  assert.equal(run.status, 0, run.stderr);
  assert.deepEqual(run.plugins, [{ name: 'jetpack', version: '16.4' }]);
});

// #4259: Studio's 'theme' mode turns WordPress's theme.json cache off, so every
// check measured pages at twice a visitor's cost.
test('reimport.sh turns development mode off once, between the import and the first served page', () => {
  const run = reimport('', undefined, (_, run) => {
    const config = path.join(run.f.site, 'wp-config.php');
    run.config = fs.readFileSync(config, 'utf8');
    fs.rmSync(run.f.log);
    run.again = spawnSync('bash', [path.join(repo, 'lab', 'import-loop', 'development-mode-off.sh'), run.f.site], { encoding: 'utf8', env: { ...process.env, IMPORT_LOOP_STUDIO: run.f.studio, IMPORT_LOOP_STUDIO_HOME: path.join(run.f.root, 'studio-home'), FAKE_STUDIO_LOG: run.f.log } });
    run.configAgain = fs.readFileSync(config, 'utf8');
    run.callsAgain = fs.readFileSync(run.f.log, 'utf8').trim().split('\n');
  });
  assert.equal(run.status, 0, run.stderr);
  assert.match(run.config, /'WP_DEVELOPMENT_MODE', ''/);
  const steps = run.calls.flatMap((call) => call.match(/static-site-importer import|wp_clean_themes_cache|config set|^site start/)?.[0] ?? []);
  assert.deepEqual(steps, ['static-site-importer import', 'wp_clean_themes_cache', 'config set', 'site start']);
  assert.equal(run.again.status, 0, run.again.stderr);
  assert.equal(run.configAgain, run.config);
  assert.equal(run.callsAgain.length, 1, 'a switched site is only read');
  assert.match(run.callsAgain[0], /config get WP_DEVELOPMENT_MODE/);
});

test('reimport.sh refuses a site whose development mode cannot be turned off', () => {
  const run = reimport('read-only');
  assert.notEqual(run.status, 0);
  assert.equal(run.stdout.trim(), '');
  assert.match(importFailure(run.stderr, 'reimport.log'), /development_mode_not_switched: /);
  assert.ok(!run.calls.some((call) => call.startsWith('site start')), 'never served in the old mode');
});

function composerFixture(f, env, changed) {
  const source = path.join(f.root, 'source');
  const release = path.join(f.root, 'zip', 'static-site-importer');
  fs.mkdirSync(source);
  fs.writeFileSync(path.join(source, 'static-site-importer.php'), '<?php // candidate');
  for (const name of ['fixture/runtime', 'fixture/dev', 'automattic/blocks-engine-php-transformer']) {
    const dir = path.join(f.root, 'packages', path.basename(name));
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'composer.json'), JSON.stringify({ name, version: '1.0.0' }));
    fs.writeFileSync(path.join(dir, 'marker.php'), '<?php // fixture package');
  }
  const writeManifest = (dir, require) => {
    fs.writeFileSync(path.join(dir, 'composer.json'), JSON.stringify({
      name: 'fixture/importer',
      repositories: [{ type: 'path', url: `${f.root}/packages/*`, options: { symlink: false } }, { 'packagist.org': false }],
      require: { 'automattic/blocks-engine-php-transformer': '1.0.0', ...require },
      'require-dev': { 'fixture/dev': '1.0.0' },
    }));
    execFileSync('composer', ['update', '--no-install', '--no-interaction', '--no-plugins', '--no-scripts', '--quiet'], { cwd: dir, env });
  };
  env.COMPOSER_HOME = path.join(f.root, 'composer-home');
  env.COMPOSER_DISABLE_NETWORK = '1';
  writeManifest(release, {});
  fs.writeFileSync(path.join(release, 'vendor', 'release-only.php'), '<?php // bundled');
  if (changed) writeManifest(source, { 'fixture/runtime': '1.0.0' });
  else for (const file of ['composer.json', 'composer.lock']) fs.copyFileSync(path.join(release, file), path.join(source, file));
  fs.rmSync(f.zip);
  execFileSync('zip', ['-qr', f.zip, 'static-site-importer'], { cwd: path.join(f.root, 'zip') });
  env.SSI_SOURCE = source;
}

function fileContents(dir) {
  return Object.fromEntries(fs.readdirSync(dir, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile())
    .map((entry) => {
      const file = path.join(entry.parentPath, entry.name);
      return [path.relative(dir, file), fs.readFileSync(file)];
    }));
}

test('reimport.sh packages newly locked runtime dependencies before swapping the transformer', () => {
  const run = reimport('', (f, env) => composerFixture(f, env, true), (plugin, run) => {
    assert.equal(run.status, 0, run.stderr);
    const vendor = path.join(plugin, 'vendor');
    assert.equal(fs.readFileSync(path.join(vendor, 'fixture', 'runtime', 'marker.php'), 'utf8'), '<?php // fixture package');
    assert.ok(!fs.existsSync(path.join(vendor, 'fixture', 'dev')), 'excludes dev dependencies');
    assert.ok(!fs.existsSync(path.join(vendor, 'release-only.php')), 'replaces release vendor rather than merging it');
    assert.ok(!fs.existsSync(path.join(vendor, 'automattic', 'blocks-engine-php-transformer', 'marker.php')), 'replaces the locked transformer rather than overlaying it');
  });
  assert.equal(run.slot, 'candidate\n');
});

test('reimport.sh packages the same files when candidate Composer files match the release', () => {
  let legacy;
  const run = reimport('', (f, env) => {
    composerFixture(f, env, false);
    const source = env.SSI_SOURCE;
    for (const file of ['composer.json', 'composer.lock']) fs.renameSync(path.join(source, file), path.join(f.root, file));
    const oldRun = runReimport(f, env, (plugin) => { legacy = fileContents(plugin); });
    assert.equal(oldRun.status, 0, oldRun.stderr);
    for (const file of ['composer.json', 'composer.lock']) fs.renameSync(path.join(f.root, file), path.join(source, file));
  }, (plugin, run) => {
    assert.equal(run.status, 0, run.stderr);
    assert.deepEqual(fileContents(plugin), legacy);
  });
  assert.equal(run.slot, 'candidate\n');
});
