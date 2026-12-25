import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { provisionWordPress, PINNED } from '../lib/disposable-wordpress.mjs';
import { PINNED as releaseInputs } from './run-release-import-gate.mjs';

function isolateDownloadCache(t, directory) {
  const previous = process.env.SSI_DOWNLOAD_CACHE_DIR;
  const cache = path.join(directory, 'cache');
  process.env.SSI_DOWNLOAD_CACHE_DIR = cache;
  t.after(() => {
    if (previous === undefined) delete process.env.SSI_DOWNLOAD_CACHE_DIR;
    else process.env.SSI_DOWNLOAD_CACHE_DIR = previous;
  });
  return cache;
}

test('release gate uses shared pinned inputs and partial provisioning is destroyed', async t => {
  assert.equal(releaseInputs, PINNED);
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-provision-'));
  const cache = isolateDownloadCache(t, directory);
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  fs.mkdirSync(cache);
  // A corrupted archive must not be accepted or replaced with unverified bytes.
  const archive = path.join(cache, PINNED.wordpressSha256);
  fs.writeFileSync(archive, 'corrupted');
  const fetch = t.mock.method(globalThis, 'fetch', async () => new Response('not the pinned archive'));
  await assert.rejects(provisionWordPress({ workDir: directory }), /sha256 mismatch/);
  assert.equal(fetch.mock.callCount(), 1);
  assert.equal(fs.existsSync(path.join(directory, 'runtime')), false);
  assert.equal(fs.readFileSync(archive, 'utf8'), 'corrupted');
});

test('pinned downloads retry brief outages without bypassing integrity checks', async t => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-provision-retry-'));
  isolateDownloadCache(t, directory);
  const originalFetch = globalThis.fetch;
  let attempts = 0;
  try {
    globalThis.fetch = async () => {
      if (++attempts < 4) throw new TypeError('fetch failed');
      if (attempts < 5) return new Response(null, { status: 502 });
      return new Response('not the pinned archive');
    };
    await assert.rejects(provisionWordPress({ workDir: directory }), /sha256 mismatch/);
    assert.equal(attempts, 5);
    assert.equal(fs.existsSync(path.join(directory, 'runtime')), false);
    attempts = 0;
    globalThis.fetch = async () => { attempts++; throw new TypeError('fetch failed'); };
    await assert.rejects(provisionWordPress({ workDir: directory }), /fetch failed/);
    assert.equal(attempts, 5, 'persistent failures stop after five attempts');
    attempts = 0;
    globalThis.fetch = async () => { attempts++; return new Response(null, { status: 404 }); };
    await assert.rejects(provisionWordPress({ workDir: directory }), /HTTP 404/);
    assert.equal(attempts, 1, 'a missing file is not an outage');
    assert.equal(fs.existsSync(path.join(directory, 'runtime')), false);
  } finally {
    globalThis.fetch = originalFetch;
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('provisioning refuses to reuse an existing runtime without deleting it', async () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-provision-'));
  try {
    fs.mkdirSync(path.join(directory, 'runtime'));
    const marker = path.join(directory, 'runtime', 'owner');
    fs.writeFileSync(marker, 'existing');
    await assert.rejects(provisionWordPress({ workDir: directory }), /must be fresh/);
    assert.equal(fs.readFileSync(marker, 'utf8'), 'existing');
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('a second provision with a fresh work directory reuses cached downloads', async t => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-provision-cache-'));
  let second;
  try {
    // Let the first provision warm the shared cache if it is cold.
    const first = await provisionWordPress({ workDir: path.join(directory, 'first') });
    await first.close();
    const fetch = t.mock.method(globalThis, 'fetch', async () => new Response(null, { status: 503 }));
    second = await provisionWordPress({ workDir: path.join(directory, 'second') });
    assert.equal(fetch.mock.callCount(), 0);
  } finally {
    await second?.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('WP-CLI output is not truncated by a fixed buffer', async () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-provision-'));
  let runtime;
  try {
    runtime = await provisionWordPress({ workDir: directory });
    // A whole-site inventory or theme snapshot exceeds Node's 1 MiB default.
    assert.equal(runtime.wpRun(['eval', 'echo str_repeat("x", 2 * 1024 * 1024);']).stdout.length, 2 * 1024 * 1024);
  } finally {
    await runtime?.close();
    fs.rmSync(directory, { recursive: true, force: true });
  }
});
