// SSI#3536: compare left /contact.html@390 pending with `Error: evaluate
// timeout after 5000ms` while the route's other widths scored, and the pass
// reported it as an unmeasured visual_parity `no_score` blocker. The run, not
// the cell, failed: evaluation compares such cells again, scoped to them, and
// only a cell still pending after the retries stays unmeasured.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { checkImport } from '../checks.mjs';

const url = 'https://site.example/';
const routes = ['/', '/contact.html'];
const timeout = 'Error: evaluate timeout after 5000ms';
const score = (route, viewport) => ({ stage: 'materialization', route, viewport, state: 'baseline', profile: 'desktop', pass: true, failures: [] });
const pending = (route, viewport, reason) => ({ stage: 'materialization', route, viewport, state: 'baseline', profile: 'desktop', reason });

// A fake `npx` standing in for the compare client: the full compare scores
// every cell but leaves /contact.html@390 pending with the given reason; a
// scoped compare (the retry, through bisect-compare.mjs) scores its scope's
// cells, unless the reason is structural (or fails every run), which every
// run repeats.
function setup(reason) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'compare-retry-'));
  const source = path.join(root, 'source');
  const capture = path.join(source, 'site.example');
  fs.mkdirSync(path.join(capture, 'website'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({
    producer: { name: 'data-liberation', version: '0.51.2' },
    routes: [{ url, path: 'website/index.html' }, { url: `${url}contact.html`, path: 'website/contact.html' }],
  }));
  for (const file of ['index.html', 'contact.html']) fs.writeFileSync(path.join(capture, 'website', file), '<p>Hello</p>');
  fs.writeFileSync(path.join(capture, 'fidelity-reference.json'), JSON.stringify({ entries: routes.map((route) => ({ route })) }));
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin);
  const fake = path.join(bin, 'npx');
  fs.writeFileSync(fake, `#!/usr/bin/env node
const fs = require('node:fs'); const path = require('node:path');
const argv = process.argv.slice(2);
const reason = ${JSON.stringify(reason)};
const structural = /Source evidence unready|Source observation missing|HTTP 404|every run/.test(reason);
const score = ${score.toString()};
const pending = ${pending.toString()};
let capture, cells;
if (argv.includes('-c')) {
  capture = process.env.IMPORT_LOOP_COMPARE_CAPTURE;
  cells = JSON.parse(fs.readFileSync(process.env.IMPORT_LOOP_COMPARE_SCOPE, 'utf8')).flatMap((s) => s.cells);
  fs.appendFileSync(${JSON.stringify(path.join(root, 'scoped.log'))}, JSON.stringify(cells) + '\\n');
} else {
  capture = argv[argv.indexOf('compare') + 1];
  cells = ${JSON.stringify(routes)}.flatMap((route) => [390, 768, 1440].map((width) => ({ route, width })));
}
const report = { scores: [], pending: [] };
for (const { route, width } of cells) {
  if (route === '/contact.html' && width === 390 && (structural || !argv.includes('-c'))) report.pending.push(pending(route, width, reason));
  else report.scores.push(score(route, width));
}
const out = path.join(capture, 'compare', 'materialization');
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify(report));
process.exit(report.pending.length ? 1 : 0);
`, { mode: 0o755 });
  return { root, source, bin };
}

async function evaluate(reason) {
  const { root, source, bin } = setup(reason);
  const PATH = process.env.PATH;
  process.env.PATH = `${bin}${path.delimiter}${PATH}`;
  try {
    const { result } = await checkImport({ url, 'wp-url': 'http://127.0.0.1:9', site: path.join(root, 'site'), source, out: path.join(root, 'eval'), 'wp-cli': 'true' }, { serve: false });
    const scoped = fs.existsSync(path.join(root, 'scoped.log')) ? fs.readFileSync(path.join(root, 'scoped.log'), 'utf8').trim().split('\n').map((line) => JSON.parse(line)) : [];
    return { result, scoped };
  } finally {
    process.env.PATH = PATH;
    fs.rmSync(root, { recursive: true, force: true });
  }
}

const visualGaps = (result) => result.findings.filter((f) => f.check === 'visual_parity' && f.measured === false);

test('a cell compare failed to render is compared again and measured', async () => {
  const { result, scoped } = await evaluate(timeout);
  assert.deepEqual(scoped, [[{ route: '/contact.html', width: 390 }]], 'one scoped retry of the one pending cell');
  assert.deepEqual(visualGaps(result), []);
  const cell = result.visual.find((c) => c.route === '/contact.html' && c.width === 390);
  assert.equal(cell.verified, true);
  assert.deepEqual(cell.pending, []);
  assert.ok(result.coverage.some((c) => c.check === 'visual_parity' && c.status === 'measured'), JSON.stringify(result.coverage));
  assert.deepEqual(result.compare_retries, [{ attempt: 1, cells: [{ route: '/contact.html', width: 390 }] }]);
});

test('a structurally pending cell is not retried and keeps its own finding', async () => {
  const { result, scoped } = await evaluate('Source evidence unready: fonts pending');
  assert.deepEqual(scoped, []);
  assert.equal(result.compare_retries, undefined);
  assert.ok(result.findings.some((f) => f.check === 'capture_source_unready' && f.subject === 'source_unready'));
  assert.ok(!result.coverage.some((c) => c.check === 'visual_parity' && c.status === 'measured'));
});

test('a cell that fails every retry stays unmeasured, never dropped', async () => {
  const reason = 'Error: evaluate timeout after 5000ms (every run)';
  const { result, scoped } = await evaluate(reason);
  assert.equal(scoped.length, 2, 'retried up to COMPARE_RETRIES times');
  const [gap] = visualGaps(result);
  assert.equal(gap.subject, 'no_score');
  assert.deepEqual(gap.occurrences.map(({ route, width }) => ({ route, width })), [{ route: '/contact.html', width: 390 }]);
  assert.equal(gap.evidence.pending[0].reason, reason);
});
