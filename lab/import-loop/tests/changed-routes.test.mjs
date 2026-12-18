// #3942: acceptance recompares only the routes whose served output changed.
// A tiny fixture site (tests/fixtures/changed-routes) is served locally, once as
// the base import and once as each candidate, on different ports with fresh
// nonces and cache-busting tokens on every request.
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { compareScope, inheritRoutes, servedDigests } from '../changed-routes.mjs';
import { parityCellReports, WIDTHS } from '../checks.mjs';
import { findingSignature } from '../lib.mjs';
import { compareImports } from '../progress.mjs';
import { cookGateEffects } from '../triage-gate.mjs';

const fixtures = new URL('./fixtures/changed-routes/', import.meta.url).pathname;
const routes = ['/', '/about/', '/contact/'];

// Serves `site` with `overlay` files on top. `flaky` renders every page
// differently from its second request on (a volatile token the digest misses).
async function serve(t, { overlay = null, flaky = false } = {}) {
  const served = new Map();
  const server = http.createServer((request, response) => {
    const pathname = new URL(request.url, 'http://x').pathname;
    const file = [overlay, 'site'].filter(Boolean).map((dir) => path.join(fixtures, dir, pathname.endsWith('/') ? `${pathname}index.html` : pathname)).find((f) => fs.existsSync(f));
    if (!file) { response.writeHead(404).end('not found'); return; }
    const origin = `http://${request.headers.host}`;
    let body = fs.readFileSync(file, 'utf8');
    if (file.endsWith('.html')) {
      body = body.replaceAll('__ORIGIN_JSON__', origin.replace(/\//g, '\\/')).replaceAll('__ORIGIN__', origin)
        .replaceAll('__NONCE__', randomBytes(5).toString('hex')).replaceAll('__TIME__', String(Date.now() + Math.random()).replace('.', ''));
      served.set(pathname, (served.get(pathname) || 0) + 1);
      if (flaky && served.get(pathname) > 1) body += `<!-- render ${served.get(pathname)} -->`;
    }
    response.writeHead(200, { 'content-type': file.endsWith('.css') ? 'text/css' : file.endsWith('.js') ? 'text/javascript' : 'text/html' }).end(body);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  return `http://127.0.0.1:${server.address().port}/`;
}

// Compare cells and the findings measureImport reports for them (checks.mjs).
const cell = (route, width, failures = []) => ({ route, width, scores: [{ state: 'baseline', profile: 'desktop', viewport: width, pass: !failures.length, failures }], pending: [], verified: true });
const cells = (failing) => routes.flatMap((route) => WIDTHS.map((width) => cell(route, width, failing[`${route}@${width}`] || [])));
function measure(visual) {
  const findings = new Map();
  for (const c of visual) {
    for (const partial of parityCellReports(c)) {
      const owner = partial.owner_repo;
      const signature = findingSignature('materialization', 'visual_parity', owner, partial.subject);
      const finding = findings.get(signature) || { signature, severity: 'blocker', stage: 'materialization', check: 'visual_parity', owner_repo: owner, subject: partial.subject, evidence: partial.evidence, occurrences: [] };
      finding.occurrences.push({ route: c.route, source_route: c.route, width: c.width, evidence: partial.evidence });
      findings.set(signature, finding);
    }
  }
  return [...findings.values()];
}
const textFailure = 'text 3173 chars !== source 3175';
const pixelFailure = 'pixel region 0,100 1440x200 (4 tiles) in core/group';
const own = findingSignature('materialization', 'visual_parity', 'blocks-engine', 'text_content');
const baseCells = cells({ '/about/@1440': [textFailure], '/contact/@390': [pixelFailure] });
// The candidate fixes /about/ and serves every other route as the base did.
const fixedCells = cells({ '/contact/@390': [pixelFailure] });
const evaluation = (visual, extra = {}) => ({ routes, visual, findings: measure(visual), coverage: [], ...extra });

test('acceptance compares a changed route, inherits the rest, and reads the full-compare verdict', async (t) => {
  const base = evaluation(baseCells, { served_digests: await servedDigests(await serve(t), routes) });
  assert.ok(Object.values(base.served_digests.routes).every(Boolean));

  const scope = await compareScope(base, await serve(t, { overlay: 'one-route' }), routes);
  assert.equal(scope.mode, 'changed');
  assert.deepEqual(scope.compare, ['/about/']);
  assert.deepEqual(scope.inherit, ['/', '/contact/']);

  // What measureImport measures with the changed routes alone compared.
  const compared = fixedCells.filter((c) => scope.compare.includes(c.route));
  const partial = inheritRoutes(base, evaluation(compared), scope.inherit);
  assert.deepEqual(partial.visual.filter((c) => c.route === '/contact/'), baseCells.filter((c) => c.route === '/contact/'));
  const full = evaluation(fixedCells);
  assert.deepEqual(compareImports(base, partial, own), compareImports(base, full, own));
  assert.equal(compareImports(base, partial, own).pass, true);
  // The same holds for a candidate that regresses its changed route.
  const regressed = cells({ '/about/@1440': [textFailure], '/about/@390': [pixelFailure], '/contact/@390': [pixelFailure] });
  const partialRegressed = inheritRoutes(base, evaluation(regressed.filter((c) => c.route === '/about/')), scope.inherit);
  assert.deepEqual(compareImports(base, partialRegressed, own), compareImports(base, evaluation(regressed), own));
  assert.equal(compareImports(base, partialRegressed, own).pass, false);
});

test('a site-wide change, missing digests or an unstable re-fetch compare every route', async (t) => {
  const base = evaluation(baseCells, { served_digests: await servedDigests(await serve(t), routes) });
  for (const [label, scope, reason] of [
    ['site-wide stylesheet', await compareScope(base, await serve(t, { overlay: 'site-wide' }), routes), 'site_inputs_changed'],
    ['base without digests', await compareScope({ ...base, served_digests: undefined }, await serve(t), routes), 'base_digests_missing'],
    ['re-fetch mismatch', await compareScope(base, await serve(t, { flaky: true }), routes), 'refetch_mismatch'],
  ]) {
    assert.equal(scope.mode, 'full', label);
    assert.equal(scope.reason, reason, label);
    assert.deepEqual(scope.compare, routes, label);
    assert.deepEqual(scope.inherit, [], label);
  }
});

test('the Cook gate command streams phase lines while the gate still runs', async (t) => {
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'gate-stream-'));
  t.after(() => fs.rmSync(scratch, { recursive: true, force: true }));
  const work = path.join(scratch, 'work');
  fs.mkdirSync(path.join(work, 'gate-tools'), { recursive: true });
  const item = { signature: 'a1b2c3d4e5f6', repo: 'static-site-importer', check: 'visual_parity', issue_url: 'https://github.com/Automattic/static-site-importer/issues/3942', cells: [] };
  const { acceptanceGate } = cookGateEffects({ here: path.dirname(new URL(import.meta.url).pathname), args: { work, findings: path.join(scratch, 'findings.json') }, bases: {}, reimport: { wordpress: '6.8' }, result: {}, studioInstall: scratch, trunkTransformer: null });
  const { repro } = acceptanceGate(item, {});
  // The gate's own phase(), then a phase that never ends (a gate at its budget).
  const phase = fs.readFileSync(path.join(work, `${item.signature}.accept.sh`), 'utf8').split('\n').find((line) => line.startsWith('phase() '));
  const gate = path.join(scratch, 'gate.sh');
  fs.writeFileSync(gate, `${phase}\nsleep 1; phase reimport\nsleep 60\n`);
  const child = spawn('bash', ['-c', repro], { env: { ...process.env, IMPORT_LOOP_GATE: gate }, detached: true, stdio: ['ignore', 'pipe', 'ignore'] });
  t.after(() => { try { process.kill(-child.pid, 'SIGKILL'); } catch { /* exited */ } });
  let output = '';
  const seen = await new Promise((resolve) => {
    const timer = setTimeout(() => resolve(false), 15_000);
    child.stdout.on('data', (chunk) => { output += chunk; if (/^import-loop-gate phase=reimport seconds=\d+$/m.test(output)) { clearTimeout(timer); resolve(true); } });
  });
  assert.equal(seen, true, output);
  assert.equal(child.exitCode, null, 'the gate is still running');
});
