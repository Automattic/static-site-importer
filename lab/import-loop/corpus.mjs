// Frozen-capture replay. Each worker owns its capture, WordPress and server.
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawn } from 'node:child_process';
import { parseArgs } from 'node:util';
import { captureRoutes } from './checks.mjs';
import { addCorpusSite, corpusSites, publicReport } from './corpus-sites.mjs';
import { copyCorpusImport, corpusImportReceipt } from './corpus-import.mjs';
import { WIDTHS, compareInvocation, visualCells } from './visual.mjs';
import { assertClientBrowser, clientCommand, forCapture, installClient } from './playwright.mjs';
import { logSourceObservations, sourceObservationsFor } from './source-observations.mjs';
import { classCounts, visualScoreRegressed } from './progress.mjs';
import { mergeRuns, metricRegressions, metricUnmeasured, phpMatches, routeCss, siteStructure } from './corpus-metrics.mjs';
import { routeWeight, siteImportTime } from './performance.mjs';
import { captureProvenance } from './provenance.mjs';
import { STUDIO_WP, deleteSite, stopSite, useWordPress, wordpressVersion } from './studio.mjs';
import { privateGateEnv } from './gate-env.mjs';
import { isEntry } from './entry.mjs';
import { hasUploadDate, importedUploadMode, isUploadCapture, UPLOAD_FILES, UPLOAD_REPLAY } from './upload.mjs';
import { uploadId } from './public-text.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const json = file => JSON.parse(fs.readFileSync(file, 'utf8'));
function save(file, value) {
  // A replay can read the old baseline while another cadence records its
  // replacement. Publish the JSON whole without locking the replay.
  const partial = `${file}.${crypto.randomUUID()}.tmp`;
  try {
    fs.writeFileSync(partial, JSON.stringify(value, null, 2) + '\n');
    fs.renameSync(partial, file);
  } finally { fs.rmSync(partial, { force: true }); }
}
// Why reimport.sh refused a site. A site it would not serve (left in
// maintenance mode) is named by that reason, so the replay records the site as
// unmeasured rather than scoring the Maintenance screen as failed cells.
export function importFailure(stderr, log) {
  const refusal = String(stderr).split('\n').reverse().find((line) => line.startsWith('site_not_serving: '));
  return refusal ? `import refused (${log}): ${refusal}` : `import failed (${log}): ${String(stderr).trim().slice(-500)}`;
}

