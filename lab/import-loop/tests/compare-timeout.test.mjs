import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { compareResult } from '../checks.mjs';
import { COMPARE_MAX_MS, COMPARE_MIN_MS, COMPARE_MS_PER_CELL, compareInvocation } from '../visual.mjs';

// Compare traps SIGTERM and exits 1, the same status as a compare with
// findings: a compare killed at its budget must report the timeout, not the
// report it never wrote.
test('a compare killed at its budget reports compare_timeout, not the missing report', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'compare-timeout-'));
  const reportPath = path.join(dir, 'compare', 'materialization', 'report.json');
  const timeoutMs = 1000;
  const started = Date.now();
  const run = spawnSync(process.execPath, ['-e', "process.on('SIGTERM', () => process.exit(1)); setInterval(() => {}, 1000);"], { encoding: 'utf8', timeout: timeoutMs });
  assert.equal(run.status, 1);
  assert.equal(run.error?.code, 'ETIMEDOUT');
  const { parity, failure } = compareResult(run, reportPath, { timeoutMs, elapsedMs: Date.now() - started });
  assert.equal(parity, undefined);
  assert.equal(failure.cause, 'compare_timeout');
  assert.equal(failure.code, 'ETIMEDOUT');
  assert.equal(failure.timeout_ms, timeoutMs);
  assert.ok(failure.elapsed_ms >= timeoutMs, failure.elapsed_ms);
  assert.match(failure.error, /^compare_timeout: /);
  assert.doesNotMatch(failure.error, /ENOENT/);
});

test('the compare budget grows with the frozen reference cells', () => {
  const capture = (cells) => {
    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'compare-budget-'));
    fs.writeFileSync(path.join(dir, 'fidelity-reference.json'), JSON.stringify({ scope: { cells: Array.from({ length: cells }, (_, i) => ({ sourceUrl: `https://example.com/${i}/` })) }, entries: [] }));
    return dir;
  };
  assert.equal(compareInvocation(capture(3), 'http://127.0.0.1:1', 'pkg').timeoutMs, COMPARE_MIN_MS);
  assert.equal(compareInvocation(capture(300), 'http://127.0.0.1:1', 'pkg').timeoutMs, 300 * COMPARE_MS_PER_CELL);
  assert.equal(compareInvocation(capture(5000), 'http://127.0.0.1:1', 'pkg').timeoutMs, COMPARE_MAX_MS);
  assert.equal(compareInvocation(fs.mkdtempSync(path.join(os.tmpdir(), 'compare-budget-')), 'http://127.0.0.1:1', 'pkg').timeoutMs, COMPARE_MIN_MS);
  // evaluate.mjs may first freeze a deferred reference (60 min), then compare:
  // the evaluate step must outlast both, or Homeboy kills it before compare
  // can report its own timeout.
  const evaluate = JSON.parse(fs.readFileSync(new URL('../loop.json', import.meta.url), 'utf8')).steps.find((s) => s.id === 'evaluate');
  const [, n, unit] = evaluate.timeout.match(/^(\d+)([mh])$/);
  assert.ok(Number(n) * (unit === 'h' ? 3600_000 : 60_000) > 60 * 60_000 + COMPARE_MAX_MS, evaluate.timeout);
});
