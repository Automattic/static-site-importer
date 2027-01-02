// Fresh, local captures for capture-client PRs. These sites never go through
// the upload import path: WordPress must see the client's export, not the
// HTML folder served to the client.
import fs from 'node:fs';
import path from 'node:path';
import { captureRoutes } from './checks.mjs';
import { compareCells } from './corpus.mjs';
import { corpusStatus, recheckRegressions } from './corpus-check.mjs';
import { cacheKey, readCached, treeDigest, writeCached } from './evaluation-cache.mjs';
import { privateGateEnv } from './gate-env.mjs';
import { pooled, running } from './lib.mjs';
import { siteImportTime } from './performance.mjs';
import { assertClientBrowser, clientCommand, forCapture, withUploadDate } from './playwright.mjs';
import { deleteSite, useStudio, wordpressVersion } from './studio.mjs';
import { UPLOAD_DATE, UPLOAD_FILES, UPLOAD_MARKER, UPLOAD_REPLAY } from './upload.mjs';
import { visualCells, WIDTHS } from './visual.mjs';

const here = import.meta.dirname;
const config = JSON.parse(fs.readFileSync(path.join(here, 'compare-client.json'), 'utf8'));
export const clientRepo = config.owner_repo;
// Lab runs took 316 s cold and 162 s with a cached base: budget six minutes in the queue, but allow up to 20 under load.
export const CLIENT_HEAD_ESTIMATE_MS = 6 * 60_000;
const CLIENT_HEAD_TIMEOUT_MS = 20 * 60_000;

