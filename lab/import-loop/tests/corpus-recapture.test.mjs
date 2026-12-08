// SSI#3746: corpus.mjs recapture refreshes frozen captures with the latest
// capture client, keeps the previous capture beside each site and records its
// baseline; a site whose new capture fails keeps its capture and baseline.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { recaptureCorpus } from '../corpus.mjs';

const loop = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const options = JSON.parse(fs.readFileSync(path.join(loop, 'compare-client.json'), 'utf8')).capture_options;
const NEW = 'https://example.test/data-liberation-0.50.0.tgz';
const receipt = (version, pkg = `https://example.test/data-liberation-${version}.tgz`) => JSON.stringify({ producer: { name: 'data-liberation', version, package: pkg }, captureOptions: options });
const cell = pass => ({ route: '/', width: 390, verified: true, pass, scores: [] });

function corpus() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-'));
  fs.mkdirSync(path.join(dir, 'agency', 'capture'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'agency', 'capture', 'capture-receipt.json'), receipt('0.42.0'));
  fs.writeFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'old');
  fs.writeFileSync(path.join(dir, 'agency', 'expected.json'), JSON.stringify({ client_package: 'old', cells: [cell(false), cell(true)] }));
  return dir;
}
const args = dir => ({ corpus: dir, sites: 'agency', 'blocks-engine': '/src/blocks-engine', 'ssi-zip': '/tmp/ssi.zip' });
// The capture client writes <scratch>-source/<host>/ as Data Liberation Agent does.
const capture = (calls = []) => ({
  package: async () => NEW,
  run: async (pkg, url, scratch) => {
    calls.push({ pkg, url });
    const kept = path.join(`${scratch}-source`, 'startbootstrap.github.io-startbootstrap-agency');
    fs.mkdirSync(kept, { recursive: true });
    fs.writeFileSync(path.join(kept, 'capture-receipt.json'), receipt('0.50.0', pkg));
    fs.writeFileSync(path.join(kept, 'page.html'), 'new');
    return kept;
  },
});

test('recapture captures with the latest client, keeps the previous capture beside it and records the baseline', async () => {
  const dir = corpus(), calls = [], records = [];
  const record = async recordArgs => {
    records.push(recordArgs);
    // Record measures the new capture: its receipt names the new client.
    const client = JSON.parse(fs.readFileSync(path.join(dir, 'agency', 'capture', 'capture-receipt.json'), 'utf8')).producer.package;
    fs.writeFileSync(path.join(dir, 'agency', 'expected.json'), JSON.stringify({ client_package: client, cells: [cell(true), cell(true)] }));
    return { sites: [{ site: 'agency', unmeasured: [], regressions: [] }] };
  };
  const result = await recaptureCorpus(args(dir), { capture: capture(calls), record });
  assert.deepEqual(calls, [{ pkg: NEW, url: 'https://startbootstrap.github.io/startbootstrap-agency/' }]);
  assert.equal(records.length, 1);
  assert.equal(records[0].sites, 'agency');
  assert.equal(records[0]['ssi-zip'], '/tmp/ssi.zip');
  assert.equal(result.failed, false);
  const [site] = result.sites;
  assert.equal(site.status, 'recaptured');
  assert.equal(site.old_client, '0.42.0');
  assert.equal(site.new_client, '0.50.0');
  assert.deepEqual(site.before, { cells: 2, measured: 2, passed: 1 });
  assert.deepEqual(site.after, { cells: 2, measured: 2, passed: 2 });
  assert.equal(site.previous, path.join(dir, 'agency.pre-0.42.0'));
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'utf8'), 'new');
  assert.equal(JSON.parse(fs.readFileSync(path.join(dir, 'agency', 'expected.json'), 'utf8')).client_package, NEW);
  assert.equal(fs.readFileSync(path.join(dir, 'agency.pre-0.42.0', 'capture', 'page.html'), 'utf8'), 'old');
  assert.equal(JSON.parse(fs.readFileSync(path.join(dir, 'agency.pre-0.42.0', 'expected.json'), 'utf8')).client_package, 'old');
  // No scratch capture is left in the corpus.
  assert.deepEqual(fs.readdirSync(dir).sort(), ['agency', 'agency.pre-0.42.0']);
});

test('a capture already made by the latest client and options is current', async () => {
  const dir = corpus();
  fs.writeFileSync(path.join(dir, 'agency', 'capture', 'capture-receipt.json'), receipt('0.50.0', NEW));
  const result = await recaptureCorpus(args(dir), { capture: { package: async () => NEW, run: async () => assert.fail('captured again') }, record: async () => assert.fail('recorded') });
  assert.equal(result.sites[0].status, 'current');
  assert.equal(result.failed, false);
});

test('an unreachable URL keeps the old capture and baseline (capture.sh)', async () => {
  const dir = corpus();
  const before = fs.readFileSync(path.join(dir, 'agency', 'expected.json'), 'utf8');
  // The client cannot reach the source: it exits 1 and keeps no capture.
  const bin = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-bin-'));
  fs.writeFileSync(path.join(bin, 'gh'), `#!/bin/bash\necho ${NEW}\n`, { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'npx'), '#!/bin/bash\necho "getaddrinfo ENOTFOUND" >&2\nexit 1\n', { mode: 0o755 });
  const PATH = process.env.PATH;
  process.env.PATH = `${bin}:${PATH}`;
  let result;
  try {
    result = await recaptureCorpus(args(dir), { record: async () => assert.fail('recorded a failed capture') });
  } finally {
    process.env.PATH = PATH;
  }
  assert.equal(result.client_package, NEW);
  assert.equal(result.failed, true);
  assert.equal(result.sites[0].status, 'failed');
  assert.match(result.sites[0].error, /kept no capture/);
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'utf8'), 'old');
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'expected.json'), 'utf8'), before);
  assert.deepEqual(fs.readdirSync(dir), ['agency']);
});

test('a new capture record cannot measure keeps the old capture and baseline', async () => {
  const dir = corpus();
  const before = fs.readFileSync(path.join(dir, 'agency', 'expected.json'), 'utf8');
  const record = async () => ({ sites: [{ site: 'agency', unmeasured: ['no measured cells'], regressions: [] }] });
  const result = await recaptureCorpus(args(dir), { capture: capture(), record });
  assert.equal(result.failed, true);
  assert.equal(result.sites[0].status, 'failed');
  assert.equal(result.sites[0].new_client, '0.50.0');
  assert.match(result.sites[0].error, /no measured cells/);
  assert.deepEqual(result.sites[0].after, result.sites[0].before);
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'utf8'), 'old');
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'expected.json'), 'utf8'), before);
  assert.deepEqual(fs.readdirSync(dir), ['agency']);
});
