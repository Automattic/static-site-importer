import test from 'node:test';
import assert from 'node:assert/strict';
import { execFile, spawnSync } from 'node:child_process';
import { promisify } from 'node:util';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const studioSh = new URL('../studio.sh', import.meta.url).pathname;

// A Studio CLI that logs each call and answers `site list --format json` with
// the sites in $FAKE_SITES (one path per line), after a banner line as Studio does.
function fixture({ failList = false, failDelete = false } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'studio-reap-'));
  const bin = path.join(dir, 'studio');
  const log = path.join(dir, 'calls.log');
  const sites = path.join(dir, 'sites');
  fs.writeFileSync(bin, `#!/usr/bin/env bash
echo "$*" >> ${JSON.stringify(log)}
case "$1 $2" in
  'site list')
    ${failList ? 'exit 1' : ''}
    echo 'Loading sites…'
    node -e 'const fs = require("fs"); console.log(JSON.stringify(fs.readFileSync(process.argv[1], "utf8").split("\\n").filter(Boolean).map((p, i) => ({ id: String(i), name: "s" + i, path: p }))))' ${JSON.stringify(sites)} ;;
  'site delete') ${failDelete ? 'exit 1' : ':'} ;;
esac
`, { mode: 0o755 });
  const live = path.join(dir, 'live');
  fs.mkdirSync(live);
  const gone = [path.join(dir, 'gone-a'), path.join(dir, 'gone b')];
  fs.writeFileSync(sites, [live, ...gone].join('\n'));
  const run = (...args) => spawnSync('bash', [studioSh, ...args], {
    encoding: 'utf8',
    env: { ...process.env, IMPORT_LOOP_STUDIO: bin, IMPORT_LOOP_STUDIO_HOME: path.join(dir, 'home'), IMPORT_LOOP_WP_VERSION: '6.9' },
  });
  const calls = () => fs.readFileSync(log, 'utf8').trim().split('\n');
  return { dir, live, gone, run, calls };
}

test('parallel creates reserve separate Studio port blocks and honor overrides', async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'studio-ports-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const bin = path.join(dir, 'studio');
  fs.writeFileSync(bin, '#!/bin/sh\n[ "$2" != create ] || printf "%s\\n" "${STUDIO_BASE_PORT-unset}"\n', { mode: 0o755 });
  const env = { ...process.env, IMPORT_LOOP_STUDIO: bin };
  delete env.STUDIO_BASE_PORT;
  const base = async (home, extra) => (await promisify(execFile)('bash', [studioSh, 'site', 'create', '--no-start'], {
    env: { ...env, IMPORT_LOOP_STUDIO_HOME: path.join(dir, home), ...extra }, timeout: 35_000,
  })).stdout.trim();
  const [a, b, again] = await Promise.all([base('a'), base('b'), base('a')]);
  for (const port of [a, b]) assert.ok(Number(port) >= 10000 && Number(port) + 499 <= 32767, port);
  assert.ok(Math.abs(a - b) >= 500, `overlapping blocks at ${a} and ${b}`);
  assert.equal(again, a);
  assert.equal(await base('a', { STUDIO_BASE_PORT: '23456' }), '23456');
  assert.equal(await base('a'), a);
});

test('site create and site start reap registered sites whose directory is gone', async (t) => {
  for (const verb of ['create', 'start']) {
    await t.test(`site ${verb}`, () => {
      const { dir, live, gone, run, calls } = fixture();
      try {
        const target = path.join(dir, 'new');
        const result = run('site', verb, '--path', target);
        assert.equal(result.status, 0, result.stderr);
        const log = calls();
        assert.equal(log[0], 'site list --format json');
        assert.equal(log[1], `site delete --no-files ${gone.join(' ')}`);
        assert.ok(!log[1].includes(live), 'a site whose directory exists is left alone');
        assert.ok(log[2].startsWith(`site ${verb} --path ${target}`));
        assert.equal(log.length, 3);
      } finally { fs.rmSync(dir, { recursive: true, force: true }); }
    });
  }
});

test('no site delete when every registered directory exists', () => {
  const { dir, live, run, calls } = fixture();
  try {
    fs.writeFileSync(path.join(dir, 'sites'), live);
    assert.equal(run('site', 'start', '--path', live).status, 0);
    assert.deepEqual(calls(), ['site list --format json', `site start --path ${live}`]);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('a failed reap never blocks the create or start', async (t) => {
  for (const failure of [{ failList: true }, { failDelete: true }]) {
    await t.test(Object.keys(failure)[0], () => {
      const { dir, run, calls } = fixture(failure);
      try {
        const target = path.join(dir, 'new');
        const result = run('site', 'start', '--path', target);
        assert.equal(result.status, 0, result.stderr);
        assert.equal(calls().at(-1), `site start --path ${target}`);
      } finally { fs.rmSync(dir, { recursive: true, force: true }); }
    });
  }
});

test('other commands do not reap', () => {
  const { dir, run, calls } = fixture();
  try {
    assert.equal(run('site', 'stop', '--path', dir).status, 0);
    assert.deepEqual(calls(), [`site stop --path ${dir}`]);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});
