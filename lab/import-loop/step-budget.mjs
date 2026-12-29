// Homeboy's workflow timeout field only accepts literals. Enforce the resolved
// budget here and publish an explicit terminal result that downstream steps
// cannot mistake for a successful capture or a deterministic import failure.
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { setTimeout as sleep } from 'node:timers/promises';
import { siteCapture } from './site-capture.mjs';

// <capture> is a capture directory, or the source URL whose kept capture it is.
const [, , phase, pass, captureOrUrl, floor, perRoute, routeHint, program, ...args] = process.argv;
const units = { ms: 1, s: 1000, m: 60_000, h: 3_600_000, d: 86_400_000 };
const duration = /^(\d+(?:\.\d+)?)(ms|s|m|h|d)$/.exec(floor);
const rate = Number(perRoute), hint = Number(routeHint);
if (!['capture', 'import'].includes(phase) || !program || !duration || !Number.isFinite(rate) || rate < 0 || !Number.isSafeInteger(hint) || hint < 0) {
  throw new Error('Expected capture/import, a budget duration, nonnegative seconds per route and route hint, and a command');
}
const capture = /^https?:/i.test(captureOrUrl) ? siteCapture(path.dirname(pass), captureOrUrl) : captureOrUrl;

function routeCount(dir, discovered = false) {
  try {
    const receipt = JSON.parse(fs.readFileSync(path.join(dir, 'capture-receipt.json')));
    const count = receipt.summary?.routesDiscovered;
    return discovered && Number.isSafeInteger(count) && count > 0 ? count : (receipt.routes?.length ?? 0);
  } catch (error) {
    // An unreadable previous receipt must not block capture from replacing it.
    if (error.code === 'ENOENT' || (discovered && error instanceof SyntaxError)) return 0;
    throw error;
  }
}

// The site's own history: each pass of this site (any chain, `<site>-s<N>-p<M>`
// or `<site>-p<M>`) leaves a timing record when the phase finishes and a budget
// record when it overruns. The slowest of its last few observations, per
// route, times HISTORY_MARGIN sizes this pass, so a site that grows or slows
// down raises its own budget instead of stopping the chain for an operator.
// An overrun counts as at least its elapsed time, so the next pass after one
// gets HISTORY_MARGIN times the budget that ran out.
const HISTORY_MARGIN = 1.5;
const HISTORY_PASSES = 3;
function observedSecondsPerRoute(passPath, phaseName) {
  const dir = path.dirname(passPath);
  const stem = path.basename(passPath).replace(/-p\d+$/, '').replace(/-s\d+$/, '');
  const own = new RegExp(`^${stem.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?:-s\\d+)?-p\\d+-${phaseName}-(timing|budget)\\.json$`);
  let names;
  try { names = fs.readdirSync(dir); } catch { return null; }
  const samples = names.filter((name) => own.test(name)).flatMap((name) => {
    const file = path.join(dir, name);
    try {
      const record = JSON.parse(fs.readFileSync(file, 'utf8'));
      const perRoute = name.endsWith('-budget.json')
        ? (record.code === 'step_budget_exceeded' && record.routes > 0 ? record.elapsed_seconds / record.routes : null)
        : record.seconds_per_route;
      return Number.isFinite(perRoute) && perRoute > 0 ? [{ perRoute, at: fs.statSync(file).mtimeMs }] : [];
    } catch { return []; }
  });
  if (!samples.length) return null;
  return Math.max(...samples.sort((a, b) => b.at - a.at).slice(0, HISTORY_PASSES).map((s) => s.perRoute));
}

