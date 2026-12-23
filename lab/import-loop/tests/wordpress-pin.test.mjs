import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

// #3778: Studio's `latest` WordPress moved from 7.1.5 to 7.2 mid-run, and every
// later import changed with it. The reimport gate creates its site on the
// loop's pinned WordPress version (loop.json `wp_version`), or the version the
// run passes (IMPORT_LOOP_WP_VERSION), and records it beside the receipt.
const repo = path.resolve(new URL('../../..', import.meta.url).pathname);
const gate = path.join(repo, 'lab', 'import-loop', 'gates', 'reimport.sh');
const pinned = JSON.parse(fs.readFileSync(path.join(repo, 'lab', 'import-loop', 'loop.json'), 'utf8')).inputs.wp_version.default;

// A stand-in Studio CLI (IMPORT_LOOP_STUDIO) that logs `site create` arguments.
const FAKE_STUDIO = `#!/usr/bin/env bash
set -eu
cmd="$1 $2"; path=''
if [ "$1" = wp ]; then path=\${2#--path=}; fi
shift 2; args=("$@")
while [ $# -gt 0 ]; do case $1 in --path) path=$2; shift ;; esac; shift; done
case $cmd in
  'site create') mkdir -p "$path"; echo "site create \${args[*]}" >> "$FAKE_STUDIO_LOG" ;;
  'wp --path='*) if [ "\${args[0]}" = config ]; then echo '""'; else echo '{"status":"imported"}'; fi ;;
  'site status') echo '{"siteUrl": "http://127.0.0.1:9/"}' ;;
  'site start' | 'site stop' | 'site delete') ;;
  *) echo "unexpected: $cmd" >&2; exit 1 ;;
esac
`;

test('reimport.sh creates its Studio site on the pinned WordPress version, never Studio latest', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'wordpress-pin-'));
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

    const create = (name, version) => {
      const log = path.join(root, `${name}.log`), site = path.join(root, name);
      const { IMPORT_LOOP_WP_VERSION: _, ...env } = process.env;
      const run = spawnSync('bash', [gate, transformer, capture, site], {
        encoding: 'utf8',
        env: { ...env, ...(version ? { IMPORT_LOOP_WP_VERSION: version } : {}), IMPORT_LOOP_STUDIO: studio, IMPORT_LOOP_STUDIO_HOME: path.join(root, 'studio-home'), FAKE_STUDIO_LOG: log, SSI_ZIP: zip, SSI_SOURCE: '' },
      });
      assert.equal(run.status, 0, run.stderr);
      const created = fs.readFileSync(log, 'utf8').trim().split('\n').filter((call) => call.startsWith('site create'));
      return { created, recorded: fs.readFileSync(path.join(site, '.studio-import', 'wordpress-version'), 'utf8').trim() };
    };

    // The default is an explicit release from loop.json, not `latest`.
    assert.match(pinned, /^\d+\.\d+(\.\d+)?$/);
    const byDefault = create('default-site');
    assert.equal(byDefault.created.length, 1);
    assert.match(byDefault.created[0], new RegExp(`--wp ${pinned.replace(/\./g, '\\.')}$`));
    assert.equal(byDefault.recorded, pinned);
    // A run's `wp_version` input reaches `site create` as given.
    const given = create('given-site', '7.2');
    assert.match(given.created[0], /--wp 7\.2$/);
    assert.equal(given.created[0].match(/--wp/g).length, 1);
    assert.equal(given.recorded, '7.2');
  } finally {
    fs.rmSync(root, { recursive: true, force: true });
  }
});
