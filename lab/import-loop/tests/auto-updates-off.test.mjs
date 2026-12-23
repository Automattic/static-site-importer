import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

// #3748: a background WordPress core update wrote <site>/.maintenance mid-import
// and was cut off when the site's server stopped. Every site the loop creates
// for measurement has background updates off (AUTOMATIC_UPDATER_DISABLED) before
// it serves a request or runs the importer.
const repo = path.resolve(new URL('../../..', import.meta.url).pathname);
const gate = path.join(repo, 'lab', 'import-loop', 'gates', 'reimport.sh');

// A stand-in Studio CLI (IMPORT_LOOP_STUDIO). At every WP-CLI call it loads the
// site's mu-plugins with real PHP, as WordPress does before any update check,
// and records whether WordPress's background-update switch is off.
const FAKE_STUDIO = `#!/usr/bin/env bash
set -eu
cmd="$1 $2"; path=''
if [ "$1" = wp ]; then path=\${2#--path=}; fi
shift 2; args=("$@")
while [ $# -gt 0 ]; do case $1 in --path) path=$2; shift ;; esac; shift; done
updater() {
  php -r 'foreach (glob($argv[1] . "/wp-content/mu-plugins/*.php") ?: [] as $f) { require $f; }
    echo (defined("AUTOMATIC_UPDATER_DISABLED") && AUTOMATIC_UPDATER_DISABLED) ? "disabled" : "enabled";' "$path"
}
case $cmd in
  'site create') mkdir -p "$path"; echo "site create \${args[*]}" >> "$FAKE_STUDIO_LOG" ;;
  'wp --path='*) echo "wp \${args[0]} \${args[1]} updater=$(updater)" >> "$FAKE_STUDIO_LOG"; if [ "\${args[0]}" = config ]; then echo '""'; else echo '{"status":"imported"}'; fi ;;
  'site start') echo "site start updater=$(updater)" >> "$FAKE_STUDIO_LOG" ;;
  'site status') echo '{"siteUrl": "http://127.0.0.1:9/"}' ;;
  'site stop' | 'site delete') ;;
  *) echo "unexpected: $cmd" >&2; exit 1 ;;
esac
`;

test('reimport.sh creates its Studio site with WordPress background updates disabled before the import', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'auto-updates-off-'));
  try {
    const studio = path.join(root, 'studio');
    fs.writeFileSync(studio, FAKE_STUDIO, { mode: 0o755 });
    const transformer = path.join(root, 'php-transformer');
    for (const dir of ['src', 'resources']) fs.mkdirSync(path.join(transformer, dir), { recursive: true });
    for (const file of ['php-transformer.php', 'composer.json', 'VERSION']) fs.writeFileSync(path.join(transformer, file), '');
    const capture = path.join(root, 'capture');
    fs.mkdirSync(capture);
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ title: 'Fixture' }));
    const composer = path.join(root, 'zip', 'static-site-importer', 'vendor', 'composer');
    fs.mkdirSync(composer, { recursive: true });
    for (const file of ['autoload_classmap.php', 'autoload_static.php']) fs.writeFileSync(path.join(composer, file), '<?php\n');
    const zip = path.join(root, 'ssi.zip');
    assert.equal(spawnSync('zip', ['-qr', zip, 'static-site-importer'], { cwd: path.join(root, 'zip') }).status, 0);
    const log = path.join(root, 'studio.log');
    const site = path.join(root, 'site');

    const run = spawnSync('bash', [gate, transformer, capture, site], {
      encoding: 'utf8',
      env: { ...process.env, IMPORT_LOOP_STUDIO: studio, IMPORT_LOOP_STUDIO_HOME: path.join(root, 'studio-home'), FAKE_STUDIO_LOG: log, SSI_ZIP: zip, SSI_SOURCE: '' },
    });
    assert.equal(run.status, 0, run.stderr);
    const calls = fs.readFileSync(log, 'utf8').trim().split('\n');
    // Created stopped, so no request reaches WordPress before the switch is set.
    assert.match(calls[0], /^site create .*--start=false/);
    const importCall = calls.find((call) => call.startsWith('wp static-site-importer import'));
    assert.equal(importCall, 'wp static-site-importer import updater=disabled');
    for (const call of calls.slice(1)) assert.match(call, /updater=disabled$/, `every WordPress run sees updates off: ${call}`);
    assert.ok(calls.some((call) => call.startsWith('site start')), 'the served site keeps updates off');
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});
