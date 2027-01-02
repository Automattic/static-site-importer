import test from 'node:test';
import assert from 'node:assert/strict';
import { execFile, spawnSync } from 'node:child_process';
import http from 'node:http';
import { promisify } from 'node:util';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { toolsSiteOutcome } from '../gates/tools.mjs';

const evaluate = new URL('../evaluate.mjs', import.meta.url).pathname;

// A Studio CLI that records each call (its argv and STUDIO_TAG) and fails a
// start when STUDIO_FAIL_START is set, as a stopped site's Studio would.
function fakeStudio() {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'evaluate-studio-'));
  const bin = path.join(dir, 'studio');
  const log = path.join(dir, 'calls.log');
  fs.writeFileSync(bin, `#!/usr/bin/env bash
echo "\${STUDIO_TAG:-plain} $*" >> ${JSON.stringify(log)}
if [ "$1 $2" = "site start" ]; then
  if [ -n "\${STUDIO_START_ERROR:-}" ]; then printf '%s\\n' "$STUDIO_START_ERROR"; exit 1; fi
  if [ -n "\${STUDIO_FAIL_START:-}" ]; then echo "site start refused" >&2; exit 3; fi
fi
`, { mode: 0o755 });
  const site = path.join(dir, 'site');
  fs.mkdirSync(site);
  fs.writeFileSync(path.join(site, 'wp-config.php'), '<?php');
  const calls = () => (fs.existsSync(log) ? fs.readFileSync(log, 'utf8').trim().split('\n') : []);
  // No --url: evaluation stops at its argument check, after the start.
  const run = (wpCli, env = {}) => spawnSync(process.execPath, [evaluate, '--site', site, ...(wpCli ? ['--wp-cli', wpCli] : []), '--out', path.join(dir, 'eval')], { encoding: 'utf8', env: { ...process.env, ...env } });
  return { dir, bin, site, calls, run };
}

test('evaluate starts and stops the site with the Studio its --wp-cli names', async (t) => {
  await t.test('`<studio> wp` starts and stops through `<studio>`', () => {
    const { bin, site, calls, run } = fakeStudio();
    const result = run(`${bin} wp`);
    assert.match(result.stderr, /evaluate_argument_missing/);
    assert.deepEqual(calls(), [
      `plain site start --path ${site} --skip-browser --skip-log-details`,
      `plain site stop --path ${site}`,
    ]);
  });

  await t.test('a prefix before the Studio CLI is kept', () => {
    const { bin, site, calls, run } = fakeStudio();
    run(`env STUDIO_TAG=prefixed ${bin} wp`);
    assert.deepEqual(calls(), [
      `prefixed site start --path ${site} --skip-browser --skip-log-details`,
      `prefixed site stop --path ${site}`,
    ]);
  });

  await t.test('without --wp-cli the loop\'s own studio.sh serves the site', () => {
    const { dir, bin, site, calls, run } = fakeStudio();
    // studio.sh runs IMPORT_LOOP_STUDIO under its shared Studio HOME.
    run('', { IMPORT_LOOP_STUDIO: bin, IMPORT_LOOP_STUDIO_HOME: path.join(dir, 'home'), STUDIO_TAG: 'loop' });
    // studio.sh lists the registered sites before a start, to reap leaked ones.
    assert.deepEqual(calls(), [
      'loop site list --format json',
      `loop site start --path ${site} --skip-browser --skip-log-details`,
      `loop site stop --path ${site}`,
    ]);
  });

  await t.test('a start that fails is reported, not ignored', () => {
    const { bin, site, run } = fakeStudio();
    const result = run(`${bin} wp`, { STUDIO_FAIL_START: '1' });
    assert.match(result.stderr, /studio_start_failed: /);
    assert.ok(result.stderr.includes(site), result.stderr);
    assert.match(result.stderr, /site start refused/);
  });
});