export function compareCells(before, after) {
  const regressions = [], improvements = [], unmeasured = [];
  const key = c => `${c.route}@${c.width}`;
  const current = new Map(after.map(c => [key(c), c]));
  for (const was of before) {
    const now = current.get(key(was));
    if (!was.verified || !now?.verified) {
      unmeasured.push(key(was));
      if (Boolean(was.verified) !== Boolean(now?.verified)) regressions.push(key(was));
      continue;
    }
    let worse = was.pass && !now.pass, better = !was.pass && now.pass;
    for (const score of was.scores) {
      const next = now.scores.find(s => s.state === score.state && s.profile === score.profile);
      if (!next || visualScoreRegressed(score, next)) worse = true;
      if (next && visualScoreRegressed(next, score)) better = true;
    }
    if (worse) regressions.push(key(was));
    if (better) improvements.push(key(was));
  }
  for (const cell of after) if (!cell.verified && !unmeasured.includes(key(cell))) unmeasured.push(key(cell));
  return { regressions, improvements, unmeasured };
}
function run(command, args, env = process.env, timeout = 30 * 60_000, log) {
  return new Promise((resolve, reject) => {
    const child = spawn(command, args, { env, stdio: ['ignore', 'pipe', 'pipe'], timeout });
    let stdout = '', stderr = '';
    child.stdout.on('data', b => { stdout += b; if (log) fs.appendFileSync(log, b); });
    child.stderr.on('data', b => { stderr += b; if (log) fs.appendFileSync(log, b); });
    child.on('error', reject);
    // A child that exits on its own SIGTERM handler (compare exits 1) still
    // timed out: `killed` records that the timeout sent the signal.
    child.on('close', status => resolve({ status, stdout, stderr, timedOut: child.killed }));
  });
}
async function checked(command, args, env, timeout) {
  const result = await run(command, args, env, timeout);
  if (result.timedOut) throw new Error(`${path.basename(args[0])} ${args[1] ?? ''} timed out after ${Math.round((timeout ?? 30 * 60_000) / 60_000)} min: ${(result.stderr || result.stdout).slice(-2000)}`);
  if (result.status !== 0) throw new Error(`${command}: ${result.stderr || result.stdout}`);
  return result.stdout.trim();
}
// A capture's identity: the digest of its capture receipt, which every
// capture writes anew, plus the route selection when one was set. A baseline
// or refusal stops matching if either changes.
export function captureIdentity(capture, routes) {
  const hash = crypto.createHash('sha256').update(fs.readFileSync(path.join(capture, 'capture-receipt.json')));
  const upload = isUploadCapture(capture);
  if (upload) hash.update(`\0${UPLOAD_REPLAY}`);
  if (routes) {
    hash.update('\0').update(JSON.stringify(routes));
    // A baseline of the old full import cannot measure a scoped import.
    if (!upload) hash.update('\0scoped-import-v1');
  }
  return `sha256:${hash.digest('hex')}`;
}
// Whether a baseline was recorded from this capture. A baseline recorded
// before baselines named their capture is matched by its client package.
// `routes` are those the corpus compares of a site that is no public demo.
export function baselineMatches(expected, capture, routes) {
  if (expected?.capture) return expected.capture === captureIdentity(capture, routes);
  if (isUploadCapture(capture)) return false;
  if (expected?.client_package) return expected.client_package === captureProvenance(capture).package;
  return true;
}
// Whether a baseline was measured on `wordpress`, the version every loop site
// now runs (studio.mjs wordpressVersion). A baseline recorded before baselines
// named their WordPress version is not compared on it. One measured on another
// version needs a rebaseline: comparing with it would report the WordPress
// change as regressions and improvements.
export function wordpressMatches(expected, wordpress = wordpressVersion()) {
  return !expected?.wordpress || expected.wordpress === wordpress;
}
// The corpus baseline for a Blocks Engine trunk and an importer release.
export const baselineDir = (corpus, trunk, release) => path.join(path.resolve(corpus), '.baselines', `${String(trunk).slice(0, 12)}-${String(release).slice(0, 12)}`);
// Sites whose baseline under `baseline` was recorded from another capture than
// the corpus now holds (a recapture made them stale), on another WordPress
// version than `wordpress` (a rebaseline), or, given `php`, with another PHP
// build or no instruction count. A site without a readable capture or
// baseline is not stale; replay reports it.
export function staleBaselines(corpus, baseline, sites, wordpress = wordpressVersion(), php) {
  const known = corpusSites(corpus);
  return sites.filter((site) => {
    try {
      const expected = json(path.join(baseline, `${site}.json`));
      return !wordpressMatches(expected, wordpress) || !phpMatches(expected, php) || !baselineMatches(expected, path.join(path.resolve(corpus), site, 'capture'), known[site]?.routes);
    } catch {
      return false;
    }
  });
}
const transformerDir = be => fs.existsSync(path.join(be, 'php-transformer.php')) ? be : path.join(be, 'php-transformer');
// A plain php-transformer directory (not a git checkout) is named by its VERSION.
// Only the transformer's own checkout names it, not an enclosing repository.
async function transformerSha(transformer) {
  const head = await run('git', ['-C', transformer, 'rev-parse', '--show-prefix', 'HEAD']);
  const [prefix, commit] = head.status === 0 ? head.stdout.split('\n') : [];
  return ['', 'php-transformer/'].includes(prefix) && commit ? commit : `VERSION ${fs.readFileSync(path.join(transformer, 'VERSION'), 'utf8').trim()}`;
}
function removeTrees(dir) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (!e.isDirectory()) continue;
    const full = path.join(dir, e.name);
    if (e.name === 'box-tree') fs.rmSync(full, { recursive: true });
    else removeTrees(full);
  }
}
export async function replayCorpus(mode, args, evaluate) {
  // measure: cells and structure only, with no expected result to record or compare.
  if (!['record', 'replay', 'measure', 'tools'].includes(mode) || !args.corpus || !args['blocks-engine']) throw new Error('usage: corpus.mjs record|replay|measure --corpus <dir> --blocks-engine <dir> [--importer-source <dir>] [--sites a,b] [--jobs N] [--out <dir> [--keep-failures]] [--ssi-zip <zip>] [--baseline <dir>] [--repeat N] [--variant no-box-tree] [--wp-version <version>]');
  // --repeat N replays each site N times; a cell passes only when every replay passes it (mergeRuns).
  const repeat = Number(args.repeat || 1);
  if (!Number.isInteger(repeat) || repeat < 1) throw new Error('repeat must be a positive integer');
  if (args.variant && (args.variant !== 'no-box-tree' || mode === 'record')) throw new Error('variant is replay-only: no-box-tree');
  // A replay compares each run with the baseline: corpus-check.mjs repeats regressed sites itself.
  if (repeat > 1 && mode === 'replay') throw new Error('repeat is for record and measure');
  const corpus = path.resolve(args.corpus), be = path.resolve(args['blocks-engine']);
  // Expected results live with each capture, or under --baseline as <site>.json:
  // one directory per measured transformer and release, so captures stay shared.
  const expectedPath = site => args.baseline ? path.join(path.resolve(args.baseline), `${site}.json`) : path.join(corpus, site, 'expected.json');
  if (args.baseline) fs.mkdirSync(path.resolve(args.baseline), { recursive: true });
  const transformer = transformerDir(be);
  const known = corpusSites(corpus);
  const sites = args.sites ? args.sites.split(',') : fs.readdirSync(corpus).filter(s => known[s]);
  if (!sites.length || sites.some(s => !known[s])) throw new Error('unknown or empty site selection');
  const jobs = Number(args.jobs || Math.max(1, Math.floor(os.availableParallelism() / 2)));
  if (!Number.isInteger(jobs) || jobs < 1) throw new Error('jobs must be a positive integer');
  const keepFailures = args['keep-failures'];
  if (keepFailures && !args.out) throw new Error('--keep-failures requires --out');
  const out = args.out ? path.resolve(args.out) : fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-'));
  fs.mkdirSync(out, { recursive: true });
  // Watched replays reserve the scratch path in the parent for abort cleanup.
  const reserved = args.out && process.env.IMPORT_LOOP_CORPUS_WORK;
  const work = reserved && path.dirname(reserved) === out && path.basename(reserved).startsWith('run-')
    ? reserved : fs.mkdtempSync(path.join(out, 'run-'));
  // The release zip: --ssi-zip or SSI_ZIP when given (no gh auth needed),
  // otherwise downloaded as the import step does. Its tag is read from the zip.
  const zip = path.join(work, 'static-site-importer.zip');
  const given = args['ssi-zip'] || process.env.SSI_ZIP || '';
  const release = await checked('bash', [path.join(here, 'ssi-release.sh'), zip], { ...process.env, SSI_ZIP: given ? path.resolve(given) : '' });
  const sha = await transformerSha(transformer);
  // The WordPress version every site of this run is created on (studio.sh
  // passes it to `site create --wp`): --wp-version, else the loop's pin.
  const wordpress = useWordPress(args['wp-version']);
  // A baseline directory records the version its sites were measured on.
  if (args.baseline && mode === 'record') fs.writeFileSync(path.join(path.resolve(args.baseline), 'VERSION'), `wordpress=${wordpress}\n`);
  // Captures may have different producers. Keep their original specs, with
  // one isolated install for each distinct spec before any workers start.
  const clients = new Map();
  const siteClients = new Map(sites.map(site => {
    try {
      const pkg = captureProvenance(path.join(corpus, site, 'capture')).package;
      if (!clients.has(pkg)) {
        const prefix = path.join(work, `capture-client-${clients.size + 1}`);
        try { clients.set(pkg, { entry: installClient(pkg, prefix) }); }
        catch (error) { clients.set(pkg, { error }); }
      }
      return [site, { pkg, ...clients.get(pkg) }];
    } catch (error) { return [site, { error }]; }
  }));
  let index = 0, kept = false;
  const results = new Array(sites.length);
  async function replaySite(site, replay) {
    const start = Date.now(), dir = path.join(work, replay ? `${site}.${replay}` : site), wp = path.join(dir, 'site');
    const result = { site, cells: [], regressions: [], improvements: [], unmeasured: [], metrics: null };
    fs.mkdirSync(dir);
    try {
      const { pkg: client, entry: clientEntry, error } = siteClients.get(site);
      if (error) throw error;
      const expected = mode === 'replay' ? json(expectedPath(site)) : null;
      // A baseline measured on another WordPress version is a rebaseline, never
      // a regression or an improvement: nothing is compared with it.
      if (expected && !wordpressMatches(expected, wordpress)) {
        result.rebaseline = { baseline: expected.wordpress, measured: wordpress };
        throw new Error(`rebaseline: ${expectedPath(site)} was measured on WordPress ${expected.wordpress}, this replay runs WordPress ${wordpress}; record it again`);
      }
      const capture = path.join(dir, 'capture');
      fs.cpSync(path.join(corpus, site, 'capture'), capture, { recursive: true, dereference: true });
      const selection = known[site].routes;
      if (expected && !baselineMatches(expected, capture, selection)) throw new Error(`stale_baseline: ${expectedPath(site)} was recorded from another capture or other routes of ${site}; record it again`);
      const routes = selection ?? captureRoutes(capture);
      // no-box-tree withholds box-tree evidence from the import only: the
      // compare still proves the frozen reference from the full capture.
      let input = capture;
      const isUpload = Boolean(uploadId(known[site].url));
      const withoutTrees = Boolean(args.variant && !isUpload);
      const importReceipt = selection && !isUpload && corpusImportReceipt(capture, selection);
      if (importReceipt) {
        input = path.join(dir, 'import-capture');
        copyCorpusImport(capture, input, importReceipt, selection, { withoutTrees });
      } else if (withoutTrees) {
        input = path.join(dir, 'import-capture');
        fs.cpSync(capture, input, { recursive: true });
        removeTrees(input);
      }
      const env = privateGateEnv(dir, { ...process.env, SSI_ZIP: zip, SSI_SOURCE: args['importer-source'] ? path.resolve(args['importer-source']) : '', npm_config_logs_dir: path.join(dir, 'npm-logs') });
      const importLog = path.join(dir, 'reimport.log');
      fs.writeFileSync(importLog, '');
      const imported = await run('bash', [path.join(here, 'gates/reimport.sh'), transformer, input, wp], env, undefined, importLog);
      if (imported.status !== 0) throw new Error(known[site].id ? `import failed (${importLog})` : importFailure(imported.stderr, importLog));
      const url = imported.stdout.trim().split('\n').at(-1);
      if (isUpload) result.opened = importedUploadMode(wp);
      if (evaluate) {
        result.evaluation = await evaluate({ site, capture, wp, url, sourceUrl: known[site].url, routes: selection, dir, env, clientEntry });
        return result;
      }
      // Structure and weight of the import; a failure to measure them never hides the cells.
      try {
        const { stylesheet, ...structure } = await siteStructure(STUDIO_WP, wp);
        const receipt = siteImportTime(wp);
        result.metrics = { ...structure, stylesheet, css: await routeCss(url, routes), page: await routeWeight(url, routes), import: receipt };
      } catch (error) {
        result.metrics_error = `metrics: ${error.message}`;
      }
      const php = result.metrics?.import?.php;
      if (expected && !phpMatches(expected, php)) {
        const was = expected.metrics?.import?.php || 'no instruction count';
        result.rebaseline = { baseline: was, measured: php, php };
        throw new Error(`rebaseline: ${expectedPath(site)} was measured with ${was}, this replay runs PHP ${php}; record it again`);
      }
      const { command, reportPath, timeoutMs } = compareInvocation(capture, url, clientEntry);
      // A site with chosen routes compares only those (scoped-compare.mjs).
      const scopeFile = selection && path.join(dir, 'compare-scope.json');
      if (scopeFile) save(scopeFile, [{ cells: routes.flatMap(route => WIDTHS.map(width => ({ route, width }))) }]);
      const [program, ...argv] = scopeFile ? forCapture(capture, clientCommand(clientEntry, '--scoped-compare', capture, url, scopeFile, ...[sourceObservationsFor(clientEntry)].filter(Boolean))) : command;
      fs.rmSync(reportPath, { force: true });
      const log = path.join(dir, 'compare.log');
      fs.writeFileSync(log, '');
      const compared = await run(program, argv, env, timeoutMs, log);
      if (!known[site].id) logSourceObservations(compared.stderr);
      if (compared.timedOut) throw new Error(`compare_timeout: budget ${Math.round(timeoutMs / 60_000)} min (${log})`);
      assertClientBrowser(compared, null, log);
      // The client exits 1 when a cell differs; a scoped compare exits 0 once it reported.
      if (!(scopeFile ? [0] : [0, 1]).includes(compared.status)) throw new Error(`compare failed (${log})${known[site].id ? '' : `: ${(compared.stderr || compared.stdout).trim().slice(-500)}`}`);
      const parity = json(reportPath);
      assertClientBrowser(compared, parity, log);
      result.cells = visualCells(capture, routes, parity, known[site].url).cells.map(c => ({ ...c, pass: c.verified && c.scores.every(s => s.pass), classes: Object.fromEntries(classCounts(c.scores.flatMap(s => s.failures || []))) }));
      if (!result.cells.some(c => c.verified)) throw new Error('no measured cells');
      // Frozen source readiness failures cannot be measured by any candidate.
      // Keep their original reasons in expected.json, rather than masking a
      // candidate/compare failure or manufacturing a passing result.
      const reference = json(path.join(capture, 'fidelity-reference.json'));
      const frozenUnready = result.cells.filter(c => !c.verified && !c.scores.length && c.pending.length > 0 && c.pending.every(p => String(p.reason).includes('Source evidence unready:')) && reference.entries?.some(e => e.route === c.route && e.viewport === c.width && e.readiness?.ready === false));
      result.frozen_unmeasured = frozenUnready.map(c => ({ route: c.route, width: c.width, evidence: reference.entries.filter(e => e.route === c.route && e.viewport === c.width) }));
      if (mode !== 'replay') {
        result.unmeasured = result.cells.filter(c => !c.verified).map(c => `${c.route}@${c.width}`);
        // A recording is saved once every replay measured all it can (measure below).
        if (mode === 'record') result.recordable = { client, capture: captureIdentity(capture, selection), complete: result.unmeasured.length === frozenUnready.length };
      } else {
        Object.assign(result, compareCells(expected.cells, result.cells));
        result.baseline_metrics = expected.metrics ?? null;
        result.capture = expected.capture;
        // Page weight and import instructions worse than the baseline's beyond their noise floor.
        result.regressions.push(...metricRegressions(result.baseline_metrics, result.metrics));
        result.unmeasured.push(...metricUnmeasured({ baseline: result.baseline_metrics, head: result.metrics }));
        result.frozen_unmeasured = result.frozen_unmeasured.filter(c => expected.frozen_unmeasured?.some(e => e.route === c.route && e.width === c.width));
      }
      result.unmeasured = result.unmeasured.filter(key => !result.frozen_unmeasured.some(c => key === `${c.route}@${c.width}`));
    } catch (error) {
      result.unmeasured.push(error.message);
    } finally {
      const failed = result.unmeasured.length || result.regressions.length || result.evaluation?.differences?.length;
      const keep = args.out && (!keepFailures || failed);
      if (fs.existsSync(wp)) keep ? stopSite(wp) : deleteSite(wp);
      result.seconds = (Date.now() - start) / 1000;
      if (!keep) fs.rmSync(dir, { recursive: true, force: true });
      else if (keepFailures) { kept = true; result.kept_path = dir; }
    }
    return result;
  }
  async function measure(site) {
    const runs = [];
    for (let i = 0; i < repeat; i++) runs.push(await replaySite(site, repeat > 1 ? i + 1 : 0));
    if (evaluate) return runs[0];
    const { recordable, ...merged } = mergeRuns(runs);
    if (mode === 'record') merged.unmeasured.push(...metricUnmeasured({ baseline: merged.metrics }));
    if (mode === 'record' && runs.every(r => r.recordable?.complete)) save(expectedPath(site), { blocks_engine_sha: sha, ssi_release: release, wordpress, client_package: recordable.client, capture: recordable.capture, frozen_unmeasured: merged.frozen_unmeasured, cells: merged.cells, metrics: merged.metrics });
    return merged;
  }
  await Promise.all(Array.from({ length: Math.min(jobs, sites.length) }, async () => {
    while (index < sites.length) { const i = index++; results[i] = await measure(sites[i]); }
  }));
  if (!args.out) fs.rmSync(out, { recursive: true, force: true });
  else if (keepFailures && !kept) fs.rmSync(work, { recursive: true, force: true });
  else for (let i = 1; i <= clients.size; i++) fs.rmSync(path.join(work, `capture-client-${i}`, 'node_modules'), { recursive: true, force: true });
  const regressed = results.some(s => s.regressions.length > 0);
  const rebaseline = results.filter(s => s.rebaseline).map(s => s.site);
  return publicReport(known, { blocks_engine_sha: sha, ssi_release: release, wordpress, sites: results, regressed, ...(kept ? { kept_path: work } : {}), ...(rebaseline.length ? { rebaseline } : {}) });
}