// Inputs to the installed capture client, not documentation or agent extensions.
export const touchesClient = (files) => (files || []).some(({ path: file }) =>
  /^(?:package(?:-lock)?\.json|tsconfig(?:\.[^/]+)?\.json|provenance\.json|\.npmignore|\.gitattributes)$/.test(file)
  || /^(?:src|dist|scripts)\//.test(file));

export function clientStatus(outcome) {
  const { sites, regressed, errors, flaky, preexisting } = outcome;
  const { state, description } = corpusStatus({ failing: [{ corpus: regressed }], reasons: errors, flaky, preexisting }, sites, 'the merge base');
  const first = regressed[0]?.cells[0];
  return { state, description: `client: ${description.replace(`on ${sites.length} corpus sites`, `on ${sites.length} sites`)}${first ? `; ${first}` : ''}`.slice(0, 140) };
}

const newFailures = ({ cells }) => cells.filter((c) => c.verified && !c.pass).map((c) => `${c.route}@${c.width}`);
const differences = (base, head) => [...compareCells(base.cells.filter((c) => c.verified), head.cells).regressions,
  ...head.cells.filter((c) => c.verified && !c.pass && !base.cells.some((b) => b.route === c.route && b.width === c.width && b.verified)).map((c) => `${c.route}@${c.width}`)];
const lostPages = (base, head) => base.routes.filter((route) => !head.routes.includes(route)).map((route) => `${route} (lost page)`);

// Stand-ins can substitute the two expensive steps, not the verdict or cache.
export async function clientCorpus({ sites = path.join(here, 'client-sites'), cache, out, baseCommit, base, head, release, zip,
  prepare = prepareClient, measure = measureSite, hold = (dir) => dir, log = () => {}, signal: stop }) {
  const names = fs.readdirSync(sites, { withFileTypes: true }).filter((entry) => entry.isDirectory()).map(({ name }) => name).sort();
  if (!names.length) throw new Error('no local client sites');
  const timeout = AbortSignal.timeout(CLIENT_HEAD_TIMEOUT_MS);
  const signal = stop ? AbortSignal.any([stop, timeout]) : timeout;
  signal.throwIfAborted();
  const work = fs.mkdtempSync(path.join(out, 'client-'));
  const inputs = { work, zip, signal };
  const results = new Map(), packages = new Map();
  // Install on demand, once per side. A warm base doesn't need its source
  // exported, built or installed. Measure independent sites concurrently.
  const client = (side) => {
    if (!packages.has(side)) {
      const pending = Promise.resolve().then(() => prepare(side, { ...inputs, source: side === 'base' ? base : head }));
      // A cold base can take a minute to capture. Build the head meanwhile,
      // but report a preparation error only when a site needs that package.
      pending.catch(() => {});
      packages.set(side, pending);
    }
    return packages.get(side);
  };
  // Start the larger, multi-page fixture first so its capture and comparisons
  // overlap both one-page fixtures rather than extending the critical path.
  const size = new Map(names.map((site) => [site, fs.readdirSync(path.join(sites, site), { recursive: true }).length]));
  const ordered = [...names].sort((a, b) => size.get(b) - size.get(a));
  try {
    await pooled(ordered.map((site) => async () => {
      const folder = path.join(sites, site);
      const key = cacheKey(['client-corpus-v1', UPLOAD_REPLAY, baseCommit, release, wordpressVersion(), config.capture_args, WIDTHS, treeDigest(folder)]);
      const dir = hold(path.join(cache, `client-base-${key}`));
      const file = path.join(dir, 'result.json');
      const run = async (side) => {
        signal.throwIfAborted();
        return measure({ ...inputs, side, site, folder, client: await client(side) });
      };
      let baseRun, after;
      try {
        let before = readCached(file);
        if (!before) {
          const recording = run('base');
          client('head');
          baseRun = await recording;
          if (baseRun.compareError) throw baseRun.compareError;
          if (!baseRun.cells.some((cell) => cell.verified)) throw new Error('base has no measured cells');
          const { routes, cells, pages, missing } = baseRun;
          before = { routes, cells, pages, missing };
          // Publish the capture and its measured import together, never an
          // interrupted recording. A concurrent cadence can win the rename.
          const staged = fs.mkdtempSync(path.join(work, 'baseline-'));
          try {
            if (baseRun.capture) fs.cpSync(baseRun.capture, path.join(staged, 'capture'), { recursive: true });
            writeCached(path.join(staged, 'result.json'), before);
            try { fs.renameSync(staged, dir); }
            catch (error) { if (!['EEXIST', 'ENOTEMPTY'].includes(error.code)) throw error; }
          } finally { fs.rmSync(staged, { recursive: true, force: true }); }
        }
        after = await run('head');
        const lost = lostPages(before, after);
        for (const route of after.missing || []) if (before.routes.includes(route) && !before.missing?.includes(route)) lost.push(`${route} (lost import page)`);
        if (!lost.length && after.pages < before.pages) lost.push(`import lost pages (${before.pages} → ${after.pages})`);
        // A missing page is deterministic inventory evidence; don't spend
        // another browser run verifying cells from an already lost page.
        if (lost.length) { results.set(site, { regressed: lost }); return; }
        if (after.compareError) throw after.compareError;
        const first = differences(before, after);
        // Report shared failures, but don't subtract them from a worsening of
        // the same cell. compareCells already checks failure classes/counts.
        const already = new Set(newFailures(before));
        const same = newFailures(after).filter((cell) => already.has(cell) && !first.includes(cell));
        const again = first.length ? differences(before, { cells: await after.compare() }) : [];
        const split = recheckRegressions([{ site, cells: first }], [{ site, cells: again }], []);
        results.set(site, { regressed: split.regressed.flatMap(({ cells }) => cells), flaky: split.flaky.flatMap(({ cells }) => cells), preexisting: same });
      } catch (error) {
        results.set(site, { error: error.message });
      } finally {
        baseRun?.cleanup?.();
        after?.cleanup?.();
      }
    }), 2);
    const per = (field) => names.filter((site) => results.get(site)[field]?.length).map((site) => ({ site, cells: results.get(site)[field] }));
    const outcome = { sites: names, regressed: per('regressed'), flaky: per('flaky'), preexisting: per('preexisting'),
      errors: names.filter((site) => results.get(site).error).map((site) => `${site}: ${results.get(site).error}`) };
    for (const field of ['regressed', 'flaky', 'preexisting']) for (const { site, cells } of outcome[field]) log(`client ${site} ${field}: ${cells.join('; ')}`);
    for (const error of outcome.errors) log(`client ${error}`);
    if (outcome.regressed.length || outcome.flaky.length || outcome.errors.length) outcome.kept_path = work;
    return outcome;
  } finally {
    await Promise.allSettled(packages.values());
    for (const side of packages.keys()) fs.rmSync(path.join(work, side), { recursive: true, force: true });
    // Diagnoses need the reports and logs, not an installed client or Studio site.
    if (stop?.aborted || ![...results.values()].some((r) => r.error || r.regressed?.length || r.flaky?.length)) fs.rmSync(work, { recursive: true, force: true });
  }
}

async function command(program, args, { env, signal, log, codes = [0] }) {
  const result = await running(program, args, { env }, signal);
  if (!result) throw new Error(`client check timed out (${log})`);
  fs.appendFileSync(log, `${result.stdout}\n${result.stderr}\n`);
  assertClientBrowser(result, null, log);
  if (!codes.includes(result.status)) throw new Error(`${path.basename(args[0])} failed (${log})`);
  return result.stdout.trim().split('\n').at(-1);
}

async function prepareClient(side, { source, work, signal }) {
  const dir = path.join(work, side);
  fs.mkdirSync(dir);
  const env = privateGateEnv(dir, { ...process.env, npm_config_cache: process.env.npm_config_cache || path.join(process.env.HOME || '', '.npm') });
  const tree = typeof source === 'function' ? source() : source;
  const pkg = fs.statSync(tree).isDirectory() ? await command('bash', [path.join(here, 'gates/client-candidate.sh'), 'build', tree, dir],
    { env, signal, log: path.join(work, `${side}-build.log`) }) : tree;
  const entry = await command(process.execPath, ['--input-type=module', '-e',
    `import { installClient } from ${JSON.stringify(new URL('./playwright.mjs', import.meta.url).href)};
     console.log(installClient(...process.argv.slice(1)));`, pkg, path.join(dir, 'installed')],
  { env, signal, log: path.join(work, `${side}-install.log`) });
  return { entry, pkg };
}

async function measureSite({ side, site, folder, client: { entry, pkg }, work, zip, signal }) {
  const dir = path.join(work, `${side}-${site}`), source = path.join(dir, 'source'), wp = path.join(dir, 'site');
  const env = privateGateEnv(dir, { ...process.env, SSI_ZIP: zip, SSI_SOURCE: '', IMPORT_LOOP_BASE_PLUGINS: '', IMPORT_LOOP_STUDIO: useStudio() });
  const run = (program, args, step, codes) => command(program, args, { env, signal, log: path.join(dir, `${step}.log`), codes });
  try {
    const [node, ...captureArgs] = withUploadDate(clientCommand(entry, '{origin}', '--output', source, '--producer-package', pkg, '--trusted-origin', '{origin}', ...config.capture_args));
    await run(node, [path.join(here, 'upload.mjs'), 'serve', folder, node, ...captureArgs], 'capture');
    const capture = fs.readdirSync(source).map((name) => path.join(source, name)).find((candidate) => fs.existsSync(path.join(candidate, 'capture-receipt.json')));
    if (!capture) throw new Error('client kept no capture receipt');
    fs.cpSync(folder, path.join(capture, UPLOAD_FILES), { recursive: true });
    fs.writeFileSync(path.join(capture, UPLOAD_MARKER), '');
    fs.writeFileSync(path.join(capture, '.loop-upload-date'), `${UPLOAD_DATE}\n`);
    const routes = captureRoutes(capture);
    if (!routes.length) return { routes, pages: 0, cells: [], capture };
    // No transformer override: these are both imports with the same release.
    const url = await run('bash', [path.join(here, 'gates/reimport.sh'), '', capture, wp], 'import');
    const pages = siteImportTime(wp)?.pages;
    const missing = (await Promise.all(routes.map(async (route) => {
      const response = await fetch(new URL(route, url), { signal: AbortSignal.any([signal, AbortSignal.timeout(10_000)]) });
      await response.body?.cancel();
      if (response.status >= 500) throw new Error(`import answers HTTP ${response.status} at ${route}`);
      return [404, 410].includes(response.status) ? route : null;
    }))).filter(Boolean);
    const compare = async () => {
      // The capture stage uses the frozen live-source observations; the
      // materialization stage finds additional losses in WordPress.
      const cells = [];
      for (const stage of ['capture', 'materialization']) {
        const report = path.join(capture, 'compare', stage, 'report.json');
        const [program, ...args] = forCapture(capture, clientCommand(entry, 'compare', capture, ...(stage === 'materialization' ? ['--candidate', url] : [])));
        fs.rmSync(report, { force: true });
        await run(program, args, `compare-${stage}`, [0, 1]);
        const parity = JSON.parse(fs.readFileSync(report, 'utf8'));
        assertClientBrowser({ status: 0 }, parity, report);
        const { cells: measured } = visualCells(capture, routes, parity, url);
        for (const cell of measured) cells.push({ ...cell, route: `${stage}:${cell.route}`, pass: cell.verified && cell.scores.every((s) => s.pass) });
      }
      return cells;
    };
    const imported = { routes, pages, missing, capture, compare, cleanup: () => deleteSite(wp) };
    try { return { ...imported, cells: await compare() }; }
    catch (compareError) { return { ...imported, compareError }; }
  } catch (error) {
    if (fs.existsSync(wp)) deleteSite(wp);
    throw error;
  }
}