test('evaluate stops without opening a URL when Studio reports a port collision', async (t) => {
  const { dir, bin, site, calls } = fakeStudio();
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  let requests = 0;
  const server = http.createServer((req, res) => { requests += 1; res.end('another site'); });
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise((resolve) => server.close(resolve)));
  const { port } = server.address();
  const diagnostic = `python3 (http.server) is using port ${port}, which this site needs. Quit it and try again: listen EADDRINUSE: address already in use 127.0.0.1:${port}`;
  await assert.rejects(promisify(execFile)(process.execPath, [evaluate, '--site', site, '--out', path.join(dir, 'eval'),
    '--wp-url', `http://127.0.0.1:${port}`], {
    timeout: 10_000,
    env: { ...process.env, IMPORT_LOOP_STUDIO: bin, IMPORT_LOOP_STUDIO_HOME: path.join(dir, 'home'), STUDIO_START_ERROR: diagnostic },
  }), (error) => {
    assert.equal(error.code, 1);
    assert.equal(error.stdout, '');
    assert.ok(error.stderr.split('\n').includes(`Error: gate transport failed: Studio could not start ${site}: ${diagnostic}`), error.stderr);
    return true;
  });
  assert.ok(calls().some((call) => call.startsWith('plain site start ')));
  assert.equal(requests, 0);
});