// A baseline's score: its measured and passing cells.
export function baselineScore(expected) {
  if (!expected?.cells) return null;
  return { cells: expected.cells.length, measured: expected.cells.filter(c => c.verified).length, passed: expected.cells.filter(c => c.pass).length };
}
const readJson = file => { try { return json(file); } catch { return null; } };
const clientVersion = capture => readJson(path.join(capture, 'capture-receipt.json'))?.producer?.version || 'unknown';

// A template sample of 40 routes takes over half an hour on a busy machine.
const CAPTURE_TIMEOUT_MS = 3 * 60 * 60_000;

// The loop's capture (capture.sh): the latest released client with compare-client.json's arguments.
export const loopCapture = {
  package: () => checked('bash', [path.join(here, 'capture.sh'), 'package']),
  run: (pkg, url, scratch, upload) => checked('bash', [path.join(here, 'capture.sh'), 'run', pkg, url, scratch, path.dirname(scratch), ...(upload ? [upload] : [])], process.env, CAPTURE_TIMEOUT_MS).then(out => out.split('\n').at(-1)),
};

// The current trunk's baseline directory: the --blocks-engine checkout and the
// SSI release (--ssi-zip, SSI_ZIP or the newest release), keyed as the corpus
// check keys it. The release zip is kept for `record` (zip; dropped by cleanup).
export async function trunkBaseline(args) {
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-recapture-release-'));
  const zip = path.join(scratch, 'static-site-importer.zip');
  const given = args['ssi-zip'] || process.env.SSI_ZIP || '';
  try {
    const release = await checked('bash', [path.join(here, 'ssi-release.sh'), zip], { ...process.env, SSI_ZIP: given ? path.resolve(given) : '' });
    const sha = await transformerSha(transformerDir(path.resolve(args['blocks-engine'])));
    return { baseline: baselineDir(args.corpus, sha, release), zip, cleanup: () => fs.rmSync(scratch, { recursive: true, force: true }) };
  } catch (error) {
    fs.rmSync(scratch, { recursive: true, force: true });
    throw error;
  }
}

