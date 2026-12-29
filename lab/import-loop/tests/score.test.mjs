// score.mjs driven end to end: a pass's triage.json in, its scoreboard line
// and status page out. Homeboy and Studio are stand-ins that answer nothing,
// so every Homeboy read records null and retention finds no sites.
import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { siteId } from '../public-text.mjs';
import { fileDigest } from '../evaluation-cache.mjs';

const score = new URL('../score.mjs', import.meta.url).pathname;

function runScore(t, triage, phaseRecords = {}, homeboy = '#!/usr/bin/env bash\nexit 1\n') {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'score-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const bin = path.join(runs, 'bin');
  fs.mkdirSync(bin);
  fs.writeFileSync(path.join(bin, 'homeboy'), homeboy, { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'studio'), '#!/usr/bin/env bash\nexit 1\n', { mode: 0o755 });
  fs.mkdirSync(path.join(runs, 'site-p1-triage'));
  fs.writeFileSync(path.join(runs, 'site-p1-triage', 'triage.json'), JSON.stringify(triage));
  for (const [suffix, record] of Object.entries(phaseRecords)) {
    fs.writeFileSync(path.join(runs, `site-p1-${suffix}.json`), JSON.stringify({ instance: 'wf-test', ...record }));
  }
  const result = spawnSync('node', [score, '--instance', 'wf-test', '--runs', runs, '--slug', 'site', '--iteration', '1'], {
    cwd: path.dirname(score),
    encoding: 'utf8',
    env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, IMPORT_LOOP_STUDIO: path.join(bin, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(runs, 'home'), HOMEBOY_STEP_OUTPUT: path.join(runs, 'step.json'), IMPORT_LOOP_STATUS_RETRY_SECONDS: '0' },
  });
  assert.equal(result.status, 0, result.stderr);
  assert.doesNotMatch(result.stderr, /\[score\] skipped/);
  const board = fs.readFileSync(path.join(runs, 'site-scoreboard.jsonl'), 'utf8').trim().split('\n').map((l) => JSON.parse(l));
  return { line: board.at(-1), status: fs.readFileSync(path.join(runs, 'site-status.md'), 'utf8') };
}

test('the scoreboard lists each excepted issue once, in first-seen order', (t) => {
  const a = 'https://github.com/Automattic/blocks-engine/issues/6126';
  const b = 'https://github.com/Automattic/blocks-engine/issues/6107';
  const { line, status } = runScore(t, {
    continue: false,
    excepted: [
      { signature: '62c5ece57f35', issue_url: a },
      { signature: '7cbc29500fc7', issue_url: a },
      { signature: 'aaaaaaaaaaaa', issue_url: b },
    ],
  });
  assert.deepEqual(line.excepted, [a, b]);
  assert.match(status, new RegExp(`every remaining blocker is excepted \\(${a} ${b}\\)`));
});

test('a timed-out import reports its budget and keeps the capture measurement', (t) => {
  const capture = { routes: 3, elapsed_seconds: 30, budget_seconds: 3600, seconds_per_route: 10 };
  const overrun = { code: 'step_budget_exceeded', phase: 'import', elapsed_seconds: 3600.2, budget_seconds: 3600, routes: 3 };
  const { line, status } = runScore(t, { idle: true }, {
    'capture-timing': capture,
    'capture-budget': { ...overrun, phase: 'capture', instance: 'wf-old' },
    'import-budget': overrun,
  });
  assert.deepEqual(line.phase_timing, { capture, import: null });
  assert.deepEqual(line.step_budget_exceeded, overrun);
  assert.equal(line.idle, undefined);
  assert.match(status, /step_budget_exceeded: import stopped after 3600\.2 seconds/);
});

test('the scoreboard records whether the pass reused its capture and why it captured again', (t) => {
  const decision = { url: 'https://example.com/', reused: false, recapture_reason: 'capture_findings_recorded', recapture_detail: ['capture_source_unready:abc'] };
  const { line } = runScore(t, { idle: true }, { capture: decision });
  assert.deepEqual(line.capture, { reused: false, recapture_reason: 'capture_findings_recorded', recapture_detail: ['capture_source_unready:abc'] });
  assert.equal(runScore(t, { idle: true }, { capture: { ...decision, instance: 'wf-old' } }).line.capture, null);
});

// `runs show` without `--format json` is the operator projection, which
// replaces any string over 512 bytes with `[omitted N bytes; sha256=…]`; a
// Homeboy mechanics reason (a gate timeout's supervision line) is longer.
test('a mechanics Cook records Homeboy\'s full reason, not its operator projection', (t) => {
  const reason = `gate_environment_unavailable: deterministic gate \`gate-3\` deferred: wall-clock limit of 5400000 ms exceeded; ${'x'.repeat(700)}`;
  const run = { steps: { cook: { items: [{ run_id: 'wf-test-cook-i1-n0-a1', outcome: 'failed' }] } } };
  const outer = { payload: { run: { cook: { reason } } } };
  const status = { terminal_outcome: { kind: 'infrastructure' } };
  const homeboy = `#!/usr/bin/env bash
case "$*" in
  'runs show wf-test --format json') echo '${JSON.stringify({ data: run })}' ;;
  'runs show wf-test-cook-i1-n0-a1 --format json') echo '${JSON.stringify({ data: outer })}' ;;
  'runs show '*) echo '{"data":{"payload":{"run":{"cook":{"reason":"[omitted 900 bytes; sha256=0]"}}}}}' ;;
  'agent-task status wf-test-cook-i1-n0-a1') echo '${JSON.stringify({ data: status })}' ;;
  *) exit 1 ;;
esac
`;
  const { line } = runScore(t, { cook_items: [{ issue_url: 'https://github.com/Automattic/blocks-engine/issues/1', signature: 'abc' }] }, {}, homeboy);
  assert.equal(line.cooks[0].failure, 'mechanics');
  assert.equal(line.cooks[0].cause, reason.slice(0, 240));
});