test('evaluate retries a throwing browser check after the other checks finish', async (t) => {
  for (const [failures, attempts] of [
    [1, [{ error: 'editor error 1' }, { measured: true }]],
    [2, [{ error: 'editor error 1' }, { error: 'editor error 2' }]],
  ]) await t.test(`editor throws ${failures} time(s)`, (t) => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'evaluate-retry-'));
    t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
    const source = path.join(dir, 'source'), capture = path.join(source, 'example.test');
    const out = path.join(dir, 'site-p1-eval'), calls = path.join(dir, 'calls');
    fs.mkdirSync(capture, { recursive: true });
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({
      producer: { name: 'data-liberation', version: '1.0.0' },
      routes: [{ path: 'website/index.html' }],
    }));
    const opened = failures === 1 ? 'captured' : 'incomplete';
    fs.mkdirSync(path.join(dir, '.studio-import'));
    fs.writeFileSync(path.join(dir, '.studio-import/upload-opened'), `${opened}\n`);
    const stub = path.join(dir, 'checks-fixture.mjs');
    // Stub the external probes, not the evaluator, finding writer or coverage.
    const probes = {
      'editor.mjs': `let count = 0;
export async function editorPages(url, site, cli, report) {
  log('editor');
  if (++count <= ${failures}) {
    report({ stage: 'editability', check: 'partial', owner_repo: 'blocks-engine', subject: 'partial' });
    throw new Error('editor error ' + count);
  }
  return [{ route: '/', blocks: [{ name: 'core/paragraph', valid: false }] }];
}`,
      'authoring-parity.mjs': 'export async function authoringParity() { log("authoring"); return [{ cluster: "page", pass: true }]; } export function frontPageOnly() {} export async function authoringListing() { return { findings: [], measured: true, listings: 0 }; }',
      'commerce.mjs': 'export async function purchaseFlow() { log("purchase"); return { status: "pass" }; } export function purchaseFlowFinding() {}',
      'rendered-digests.mjs': 'export const renderedDigests = async () => ({});',
      'playwright.mjs': 'export function installChromium() {} export function assertClientBrowser() {} export function installClient() { return null; } export function clientCommand() { return ["false"]; } export const forCapture = (_, command) => command; export function rethrowMissingBrowser() {}',
    };
    const log = `import { appendFileSync } from 'node:fs'; const log = (name) => appendFileSync(${JSON.stringify(calls)}, name + '\\n');`;
    const modules = Object.fromEntries(Object.entries(probes).map(([name, body]) => [`./${name}`, `data:text/javascript,${encodeURIComponent(`${log}\n${body}`)}`]));
    fs.writeFileSync(stub, `
import { registerHooks } from 'node:module';
const modules = ${JSON.stringify(modules)};
registerHooks({ resolve(specifier, context, next) {
  if (context.parentURL?.endsWith('/lab/import-loop/checks.mjs') && Object.hasOwn(modules, specifier)) {
    return { url: modules[specifier], shortCircuit: true };
  }
  return next(specifier, context);
} });
`);
    const env = { ...process.env, PATH: `${dir}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(dir, 'step.json') };
    for (const bin of ['homeboy', 'studio']) fs.writeFileSync(path.join(dir, bin), '#!/bin/sh\nexit 1\n', { mode: 0o755 });
    const run = spawnSync(process.execPath, ['--import', stub, evaluate,
      '--url', 'https://example.test/', '--wp-url', 'http://127.0.0.1:1', '--site', dir, '--source', source, '--out', out, '--wp-cli', 'false',
    ], { encoding: 'utf8', env });
    assert.equal(run.status, 0, run.stderr);
    assert.deepEqual(fs.readFileSync(calls, 'utf8').trim().split('\n'), ['editor', 'authoring', 'purchase', 'editor']);
    const result = JSON.parse(fs.readFileSync(path.join(out, 'findings.json'), 'utf8'));
    assert.equal(result.coverage.some(({ check, status }) => check === 'editor' && status === 'measured'), failures === 1);
    assert.equal(result.findings.some(({ check }) => check === 'partial'), false);
    assert.deepEqual(result.coverage.find(({ check }) => check === 'upload_capture'), { check: 'upload_capture', status: 'measured', opened });
    assert.deepEqual(result.findings.filter(({ check }) => check === 'upload_capture').map(({ owner_repo, subject }) => [owner_repo, subject]),
      opened === 'incomplete' ? [['data-liberation-agent', 'incomplete']] : []);
    const finding = result.findings.find(({ check }) => check === (failures === 1 ? 'editor_invalid_block' : 'editor'));
    assert.equal(finding.measured !== false, failures === 1);
    assert.deepEqual(finding.attempts, attempts);
    assert.deepEqual(result.check_attempts.editor, attempts);
    const target = { check: 'editor', measured: false, signature: 'editor-gap', occurrences: [{ route: null }] };
    const gate = toolsSiteOutcome({ findings: [target] }, result, target.signature);
    assert.equal(gate.pass, failures === 1);
    assert.deepEqual(gate.attempts, attempts);
    const score = new URL('../score.mjs', import.meta.url).pathname;
    const scored = spawnSync(process.execPath, [score, '--runs', dir, '--slug', 'site', '--iteration', '1', '--instance', 'retry-test'], {
      encoding: 'utf8', env: { ...env, IMPORT_LOOP_STUDIO: path.join(dir, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(dir, 'home') },
    });
    assert.equal(scored.status, 0, scored.stderr);
    const board = JSON.parse(fs.readFileSync(path.join(dir, 'site-scoreboard.jsonl'), 'utf8'));
    assert.deepEqual(board.check_attempts.editor, attempts);
    assert.equal(board.opened, opened);
  });
});

test('checkImport widens a release comparison without scoring its first cells again', (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'evaluate-widen-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const source = path.join(dir, 'source'), capture = path.join(source, 'example.test');
  fs.mkdirSync(capture, { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({
    producer: { name: 'data-liberation', version: '1.0.0' }, routes: [{ path: 'website/index.html' }],
  }));
  const compare = path.join(dir, 'compare.mjs'), calls = path.join(dir, 'cells.jsonl');
  fs.writeFileSync(compare, `import fs from 'node:fs';
import path from 'node:path';
const [capture, scope] = process.argv.slice(-2);
const cells = JSON.parse(fs.readFileSync(scope)).flatMap(({ cells }) => cells);
fs.appendFileSync(${JSON.stringify(calls)}, JSON.stringify(cells.map(({ width }) => width)) + '\\n');
const out = path.join(capture, 'compare', 'materialization');
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify({ scores: cells.map(({ route, width }) => ({ route, viewport: width, state: 'baseline', profile: 'desktop', pass: true, failures: [] })) }));
`);
  const stub = path.join(dir, 'stubs.mjs');
  const probes = {
    './playwright.mjs': `export function installChromium() {} export function assertClientBrowser() {} export function rethrowMissingBrowser() {} export function installClient() { return null; }
