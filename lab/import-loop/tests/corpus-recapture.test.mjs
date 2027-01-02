// SSI#3746: corpus.mjs recapture refreshes frozen captures with the latest
// capture client, keeps the previous capture beside each site and records its
// baseline under the current trunk's baseline, reporting `before` from it; a
// site whose new capture fails keeps its capture and baseline.
import { execFileSync } from 'node:child_process';
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { captureIdentity, recaptureCorpus, staleBaselines } from '../corpus.mjs';
import { corpusCheck } from '../corpus-check.mjs';

const loop = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const options = JSON.parse(fs.readFileSync(path.join(loop, 'compare-client.json'), 'utf8')).capture_options;
const NEW = 'https://example.test/data-liberation-0.50.0.tgz';
const receipt = (version, pkg = `https://example.test/data-liberation-${version}.tgz`) => JSON.stringify({ producer: { name: 'data-liberation', version, package: pkg }, captureOptions: options });
const cell = pass => ({ route: '/', width: 390, verified: true, pass, scores: [] });

const TRUNK = 'a'.repeat(40);
// The current trunk's baseline, as the corpus check keys it; the site folder has no expected.json.
const baselineOf = dir => path.join(dir, '.baselines', `${TRUNK.slice(0, 12)}-v1.48.22`);
const OLD = 'https://example.test/data-liberation-0.42.0.tgz';
function corpus() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-'));
  fs.mkdirSync(path.join(dir, 'agency', 'capture'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'agency', 'capture', 'capture-receipt.json'), receipt('0.42.0'));
  fs.writeFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'old');
  fs.mkdirSync(baselineOf(dir), { recursive: true });
  fs.writeFileSync(path.join(baselineOf(dir), 'agency.json'), JSON.stringify({ client_package: OLD, cells: [cell(false), cell(true)] }));
  return dir;
}
const args = dir => ({ corpus: dir, sites: 'agency', 'blocks-engine': '/src/blocks-engine', 'ssi-zip': '/tmp/ssi.zip' });
const trunk = dir => async () => ({ baseline: baselineOf(dir), zip: '/tmp/release/static-site-importer.zip', cleanup: () => {} });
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
    fs.writeFileSync(path.join(recordArgs.baseline, 'agency.json'), JSON.stringify({ client_package: client, cells: [cell(true), cell(true)] }));
    return { sites: [{ site: 'agency', unmeasured: [], regressions: [] }] };
  };
  const result = await recaptureCorpus(args(dir), { capture: capture(calls), record, trunk: trunk(dir) });
  assert.deepEqual(calls, [{ pkg: NEW, url: 'https://startbootstrap.github.io/startbootstrap-agency/' }]);
  assert.equal(records.length, 1);
  assert.equal(records[0].sites, 'agency');
  assert.equal(records[0].baseline, baselineOf(dir));
  assert.equal(records[0]['ssi-zip'], '/tmp/release/static-site-importer.zip');
  assert.equal(result.failed, false);
  const [site] = result.sites;
  assert.equal(site.status, 'recaptured');
  assert.equal(site.old_client, '0.42.0');
  assert.equal(site.new_client, '0.50.0');
  assert.equal(site.baseline, baselineOf(dir));
  assert.deepEqual(site.before, { cells: 2, measured: 2, passed: 1 });
  assert.deepEqual(site.after, { cells: 2, measured: 2, passed: 2 });
  assert.equal(site.previous, path.join(dir, 'agency.pre-0.42.0'));
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'utf8'), 'new');
  assert.equal(JSON.parse(fs.readFileSync(path.join(baselineOf(dir), 'agency.json'), 'utf8')).client_package, NEW);
  assert.equal(fs.readFileSync(path.join(dir, 'agency.pre-0.42.0', 'capture', 'page.html'), 'utf8'), 'old');
  // No scratch capture is left in the corpus.
  assert.deepEqual(fs.readdirSync(dir).sort(), ['.baselines', 'agency', 'agency.pre-0.42.0']);
});

test('a capture already made by the latest client and options is current', async () => {
  const dir = corpus();
  fs.writeFileSync(path.join(dir, 'agency', 'capture', 'capture-receipt.json'), receipt('0.50.0', NEW));
  const result = await recaptureCorpus(args(dir), { capture: { package: async () => NEW, run: async () => assert.fail('captured again') }, record: async () => assert.fail('recorded'), trunk: trunk(dir) });
  assert.equal(result.sites[0].status, 'current');
  assert.deepEqual(result.sites[0].before, { cells: 2, measured: 2, passed: 1 });
  assert.equal(result.failed, false);
});