test('a Cook whose status has no terminal outcome is scored from diagnose\'s root cause', (t) => {
  const run = { steps: { cook: { items: [{ run_id: 'wf-test-cook-i1-n0-a1', outcome: 'failed' }] } } };
  const diagnose = { root_cause: { class: 'agent_task.promotion_gate_failed', message: 'deterministic gate `gate-3` failed' } };
  const homeboy = `#!/usr/bin/env bash
case "$*" in
  'runs show wf-test --format json') echo '${JSON.stringify({ data: run })}' ;;
  'agent-task status wf-test-cook-i1-n0-a1') echo '{"data":{"terminal_outcome":null}}' ;;
  'agent-task diagnose wf-test-cook-i1-n0-a1') echo '${JSON.stringify({ data: diagnose })}' ;;
  *) exit 1 ;;
esac
`;
  const { line } = runScore(t, { cook_items: [{ issue_url: 'https://github.com/Automattic/static-site-importer/issues/1', signature: 'abc' }] }, {}, homeboy);
  assert.equal(line.cooks[0].terminal, 'gate_refused');
  assert.equal(line.cooks[0].failure, 'gate_failed');
});

test('the scoreboard line records the pass\'s step times and critical path from its run record', (t) => {
  const step = (start) => ({ started_at_ms: 1000 + start, attempt: 1, items: [] });
  const run = { job: { created_at_ms: 1000, finished_at_ms: 11_000 }, steps: { tools: { ...step(0), finished_at: new Date(3000).toISOString() }, capture: step(2000), score: step(9000) } };
  const { line } = runScore(t, {}, {}, `#!/usr/bin/env bash
[ "$*" = 'runs show wf-test --format json' ] || exit 1
echo '${JSON.stringify({ data: run })}'
`);
  assert.equal(line.pass_wall_ms, 10_000);
  assert.deepEqual(line.step_times, { tools: { start_ms: 0, end_ms: 2000 }, capture: { start_ms: 2000, end_ms: null }, score: { start_ms: 9000, end_ms: null } });
  assert.deepEqual(line.critical_path, [{ step: 'tools', ms: 2000, share: 0.2 }, { step: 'capture', ms: 7000, share: 0.7 }, { step: 'score', ms: 1000, share: 0.1 }]);
});

test('a solved site joins the corpus from the capture its pass measured, once', (t) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'score-solved-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const url = 'https://quillmere-bakery.test/', corpus = path.join(runs, 'corpus'), bin = path.join(runs, 'bin');
  const capture = path.join(runs, 'captures', 'site', 'capture');
  const write = (file, text, mode) => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, text, { mode }); };
  for (const name of ['homeboy', 'studio']) write(path.join(bin, name), '#!/usr/bin/env bash\nexit 1\n', 0o755);
  const receipt = path.join(capture, 'capture-receipt.json');
  write(receipt, JSON.stringify({ title: 'Quillmere Bakery', producer: { name: 'data-liberation', version: '1.0.0' }, routes: [{ url, path: 'website/index.html' }] }));
  write(path.join(capture, 'fidelity-reference.json'), '{}');
  write(path.join(capture, 'website', 'index.html'), '<title>Quillmere Bakery</title>');
  const pass = (n, findings) => {
    fs.mkdirSync(path.join(runs, `site-p${n}`, 'source'), { recursive: true });
    fs.symlinkSync(capture, path.join(runs, `site-p${n}`, 'source', 'quillmere-bakery.test'));
    write(path.join(runs, `site-p${n}-eval`, 'findings.json'), JSON.stringify({ url, findings, capture_digest: fileDigest(receipt), visual: [390, 768, 1440].map((width) => ({ route: '/', width, verified: true })) }));
    const result = spawnSync('node', [score, '--instance', 'wf-test', '--runs', runs, '--slug', 'site', '--iteration', String(n), '--corpus', corpus], {
      cwd: path.dirname(score), encoding: 'utf8',
      env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, IMPORT_LOOP_STUDIO: path.join(bin, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(runs, 'home'), HOMEBOY_STEP_OUTPUT: path.join(runs, 'step.json') },
    });
    assert.equal(result.status, 0, result.stderr);
    assert.doesNotMatch(result.stderr, /quillmere/i);
    return result.stderr;
  };
  pass(1, [{ signature: 'aaaaaaaaaaaa', severity: 'blocker', check: 'visual_parity', occurrences: [{ route: '/', width: 390 }] }]);
  assert.equal(fs.existsSync(corpus), false, 'an unsolved site does not join by itself');
  assert.match(pass(2, []), /"status":"added"/);
  const id = siteId(url, fs.readFileSync(path.join(runs, 'site-id-secret'), 'utf8').trim());
  assert.deepEqual(fs.readdirSync(corpus), [id]);
  assert.deepEqual(fs.readdirSync(path.join(corpus, id)).sort(), ['capture', 'site.json']);
  assert.equal(fs.lstatSync(path.join(corpus, id, 'capture')).isSymbolicLink(), false);
  assert.match(pass(3, []), /"status":"present"/);
});