const routes = phase === 'capture' ? Math.max(hint, routeCount(capture, true)) : routeCount(capture);
const observed = observedSecondsPerRoute(pass, phase);
const floorMs = Number(duration[1]) * units[duration[2]];
const rateMs = routes * (rate * 1000);
const historyMs = observed && routes ? routes * observed * HISTORY_MARGIN * 1000 : 0;
const budgetMs = Math.ceil(Math.max(floorMs, rateMs, historyMs));
const budgetBasis = budgetMs === Math.ceil(historyMs) && historyMs > Math.max(floorMs, rateMs) ? 'history' : rateMs > floorMs ? 'rate' : 'minimum';
if (budgetMs <= 0 || budgetMs > 2 ** 31 - 1) throw new Error('Phase budget is outside the supported timer range');

const evidence = `${pass}-${phase}-budget.json`;
const timingFile = `${pass}-${phase}-timing.json`;
for (const file of [evidence, timingFile]) fs.rmSync(file, { force: true });
console.error(`[${phase}] budget ${Math.round(budgetMs / 1000)}s (${budgetBasis}${observed ? `; slowest recent ${observed.toFixed(1)}s/route` : ''}) for ${routes} routes`);
fs.mkdirSync(path.dirname(pass), { recursive: true });
const scratch = fs.mkdtempSync(`${pass}-${phase}-output-`);
const instance = process.env.HOMEBOY_WORKFLOW_INSTANCE || null;
const output = path.join(scratch, 'output.json');
const emit = (record) => {
  const json = JSON.stringify(record) + '\n';
  if (process.env.HOMEBOY_STEP_OUTPUT) fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT, json);
  else process.stdout.write(json);
};

try {
  const start = performance.now();
  const child = spawn(program, args, {
    detached: true, stdio: ['ignore', 2, 2], env: { ...process.env, HOMEBOY_STEP_OUTPUT: output },
  });
  const finished = new Promise((resolve, reject) => {
    child.once('error', reject);
    child.once('exit', (code) => resolve(code ?? 1));
  });
  const killGroup = (signal) => {
    if (!child.pid) return;
    try { process.kill(-child.pid, signal); } catch (error) { if (error.code !== 'ESRCH') throw error; }
  };
  let stop;
  const stopped = new Promise((resolve) => { stop = resolve; });
  const onSignal = () => stop('cancelled');
  process.on('SIGTERM', onSignal);
  process.on('SIGINT', onSignal);
  const timer = setTimeout(() => stop('timed_out'), budgetMs);
  let status;
  try {
    status = await Promise.race([finished, stopped]);
  } finally {
    clearTimeout(timer);
  }
  const elapsed = (performance.now() - start) / 1000;
  if (typeof status === 'string') {
    killGroup('SIGTERM');
    // Also stop grandchildren if the shell exits before its workers.
    await sleep(1000);
    killGroup('SIGKILL');
    await finished;
    if (status === 'timed_out') {
      // Settle normally so Homeboy does not apply its failure retry. Only
      // explicit captured/imported outputs can enable downstream work.
      const record = { code: 'step_budget_exceeded', phase, elapsed_seconds: elapsed, budget_seconds: budgetMs / 1000, budget_basis: budgetBasis, routes };
      fs.writeFileSync(evidence, JSON.stringify({ ...record, instance }) + '\n');
      emit(record);
      console.error(`[${phase}] step_budget_exceeded: ${elapsed.toFixed(1)}s elapsed (budget ${record.budget_seconds}s)`);
    } else process.exitCode = 1;
  } else if (status !== 0) {
    process.exitCode = status;
  } else {
    const result = JSON.parse(fs.readFileSync(output));
    const measuredRoutes = phase === 'capture' ? routeCount(result.capture || capture) : routes;
    const measured = phase === 'capture' ? !result.reused : result.imported;
    const timing = { elapsed_seconds: elapsed, budget_seconds: budgetMs / 1000, budget_basis: budgetBasis, routes: measuredRoutes, seconds_per_route: measured && measuredRoutes ? elapsed / measuredRoutes : null };
    fs.writeFileSync(timingFile, JSON.stringify({ ...timing, instance }) + '\n');
    emit({ ...result, timing });
  }
} finally {
  fs.rmSync(scratch, { recursive: true, force: true });
}