test('an unreachable URL keeps the old capture and baseline (capture.sh)', async () => {
  const dir = corpus();
  const before = fs.readFileSync(path.join(baselineOf(dir), 'agency.json'), 'utf8');
  // The client cannot reach the source: it exits 1 and keeps no capture.
  const bin = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-bin-'));
  fs.writeFileSync(path.join(bin, 'gh'), `#!/bin/bash\necho ${NEW}\n`, { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'npx'), '#!/bin/bash\necho "getaddrinfo ENOTFOUND" >&2\nexit 1\n', { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'curl'), '#!/bin/bash\nexit 23\n', { mode: 0o755 }); // Unwritable download cache: use the original spec.
  const { PATH, IMPORT_LOOP_STUDIO_HOME: studioHome } = process.env;
  process.env.PATH = `${bin}:${PATH}`;
  process.env.IMPORT_LOOP_STUDIO_HOME = path.join(bin, 'studio-home');
  let result;
  try {
    result = await recaptureCorpus(args(dir), { record: async () => assert.fail('recorded a failed capture'), trunk: trunk(dir) });
  } finally {
    process.env.PATH = PATH;
    if (studioHome === undefined) delete process.env.IMPORT_LOOP_STUDIO_HOME;
    else process.env.IMPORT_LOOP_STUDIO_HOME = studioHome;
    fs.rmSync(bin, { recursive: true, force: true });
  }
  assert.equal(result.client_package, NEW);
  assert.equal(result.failed, true);
  assert.equal(result.sites[0].status, 'failed');
  assert.match(result.sites[0].error, /kept no capture/);
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'utf8'), 'old');
  assert.equal(fs.readFileSync(path.join(baselineOf(dir), 'agency.json'), 'utf8'), before);
  assert.deepEqual(fs.readdirSync(dir).sort(), ['.baselines', 'agency']);
});

test('a new capture record cannot measure keeps the old capture and baseline', async () => {
  const dir = corpus();
  const before = fs.readFileSync(path.join(baselineOf(dir), 'agency.json'), 'utf8');
  const record = async () => ({ sites: [{ site: 'agency', unmeasured: ['no measured cells'], regressions: [] }] });
  const result = await recaptureCorpus(args(dir), { capture: capture(), record, trunk: trunk(dir) });
  assert.equal(result.failed, true);
  assert.equal(result.sites[0].status, 'failed');
  assert.equal(result.sites[0].new_client, '0.50.0');
  assert.match(result.sites[0].error, /no measured cells/);
  assert.deepEqual(result.sites[0].after, result.sites[0].before);
  assert.equal(fs.readFileSync(path.join(dir, 'agency', 'capture', 'page.html'), 'utf8'), 'old');
  assert.equal(fs.readFileSync(path.join(baselineOf(dir), 'agency.json'), 'utf8'), before);
  assert.deepEqual(fs.readdirSync(dir).sort(), ['.baselines', 'agency']);
});

test('without --baseline, recapture reports before and records under the current trunk and release baseline', async () => {
  const dir = corpus();
  // A Blocks Engine trunk checkout and a release zip, as corpus-pr.mjs keys its baseline.
  const be = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-be-'));
  fs.writeFileSync(path.join(be, 'php-transformer.php'), '<?php');
  const git = (...a) => execFileSync('git', ['-C', be, ...a], { encoding: 'utf8' }).trim();
  git('init', '-q');
  git('-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-q', '--allow-empty', '-m', 'trunk');
  const sha = git('rev-parse', 'HEAD');
  const release = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-zip-'));
  fs.mkdirSync(path.join(release, 'static-site-importer'));
  fs.writeFileSync(path.join(release, 'static-site-importer', 'static-site-importer.php'), '<?php\n/**\n * Version: 1.48.22\n */\n');
  execFileSync('zip', ['-qr', 'ssi.zip', 'static-site-importer'], { cwd: release });
  const baseline = path.join(dir, '.baselines', `${sha.slice(0, 12)}-v1.48.22`);
  fs.mkdirSync(baseline, { recursive: true });
  fs.writeFileSync(path.join(baseline, 'agency.json'), JSON.stringify({ client_package: OLD, cells: [cell(false), cell(false)] }));
  const records = [];
  const record = async recordArgs => {
    records.push(recordArgs);
    assert.equal(fs.existsSync(recordArgs['ssi-zip']), true);
    fs.writeFileSync(path.join(recordArgs.baseline, 'agency.json'), JSON.stringify({ client_package: NEW, cells: [cell(true), cell(false)] }));
    return { sites: [{ site: 'agency', unmeasured: [] }] };
  };
  const result = await recaptureCorpus({ ...args(dir), 'blocks-engine': be, 'ssi-zip': path.join(release, 'ssi.zip') }, { capture: capture(), record });
  assert.equal(records[0].baseline, baseline);
  const [site] = result.sites;
  assert.equal(site.status, 'recaptured');
  assert.deepEqual(site.before, { cells: 2, measured: 2, passed: 0 });
  assert.deepEqual(site.after, { cells: 2, measured: 2, passed: 1 });
  // The release zip copied for record is dropped afterwards.
  assert.equal(fs.existsSync(records[0]['ssi-zip']), false);
});