// Recapture corpus sites with the latest released capture client, one at a
// time, and record their baselines (`record`) under --baseline, or by default
// under the current trunk's baseline (trunkBaseline). The previous site
// directory stays beside it as <site>.pre-<old client version>. A site whose
// new capture fails or cannot be fully recorded keeps its previous capture and
// baseline. Baselines of other trunks keep the previous capture's identity, so
// the corpus check re-records them (staleBaselines).
export async function recaptureCorpus(args, { capture = loopCapture, record = recordArgs => replayCorpus('record', recordArgs), trunk = trunkBaseline } = {}) {
  if (!args.corpus || !args['blocks-engine'] || !args.sites) throw new Error('usage: corpus.mjs recapture --corpus <dir> --sites a,b --blocks-engine <trunk checkout> [--importer-source <dir>] [--ssi-zip <zip>] [--baseline <dir>] [--repeat N] [--out <dir>] [--wp-version <version>]');
  const corpus = path.resolve(args.corpus);
  const known = corpusSites(corpus);
  const sites = args.sites.split(',');
  if (sites.some(s => !known[s])) throw new Error('unknown site selection');
  const client = json(path.join(here, 'compare-client.json'));
  const wordpress = useWordPress(args['wp-version']);
  const pkg = await capture.package();
  const current = args.baseline ? { baseline: path.resolve(args.baseline), cleanup: () => {} } : await trunk(args);
  try {
    return publicReport(known, { wordpress, ...await recaptureSites(args, { corpus, known, sites, client, pkg, capture, record, baseline: current.baseline, zip: current.zip }) });
  } finally {
    current.cleanup();
  }
}

