import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { privateGateEnv } from '../gate-env.mjs';

// Overlay exactly the same changed tests on the pinned source. A setup error,
// missing suite, or a different set of executed cases is not a reproduction.
export async function clientRegressionRepro(base, candidate, ownTests, scratch) {
  if (!base || !candidate || !ownTests || !fs.existsSync(ownTests)) return null;
  const tests = fs.readFileSync(ownTests, 'utf8').split('\0').filter((name) => {
    if (!name.endsWith('.test.ts') || path.isAbsolute(name) || name.split('/').includes('..')) return false;
    const file = path.join(candidate, name), prior = path.join(base, name);
    return fs.lstatSync(file, { throwIfNoEntry: false })?.isFile() && (!fs.existsSync(prior) || !fs.readFileSync(prior).equals(fs.readFileSync(file)));
  });
  if (!tests.length) return null;
  const cache = process.env.npm_config_cache;
  const npmCache = cache ? path.resolve(cache.replace(/^~\//, () => `${os.homedir()}/`)) : path.resolve(scratch, 'npm-cache');
  function prepare(source, side) {
    const cwd = path.resolve(scratch, `regression-${side}`);
    fs.cpSync(source, cwd, { recursive: true });
    for (const name of tests) {
      const file = path.join(cwd, name);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      fs.copyFileSync(path.join(candidate, name), file);
    }
    return { cwd, side, env: privateGateEnv(scratch, { ...process.env, npm_config_cache: npmCache }) };
  }
  async function run({ cwd, side, env }) {
    const exec = (command, argv) => new Promise((resolve) => {
      const child = spawn(command, argv, { cwd, env, stdio: ['ignore', 'ignore', 'inherit'], timeout: 300_000, killSignal: 'SIGKILL' });
      let problem;
      child.once('error', (error) => { problem = error.code ?? error.message; });
      child.once('close', (status, signal) => resolve({ status, problem: problem ?? (child.killed ? 'timed out' : signal ? `killed by ${signal}` : null) }));
    });
    const failure = (step, problem) => ({ failure: { side, step, problem } });
    const install = await exec('npm', ['ci', '--include=dev', '--ignore-scripts', '--no-audit', '--no-fund']);
    if (install.problem || install.status !== 0) return failure('npm ci', install.problem ?? `exited ${install.status}`);
    const output = `${cwd}.json`;
    // Run the installed binary directly so its signal isn't hidden by npm.
    const { status, problem } = await exec(path.join(cwd, 'node_modules/.bin/vitest'), ['run', '--reporter=json', '--outputFile', output, ...tests.map((name) => path.join(cwd, name))]);
    if (problem) return failure('vitest', problem);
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
  const sides = [prepare(base, 'base'), prepare(candidate, 'candidate')];
  // Let both sides finish before the caller removes their scratch directory.
  const [before, after] = await Promise.all(sides.map(run));
  if (before.failure || after.failure) return { failure: before.failure ?? after.failure };
  return { before: before.exit, after: JSON.stringify(before.cases) === JSON.stringify(after.cases) ? after.exit : null };
}