// After a recapture, a baseline recorded from the previous capture (another
// trunk's, recorded once per trunk and release) no longer matches the site's
// capture: the next corpus check records it again before any head replays.
async function checkAfterRecapture(recorder, recapture = true) {
  const dir = corpus();
  const record = async recordArgs => {
    fs.writeFileSync(path.join(recordArgs.baseline, 'agency.json'), JSON.stringify({ client_package: NEW, cells: [cell(true)] }));
    return { sites: [{ site: 'agency', unmeasured: [] }] };
  };
  // A baseline at an older trunk, already recorded from the previous capture.
  const older = path.join(dir, '.baselines', `${'b'.repeat(12)}-v1.48.22`);
  fs.mkdirSync(older, { recursive: true });
  fs.writeFileSync(path.join(older, 'agency.json'), JSON.stringify({ client_package: OLD, cells: [cell(false)] }));
  fs.writeFileSync(path.join(older, '.recorded.json'), JSON.stringify({ unmeasured: [] }));
  if (recapture) await recaptureCorpus(args(dir), { capture: capture(), record, trunk: trunk(dir) });
  const calls = [];
  const runCorpus = (mode, extra) => {
    calls.push([mode, extra]);
    return mode === 'record' ? recorder(older, extra) : { sites: [{ site: 'agency', regressions: [], improvements: [], unmeasured: [] }] };
  };
  const triage = { trunk: 'b'.repeat(40), bases: { 'static-site-importer': 'v1.48.22' }, transformer: '/trunk/php-transformer', reimport: {} };
  const verdict = { failing: [], reasons: [] };
  const { summary } = await corpusCheck({ corpus: dir, triage, here: '/x', log: () => {}, runCorpus, heads: [{ verdict, key: 'pr', transformer: '/head/php-transformer' }] });
  return { dir, older, calls, summary, verdict };
}

test('a recaptured site\'s stale baseline is recorded again by the next corpus check', async () => {
  const { older, calls, summary, verdict } = await checkAfterRecapture((baseline, extra) => {
    // Record measures the site's current capture and names it by its receipt's digest.
    const capture = path.join(path.dirname(path.dirname(baseline)), 'agency', 'capture');
    fs.writeFileSync(path.join(baseline, 'agency.json'), JSON.stringify({ client_package: NEW, capture: captureIdentity(capture), cells: [cell(true)] }));
    return { sites: [{ site: 'agency', unmeasured: [] }] };
  });
  assert.deepEqual(calls.map(([mode, extra]) => [mode, extra.at(-1)]), [['record', 'agency'], ['replay', 'agency']]);
  assert.equal(calls[0][1][calls[0][1].indexOf('--baseline') + 1], older);
  assert.deepEqual(summary.sites, ['agency']);
  assert.deepEqual(summary.unbaselined, []);
  assert.equal(JSON.parse(fs.readFileSync(path.join(older, 'agency.json'), 'utf8')).client_package, NEW);
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(older, '.recorded.json'), 'utf8')).rerecorded, ['agency']);
  assert.deepEqual(verdict.reasons, []);
});

test('a legacy palette baseline is recorded from trunk before replay, not treated as a loss', async () => {
  for (const count of [0, 56]) {
    const { older, calls, verdict } = await checkAfterRecapture((baseline) => {
      const palette = { textColor: count };
      fs.writeFileSync(path.join(baseline, 'agency.json'), JSON.stringify({ client_package: OLD, metrics: { palette, custom: palette } }));
      return { sites: [{ site: 'agency' }] };
    }, false);
    assert.deepEqual(calls.map(([mode, extra]) => [mode, extra[extra.indexOf('--blocks-engine') + 1]]), [['record', '/trunk/php-transformer'], ['replay', '/head/php-transformer']]);
    assert.equal(JSON.parse(fs.readFileSync(path.join(older, 'agency.json'))).metrics.palette.textColor, count);
    assert.deepEqual(verdict.failing, []);
  }
});

test('a stale baseline that cannot be recorded again is dropped and reported, never replayed', async () => {
  const { older, calls, summary, verdict } = await checkAfterRecapture(() => ({ sites: [{ site: 'agency', unmeasured: ['no measured cells'] }] }));
  assert.deepEqual(calls.map(([mode]) => mode), ['record']);
  assert.equal(fs.existsSync(path.join(older, 'agency.json')), false);
  assert.deepEqual(summary.sites, []);
  assert.deepEqual(summary.unbaselined, ['agency: recaptured, and its baseline could not be recorded again: no measured cells']);
  assert.match(verdict.reasons[0], /no measured baseline/);
});

test('a baseline names its capture by the receipt digest, so a recapture by the same client makes it stale', () => {
  const dir = corpus();
  const capturePath = path.join(dir, 'agency', 'capture');
  fs.writeFileSync(path.join(baselineOf(dir), 'agency.json'), JSON.stringify({ client_package: OLD, capture: captureIdentity(capturePath), cells: [] }));
  assert.deepEqual(staleBaselines(dir, baselineOf(dir), ['agency']), []);
  // The same client captures again: a new receipt (its timestamps differ).
  fs.writeFileSync(path.join(capturePath, 'capture-receipt.json'), JSON.stringify({ ...JSON.parse(receipt('0.42.0')), capturedAt: '2025-01-02' }));
  assert.deepEqual(staleBaselines(dir, baselineOf(dir), ['agency']), ['agency']);
});