export const forCapture = (_, command) => command;
export function clientCommand(entry, mode, capture, url, scope) { return [process.execPath, ${JSON.stringify(compare)}, capture, scope]; }`,
    './editor.mjs': 'export async function editorPages() { return []; }',
    './authoring-parity.mjs': 'export async function authoringParity() { return []; } export function frontPageOnly() { return true; } export async function authoringListing() { return { findings: [], measured: true, listings: 0 }; }',
    './commerce.mjs': 'export async function purchaseFlow() { return { status: "not_applicable" }; } export function purchaseFlowFinding() {}',
  };
  fs.writeFileSync(stub, `import { registerHooks } from 'node:module';
const probes = ${JSON.stringify(probes)};
registerHooks({ resolve(specifier, context, next) {
  if (/\\/(visual|checks)\\.mjs$/.test(context.parentURL ?? '') && Object.hasOwn(probes, specifier)) return { url: 'data:text/javascript,' + encodeURIComponent(probes[specifier]), shortCircuit: true };
  return next(specifier, context);
} });`);
  const script = `import assert from 'node:assert/strict';
import { checkImport } from ${JSON.stringify(new URL('../checks.mjs', import.meta.url).href)};
const common = { url: 'https://example.test/', 'wp-url': 'http://127.0.0.1:1', site: ${JSON.stringify(dir)}, source: ${JSON.stringify(source)}, 'wp-cli': 'false' };
const out = ${JSON.stringify(path.join(dir, 'narrow'))};
await checkImport({ ...common, out, 'check-scope': [{ check: 'visual_parity', cells: [{ route: '/', width: 390 }] }] }, { serve: false });
const { measuredResult } = await checkImport({ ...common, out: out + '-full', 'check-scope': [{ cells: [{ route: null }] }], 'reuse-visual': out }, { serve: false });
assert.deepEqual(measuredResult.visual.map(({ width, verified }) => [width, verified]), [[390, true], [768, true], [1440, true]]);`;
  const run = spawnSync(process.execPath, ['--import', stub, '--input-type=module', '-e', script], { encoding: 'utf8', timeout: 15_000 });
  assert.equal(run.status, 0, run.stderr);
  assert.deepEqual(fs.readFileSync(calls, 'utf8').trim().split('\n').map(JSON.parse), [[390], [768, 1440]]);
});

// The tools gate re-evaluates a served pass through checkImport, not
// evaluate.mjs: a pass site whose server stopped (a runner restart) left every
// HTTP check unmeasured. checkImport serves a site that does not answer, and
// stops it again; a site that answers is left alone.
test('checkImport serves a stopped Studio site while it measures it', async (t) => {
  const http = await import('node:http');
  const { checkImport } = await import('../checks.mjs');
  const measure = async (answering) => {
    const { dir, bin, site, calls } = fakeStudio();
    const server = http.createServer((req, res) => res.end('ok'));
    const port = await new Promise((resolve) => { const probe = http.createServer().listen(0, '127.0.0.1', () => { const { port } = probe.address(); probe.close(() => resolve(port)); }); });
    const listen = () => new Promise((resolve) => server.listen(port, '127.0.0.1', resolve));
    if (answering) await listen();
    // The fake Studio's start brings the server up, as Studio's would.
    const watch = setInterval(() => { if (!server.listening && calls().some((c) => c.includes('site start'))) listen(); }, 20);
    try {
      // No capture under --source: measuring stops at its first read, after the start.
      await assert.rejects(checkImport({ url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${port}`, site, source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': `${bin} wp` }));
      return { site, calls: calls() };
    } finally { clearInterval(watch); await new Promise((resolve) => (server.listening ? server.close(resolve) : resolve())); }
  };
  await t.test('a site that does not answer is started, then stopped', async () => {
    const { site, calls } = await measure(false);
    assert.deepEqual(calls, [`plain site start --path ${site} --skip-browser --skip-log-details`, `plain site stop --path ${site}`]);
  });
  await t.test('a site that answers is left running', async () => {
    assert.deepEqual((await measure(true)).calls, []);
  });
  await t.test('a caller that requires a served site is refused before measuring', async () => {
    const { dir, bin, site } = fakeStudio();
    await assert.rejects(checkImport({ url: 'https://example.test/', 'wp-url': 'http://127.0.0.1:1', site, source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': `env STUDIO_FAIL_START=1 ${bin} wp` }, { serve: 'required' }), /^Error: site_not_serving: /);
  });
});

// Studio writes the auto_prepend_file every request runs first under the
// TMPDIR of the command that started the server, and Homeboy removes a step's
// TMPDIR when the step ends. The server kept answering, every page with PHP's
// "Failed opening required" at HTTP 200, so the editor found no login form.
test('a Studio server outlives the temp directory of the step that started it', async (t) => {
  await t.test('studio.sh keeps server files out of the step\'s TMPDIR', () => {
    const { dir, bin, site } = fakeStudio();
    fs.appendFileSync(bin, 'case "$1" in site | wp) echo "$TMPDIR|$TMP|$TEMP" > "$TMPDIR/prepend.php"; echo "$TMPDIR" > "$TMPDIR_LOG" ;; esac\n');
    const step = path.join(dir, 'step-tmp'), home = path.join(dir, 'home'), log = path.join(dir, 'tmpdir');
    const studio = (...argv) => {
      fs.mkdirSync(step, { recursive: true });
      const run = spawnSync('bash', [new URL('../studio.sh', import.meta.url).pathname, ...argv], { encoding: 'utf8', env: { ...process.env, IMPORT_LOOP_STUDIO: bin, IMPORT_LOOP_STUDIO_HOME: home, TMPDIR: step, TMP: step, TEMP: step, TMPDIR_LOG: log } });
      assert.equal(run.status, 0, run.stderr);
      fs.rmSync(step, { recursive: true, force: true });
      return fs.readFileSync(log, 'utf8').trim();
    };
    const used = studio('site', 'start', '--path', site);
    assert.ok(fs.existsSync(path.join(used, 'prepend.php')), `the server's files were removed with ${used}`);
    assert.equal(fs.readFileSync(path.join(used, 'prepend.php'), 'utf8').trim(), [used, used, used].join('|'));
    // WP-CLI ends with its command and keeps the step's TMPDIR.
    assert.equal(studio('wp', `--path=${site}`, 'option', 'get', 'home'), step);
  });

  // A server already in that state is restarted: `site start` alone does nothing while it runs.
  const http = await import('node:http');
  const { checkImport } = await import('../checks.mjs');
  const broken = async (measure) => {
    const { dir, bin, site, calls } = fakeStudio();
    const fatal = "<br />\n<b>Fatal error</b>:  Failed opening required '/tmp/step/studio-siteurl-prepend-1/prepend.php' (include_path='.:') in <b>Unknown</b> on line <b>0</b><br />";
    const restarted = () => { const all = calls().map((c) => c.split(' ')[2]); const stop = all.indexOf('stop'); return stop >= 0 && all.indexOf('start', stop) >= 0; };
    const server = http.createServer((req, res) => res.end(restarted() ? 'ok' : fatal));
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    try {
      await measure({ dir, bin, site, url: `http://127.0.0.1:${server.address().port}` });
      return calls().map((c) => c.split(' ')[2]);
    } finally { server.closeAllConnections(); await new Promise((resolve) => server.close(resolve)); }
  };
  await t.test('checkImport restarts it, then stops it', async () => {
    assert.deepEqual(await broken(({ dir, bin, site, url }) => assert.rejects(checkImport({ url: 'https://example.test/', 'wp-url': url, site, source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': `${bin} wp` }))), ['stop', 'start', 'stop']);
  });
  await t.test('evaluate restarts it', async () => {
    const { spawn } = await import('node:child_process');
    assert.deepEqual(await broken(({ dir, bin, site, url }) => new Promise((resolve) => {
      spawn(process.execPath, [evaluate, '--wp-url', url, '--site', site, '--wp-cli', `${bin} wp`, '--out', path.join(dir, 'eval')], { stdio: 'ignore' }).on('exit', resolve);
    })), ['start', 'stop', 'start', 'stop']);
  });
});
