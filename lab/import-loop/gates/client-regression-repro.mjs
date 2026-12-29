import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { privateGateEnv } from '../gate-env.mjs';

// Overlay exactly the same changed tests on the pinned source. A setup error,
// missing suite, or a different set of executed cases is not a reproduction.
export function clientRegressionRepro(base, candidate, ownTests, scratch) {
  if (!base || !candidate || !ownTests || !fs.existsSync(ownTests)) return null;
  const tests = fs.readFileSync(ownTests, 'utf8').split('\0').filter((name) => {
    if (!name.endsWith('.test.ts') || path.isAbsolute(name) || name.split('/').includes('..')) return false;
    const file = path.join(candidate, name), prior = path.join(base, name);
    return fs.lstatSync(file, { throwIfNoEntry: false })?.isFile() && (!fs.existsSync(prior) || !fs.readFileSync(prior).equals(fs.readFileSync(file)));
  });
  if (!tests.length) return null;
  function run(source, side) {
    const cwd = path.resolve(scratch, `regression-${side}`);
    fs.cpSync(source, cwd, { recursive: true });
    for (const name of tests) {
      const file = path.join(cwd, name);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      fs.copyFileSync(path.join(candidate, name), file);
    }
    const output = `${cwd}.json`;
    const env = privateGateEnv(scratch);
    const npm = (argv) => spawnSync('npm', argv, { cwd, env, stdio: ['ignore', 'ignore', 'inherit'], timeout: 300_000 }).status;
    if (npm(['ci', '--include=dev', '--ignore-scripts', '--no-audit', '--no-fund']) !== 0) return { exit: null, cases: [] };
    const status = npm(['exec', '--no', '--', 'vitest', 'run', '--reporter=json', '--outputFile', output, ...tests.map((name) => path.join(cwd, name))]);
    try {
      const report = JSON.parse(fs.readFileSync(output, 'utf8'));
      const cases = report.testResults.flatMap(({ name, assertionResults }) => assertionResults.map(({ fullName, status }) => ({
        id: `${path.relative(cwd, name)}:${fullName}`, status,
      }))).filter(({ status }) => status === 'passed' || status === 'failed');
      const failed = cases.filter(({ status }) => status === 'failed').length;
      if (cases.length && new Set(cases.map(({ id }) => id)).size === cases.length && failed === report.numFailedTests
        && report.testResults.length === tests.length
        && report.testResults.every(({ name, assertionResults }) => tests.includes(path.relative(cwd, name)) && assertionResults.length)
        && status === Number(failed > 0)) return { exit: failed ? 0 : 1, cases: cases.map(({ id }) => id).sort() };
    } catch { /* no usable test report */ }
    return { exit: null, cases: [] };
  }
  const before = run(base, 'base'), after = run(candidate, 'candidate');
  return { before: before.exit, after: JSON.stringify(before.cases) === JSON.stringify(after.cases) ? after.exit : null };
}