async function recaptureSites(args, { corpus, known, sites, client, pkg, capture, record, baseline, zip }) {
  fs.mkdirSync(baseline, { recursive: true });
  const expectedPath = site => path.join(baseline, `${site}.json`);
  const recordArgs = { ...args, baseline, ...(zip ? { 'ssi-zip': zip } : {}) };
  const results = [];
  for (const site of sites) {
    const siteDir = path.join(corpus, site), old = path.join(siteDir, 'capture');
    const receipt = readJson(path.join(old, 'capture-receipt.json'));
    const before = readJson(expectedPath(site));
    const result = { site, url: known[site].url, baseline, old_client: fs.existsSync(old) ? clientVersion(old) : null, new_client: null, before: baselineScore(before), after: null };
    results.push(result);
    // Already captured by this release with these options: nothing to refresh.
    if (receipt?.producer?.package === pkg && (!uploadId(known[site].url) || hasUploadDate(old)) && Object.entries(client.capture_options).every(([k, v]) => receipt.captureOptions?.[k] === v)) {
      Object.assign(result, { status: 'current', new_client: result.old_client, after: result.before });
      continue;
    }
    const scratch = fs.mkdtempSync(path.join(corpus, `.recapture-${site}-`));
    const previous = path.join(corpus, `${site}.pre-${result.old_client || 'none'}`);
    const baselineText = fs.existsSync(expectedPath(site)) ? fs.readFileSync(expectedPath(site), 'utf8') : null;
    let moved = false, created = false;
    try {
      if (fs.existsSync(siteDir) && fs.existsSync(previous)) throw new Error(`${previous} already exists`);
      const upload = uploadId(known[site].url) ? path.join(old, UPLOAD_FILES) : undefined;
      const kept = await capture.run(pkg, known[site].url, path.join(scratch, 'capture'), upload);
      if (!fs.existsSync(path.join(kept, 'capture-receipt.json'))) throw new Error(`the capture client kept no capture for ${known[site].url}`);
      result.new_client = clientVersion(kept);
      // The new site directory: the new capture, and the previous directory's other files.
      if (fs.existsSync(siteDir)) { fs.renameSync(siteDir, previous); moved = true; }
      fs.mkdirSync(siteDir, { recursive: true }); created = true;
      if (moved) for (const entry of fs.readdirSync(previous)) if (entry !== 'capture') fs.cpSync(path.join(previous, entry), path.join(siteDir, entry), { recursive: true });
      fs.renameSync(kept, path.join(siteDir, 'capture'));
      const recorded = await record({ ...recordArgs, sites: site, jobs: '1' });
      const measured = recorded.sites?.find(s => s.site === site);
      const written = fs.existsSync(expectedPath(site)) ? fs.readFileSync(expectedPath(site), 'utf8') : null;
      if (!measured || measured.unmeasured.length || written === null || written === baselineText) throw new Error(`record could not measure the new capture: ${(measured?.unmeasured ?? recorded.unmeasured ?? ['no result']).join('; ') || 'no baseline written'}`);
      Object.assign(result, { status: 'recaptured', previous: moved ? previous : null, after: baselineScore(JSON.parse(written)) });
    } catch (error) {
      // Keep the previous capture and baseline.
      if (created) fs.rmSync(siteDir, { recursive: true, force: true });
      if (moved) fs.renameSync(previous, siteDir);
      if (baselineText === null) fs.rmSync(expectedPath(site), { force: true });
      else fs.writeFileSync(expectedPath(site), baselineText);
      Object.assign(result, { status: 'failed', error: error.message, after: result.before });
    } finally {
      // The capture log stays under --out; the scratch capture is otherwise dropped.
      if (args.out) fs.cpSync(scratch, path.join(path.resolve(args.out), `recapture-${site}`), { recursive: true });
      fs.rmSync(scratch, { recursive: true, force: true });
    }
  }
  return { client_package: pkg, sites: results, failed: results.some(r => r.status === 'failed') };
}

async function main() {
  const { values: args, positionals } = parseArgs({ allowPositionals: true, options: { ...Object.fromEntries(['corpus', 'blocks-engine', 'importer-source', 'sites', 'jobs', 'out', 'variant', 'ssi-zip', 'baseline', 'repeat', 'wp-version', 'pass', 'routes'].map(k => [k, { type: 'string' }])), 'keep-failures': { type: 'boolean' } } });
  if (positionals[0] === 'tools') throw new Error('Use gates/tools.mjs for tools replay');
  if (positionals[0] === 'add') {
    console.log(JSON.stringify(addCorpusSite(args)));
    return;
  }
  if (positionals[0] === 'recapture') {
    const result = await recaptureCorpus(args);
    console.log(JSON.stringify(result));
    process.exitCode = result.failed ? 1 : 0;
    return;
  }
  const result = await replayCorpus(positionals[0], args);
  console.log(JSON.stringify(result));
  process.exitCode = result.regressed || result.sites.some(s => s.unmeasured.length) ? 1 : 0;
}
if (isEntry(import.meta.url)) main().catch(error => {
  console.log(JSON.stringify({ sites: [], regressed: false, unmeasured: [error.message] }));
  process.exitCode = 1;
});
