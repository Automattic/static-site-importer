// Cross-site no-regression for confirm.mjs, on the frozen corpus (corpus.mjs).
//
// A head that passes on the site under repair must also leave every frozen
// corpus site no worse than the pass's trunk transformer and importer release.
// The baseline for that trunk and release is recorded once, under a lock, since
// per-Cook confirms run at once; each head then replays against it. Page
// weight and import time worse than the baseline's beyond their noise floor
// (corpus-metrics.mjs METRIC_NOISE) are listed with the regressed cells. A regressed
// cell is rechecked on the head and on trunk (recheckRegressions): one the
// head's recheck drops is flaky, and one trunk's own replay also reports is
// pre-existing on trunk; neither is a regression. An import CPU regression that
// repeats is settled by measuring the head and its base in alternating pairs
// (recheckCpu). Regressions
// refute the head, and confirm records them on its pull request (CORPUS_NOTE),
// where the next triage reads them to rework it. A head the corpus could not
// measure stays unconfirmed.
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { artifactRun, IMPORT_PAIRS, importMs, pairedCpu } from './compile-cpu.mjs';
import { METRIC_NOISE, metricChanges, metricSummary } from './corpus-metrics.mjs';
import { baselineDir, staleBaselines, wordpressMatches } from './corpus.mjs';
import { useStudio, wordpressVersion } from './studio.mjs';
import { pooled, running } from './lib.mjs';
import { splitFlaky } from './flake.mjs';

export const CORPUS_NOTE = '<!-- import-loop:corpus-refuted ';

// One replay's verdict: regressed and improved cells per site, anything the
// replay could not measure, and each site's structure and weight against the
// baseline's (`metrics`), with the values that moved (`structure`).
export function corpusOutcome(replay) {
  const sites = replay.sites || [];
  const per = (field) => sites.filter((s) => s[field]?.length).map((s) => ({ site: s.site, cells: s[field] }));
  return {
    regressed: per('regressions'),
    improved: per('improvements'),
    unmeasured: [...(replay.unmeasured || []), ...sites.filter((s) => s.unmeasured?.length).map((s) => `${s.site}: ${s.unmeasured.join('; ')}`)],
    // Sites whose baseline was measured on another WordPress version: neither
    // regressed nor improved, they need a rebaseline (corpus.mjs).
    rebaseline: sites.filter((s) => s.rebaseline).map((s) => ({ site: s.site, ...s.rebaseline })),
    metrics: sites.map((s) => ({ site: s.site, before: s.baseline_metrics ?? null, after: s.metrics ?? null })),
    structure: metricChanges(sites.map((s) => ({ site: s.site, before: s.baseline_metrics, after: s.metrics }))),
  };
}

// The regressions confirm recorded on a pull request for this exact head, or null.
export function corpusRefutation(comments, head) {
  for (const { body = '' } of [...comments].reverse()) {
    if (!body.startsWith(CORPUS_NOTE)) continue;
    const note = JSON.parse(body.slice(CORPUS_NOTE.length, body.indexOf(' -->')));
    return note.head === head ? note.regressed : null;
  }
  return null;
}

// The status a replay verdict posts: GitHub caps descriptions at 140 characters.
// Structure and weight that moved against the trunk baseline follow the cell verdict.
// Cells that flipped between runs are counted as flaky, and cells trunk shows
// too as pre-existing on trunk (corpus-check.mjs); neither fails a head.
const cellCount = (list, label) => list.length ? [`${list.reduce((n, f) => n + f.cells.length, 0)} ${label}: ${list.map((f) => f.site).join(', ')}`] : [];
export function corpusStatus({ failing, reasons, structure = [], flaky = [], preexisting = [] }, sites) {
  const regressed = failing.flatMap((f) => f.corpus || []);
  const moved = structure.length ? `; ${metricSummary(structure)}` : '';
  const notes = [...cellCount(flaky, 'flaky'), ...cellCount(preexisting, 'pre-existing on trunk')];
  const flickered = notes.length ? ` (${notes.join('; ')})` : '';
  if (regressed.length) return { state: 'failure', description: `worse on ${regressed.map((r) => `${r.site} (${r.cells.length})`).join(', ')}${flickered}${moved}`.slice(0, 140) };
  if (reasons.length) return { state: 'error', description: reasons[0].slice(0, 140) };
  return { state: 'success', description: `no regression on ${sites.length} corpus sites${flickered}${moved}`.slice(0, 140) };
}

export const corpusNote = (head, regressed, baseline) => [
  `${CORPUS_NOTE}${JSON.stringify({ head, regressed })} -->`,
  `Import loop refuted head \`${head.slice(0, 8)}\`: replaying the frozen capture corpus with it (static-site-importer \`lab/import-loop/corpus.mjs\`) makes other sites worse than the pass's trunk and release (baseline \`${path.basename(baseline)}\`):`,
  '',
  ...regressed.map((r) => `- ${r.site}: ${r.cells.map((c) => `\`${c}\``).join(', ')}`),
  '',
  'A fix must leave every corpus site no worse. The next pass reworks this head on its branch.',
].join('\n');

// Cell keys per site, from [{site, cells}].
const cellsOf = (list, site) => list.find((r) => r.site === site)?.cells || [];

// Separates a regression from flicker and from trunk's own state. A regressed
// cell stands only when the head's recheck repeats it and the trunk baseline,
// replayed again against its own recording, stays put on it. One the head
// repeats and trunk's replay reports too is the same on both sides:
// pre-existing on trunk. One the head's recheck drops flipped between runs and
// is flaky. Neither fails a head (splitFlaky, flake.mjs).
export function recheckRegressions(first, headAgain, trunkAgain) {
  const regressed = [], flaky = [], preexisting = [];
  for (const { site, cells } of first) {
    const split = splitFlaky(cells, { repeated: cellsOf(headAgain, site), onBase: cellsOf(trunkAgain, site) });
    if (split.regressed.length) regressed.push({ site, cells: split.regressed });
    if (split.preexisting.length) preexisting.push({ site, cells: split.preexisting });
    if (split.flaky.length) flaky.push({ site, cells: split.flaky });
  }
  return { regressed, flaky, preexisting };
}

// Import CPU depends on the machine's load, and the baseline was recorded under
// another one (SSI#4041). A regressed CPU cell stands only when the head is also
// slower than its base, past the noise floor, in alternating pairs; otherwise it
// is flaky. `input(site)` names what a pair measures: the site's kept artifact,
// compiled with trunk's and the head's transformer, or its frozen capture,
// imported with the base and the head importer (SSI#4063). A site without an
// input, or that cannot be measured, keeps its regression.
export const CPU_CELL = 'import_cpu_ms_per_page';
export async function recheckCpu(outcome, { base, head, input, pair, log, measure = pairedCpu }) {
  for (const entry of outcome.regressed.filter((r) => r.cells.includes(CPU_CELL))) {
    const measured = input(entry.site);
    if (!measured) { log(`${entry.site} CPU: the replay kept no import artifact to compile`); continue; }
    let paired;
    try { paired = await measure({ base, head, input: measured }); } catch (error) { log(`${entry.site} CPU: ${error.message}`); continue; }
    const held = paired.ratio > 1 + METRIC_NOISE[CPU_CELL];
    log(`${entry.site} CPU: ${((paired.ratio - 1) * 100).toFixed(1)}% against ${pair}, fastest of ${paired.pairs} pairs: ${held ? 'regressed' : 'flaky'}`);
    if (held) continue;
    entry.cells = entry.cells.filter((c) => c !== CPU_CELL);
    const flaky = outcome.flaky.find((f) => f.site === entry.site);
    if (flaky) flaky.cells.push(CPU_CELL); else outcome.flaky.push({ site: entry.site, cells: [CPU_CELL] });
  }
  outcome.regressed = outcome.regressed.filter((r) => r.cells.length);
}

const parsed = (run) => {
  try { return JSON.parse(String(run.stdout || '').trim().split('\n').at(-1)); } catch { return { sites: [], unmeasured: [`corpus.mjs exit ${run.status}: ${String(run.stderr || run.stdout || '').trim().slice(-300)}`] }; }
};
const sleep = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);

function holderAlive(lock) {
  let pid;
  try { pid = Number(fs.readFileSync(path.join(lock, 'pid'), 'utf8')); } catch { return true; } // still being written
  try { process.kill(pid, 0); return true; } catch (error) { return error.code === 'EPERM'; }
}

function withLock(lock, fn) {
  for (const start = Date.now(); ;) {
    try { fs.mkdirSync(lock); fs.writeFileSync(path.join(lock, 'pid'), String(process.pid)); break; } catch (error) {
      if (error.code !== 'EEXIST') throw error;
      // A lock whose holder has exited, or older than the longest recording, is stale.
      if (!holderAlive(lock) || Date.now() - fs.statSync(lock).mtimeMs > 2 * 3600_000) { fs.rmSync(lock, { recursive: true, force: true }); continue; }
      if (Date.now() - start > 2 * 3600_000) throw new Error(`corpus_baseline_lock_timeout: ${lock}`);
      sleep(10_000);
    }
  }
  try { return fn(); } finally { fs.rmSync(lock, { recursive: true, force: true }); }
}

// A site recaptured since this baseline was recorded (corpus.mjs recapture)
// has a baseline from its previous capture, and one measured on another
// WordPress version than the loop's (studio.mjs wordpressVersion) needs a
// rebaseline. Each is recorded again; one that cannot be is dropped from the
// baseline and listed with the reason among its unmeasured sites, never
// replayed against the old cells nor left out silently.
function rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress }) {
  const listed = fs.readdirSync(baseline).filter((f) => f.endsWith('.json') && !f.startsWith('.')).map((f) => f.slice(0, -5)).filter((s) => !sites || sites.split(',').includes(s));
  const stale = staleBaselines(root, baseline, listed, wordpress);
  if (!stale.length) return;
  const rebaselined = stale.filter((site) => { try { return !wordpressMatches(JSON.parse(fs.readFileSync(path.join(baseline, `${site}.json`), 'utf8')), wordpress); } catch { return false; } });
  const why = (site) => (rebaselined.includes(site) ? `measured on another WordPress version than ${wordpress} (rebaseline)` : 'recaptured');
  log(`corpus baseline ${path.basename(baseline)}: ${stale.map((site) => `${site} ${why(site)}`).join(', ')}; recording again`);
  const unmeasured = corpusOutcome(recordRun('record', ['--blocks-engine', triage.transformer, '--baseline', baseline, '--sites', stale.join(',')])).unmeasured;
  const lost = staleBaselines(root, baseline, stale, wordpress);
  for (const site of lost) fs.rmSync(path.join(baseline, `${site}.json`), { force: true });
  const reason = (site) => unmeasured.filter((u) => u.startsWith(`${site}: `)).map((u) => u.slice(site.length + 2)).join('; ') || 'no baseline written';
  const prior = JSON.parse(fs.readFileSync(recorded, 'utf8'));
  fs.writeFileSync(recorded, JSON.stringify({
    ...prior,
    unmeasured: [...(prior.unmeasured || []).filter((u) => !stale.some((site) => u.startsWith(`${site}: `))), ...lost.map((site) => `${site}: ${why(site)}, and its baseline could not be recorded again: ${reason(site)}`)],
    rerecorded: [...(prior.rerecorded || []), ...stale.filter((site) => !lost.includes(site))],
    ...(rebaselined.length ? { rebaselined: [...(prior.rebaselined || []), ...rebaselined.filter((site) => !lost.includes(site))], wordpress } : {}),
  }, null, 2));
}

// heads: [{verdict, key, transformer, importer?, importerBase?} | {verdict, key, skip}]
// runCorpus(mode, args) runs corpus.mjs and returns (or resolves to) its parsed
// report; tests replay fixtures through it. Recording the baseline runs alone;
// head replays then run `concurrency` at a time, each corpus.mjs run in its own
// scratch directory, and summary.heads keeps the order heads were given in.
export async function corpusCheck({ corpus, sites, triage, here, log, heads, runCorpus, concurrency = 1, replayOut, onKept = () => {}, measureCpu = pairedCpu }) {
  if (!corpus) return { summary: { status: 'not_configured' } };
  const root = path.resolve(corpus);
  // Every replay and recording runs one WordPress version: the pass's, else the loop's pin.
  const wordpress = triage.reimport.wordpress || wordpressVersion();
  const env = { ...process.env, SSI_ZIP: triage.reimport.ssi_zip, IMPORT_LOOP_STUDIO: useStudio(triage.reimport.studio), IMPORT_LOOP_WP_VERSION: wordpress };
  const argv = (mode, extra) => [path.join(here, 'corpus.mjs'), mode, '--corpus', root, ...extra, ...(replayOut ? ['--out', replayOut, '--keep-failures'] : [])];
  const kept = (result) => {
    if (result.kept_path) onKept(result.kept_path);
    return result;
  };
  const recordRun = (mode, extra) => kept(runCorpus ? runCorpus(mode, extra) : parsed(spawnSync('node', argv(mode, extra), { env, encoding: 'utf8', maxBuffer: 256 << 20 })));
  const corpusRun = async (mode, extra) => kept(runCorpus ? await runCorpus(mode, extra) : parsed(await running('node', argv(mode, extra), { env })));
  const measured = heads.filter((h) => !h.skip);
  const summary = { status: 'checked', heads: heads.filter((h) => h.skip).map((h) => ({ pr: h.key, skipped: h.skip })) };
  if (!measured.length) return { summary };
  const baseline = baselineDir(root, triage.trunk, triage.bases['static-site-importer']);
  const recorded = path.join(baseline, '.recorded.json');
  fs.mkdirSync(path.dirname(baseline), { recursive: true });
  let unrecorded = null;
  withLock(`${baseline}.lock`, () => {
    if (fs.existsSync(recorded)) { rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress }); return; }
    const start = Date.now();
    const result = recordRun('record', ['--blocks-engine', triage.transformer, '--baseline', baseline, ...(sites ? ['--sites', sites] : [])]);
    const unmeasured = corpusOutcome(result).unmeasured;
    // A recording that measured no site is retried by the next confirm.
    if (!fs.existsSync(baseline) || !fs.readdirSync(baseline).some((f) => f.endsWith('.json'))) { unrecorded = unmeasured; log(`corpus baseline not recorded: ${unmeasured.join('; ').slice(0, 500)}`); return; }
    fs.writeFileSync(recorded, JSON.stringify({ seconds: (Date.now() - start) / 1000, wordpress, unmeasured }, null, 2));
  });
  // Sites trunk itself cannot measure have no baseline: reported, never dropped silently.
  const baselined = !fs.existsSync(recorded) ? [] : fs.readdirSync(baseline).filter((f) => f.endsWith('.json') && !f.startsWith('.')).map((f) => f.slice(0, -5)).filter((s) => !sites || sites.split(',').includes(s));
  Object.assign(summary, { baseline, wordpress, sites: baselined, unbaselined: fs.existsSync(recorded) ? JSON.parse(fs.readFileSync(recorded, 'utf8')).unmeasured : unrecorded?.length ? unrecorded : ['no site measured at trunk'] });
  // The trunk baseline's own recheck, once per site across every head, even
  // when heads replaying at once ask for the same site.
  const trunkRechecked = new Map();
  const trunkRecheck = async (on) => {
    const missing = on.filter((s) => !trunkRechecked.has(s));
    if (missing.length) {
      const again = Promise.resolve(corpusRun('replay', ['--blocks-engine', triage.transformer, '--baseline', baseline, '--sites', missing.join(',')])).then(corpusOutcome);
      for (const s of missing) trunkRechecked.set(s, again.then((o) => cellsOf(o.regressed, s)));
    }
    return (await Promise.all(on.map(async (site) => ({ site, cells: await trunkRechecked.get(site) })))).filter((r) => r.cells.length);
  };
  const replayed = new Map();
  await pooled(measured.map((head) => async () => {
    if (!baselined.length) { head.verdict.reasons.push(`the corpus has no measured baseline at ${path.basename(baseline)}`); return; }
    const start = Date.now();
    const keptSites = new Map();
    const replay = async (on) => {
      const result = await corpusRun('replay', ['--blocks-engine', head.transformer, '--baseline', baseline, '--sites', on.join(','), ...(head.importer ? ['--importer-source', head.importer] : [])]);
      for (const s of result.sites || []) if (s.kept_path) keptSites.set(s.site, s.kept_path);
      return corpusOutcome(result);
    };
    const outcome = await replay(baselined);
    // A cell can fail one replay on a loaded machine; a regression stands only
    // when a second replay of its sites repeats it and trunk stays put there.
    outcome.flaky = [];
    outcome.preexisting = [];
    if (outcome.regressed.length) {
      const sites = outcome.regressed.map((r) => r.site);
      const again = await replay(sites);
      Object.assign(outcome, recheckRegressions(outcome.regressed, again.regressed, await trunkRecheck(sites)));
      // An importer head compiles with trunk's own transformer: its pairs import
      // with the sources it was merged onto (importerBase) and with its own.
      await recheckCpu(outcome, {
        log: (line) => log(head.key, line),
        ...(head.importer ? {
          base: head.importerBase, head: head.importer, pair: 'the base importer (whole imports)',
          input: (site) => path.join(root, site, 'capture'),
          measure: (pair) => measureCpu({ ...pair, pairs: IMPORT_PAIRS, compile: importMs({ transformer: triage.transformer, reimport: triage.reimport, wordpress, work: replayOut || os.tmpdir() }) }),
        } : {
          base: triage.transformer, head: head.transformer, pair: 'the trunk transformer (artifact compiles)',
          input: (site) => keptSites.has(site) ? artifactRun(path.join(keptSites.get(site), 'site')) : null,
          measure: measureCpu,
        }),
      });
      outcome.unmeasured = [...outcome.unmeasured.filter((u) => !sites.some((site) => u.startsWith(`${site}: `))), ...again.unmeasured];
    }
    const seconds = (Date.now() - start) / 1000;
    log(head.key, `corpus: ${outcome.regressed.length} regressed, ${outcome.flaky.length} flaky, ${outcome.preexisting.length} pre-existing on trunk, ${outcome.improved.length} improved, ${outcome.rebaseline.length} to rebaseline, ${outcome.unmeasured.length} unmeasured in ${seconds}s`);
    replayed.set(head, { pr: head.key, seconds, ...outcome });
    head.verdict.structure = outcome.structure;
    head.verdict.flaky = outcome.flaky;
    head.verdict.preexisting = outcome.preexisting;
    if (outcome.regressed.length) head.verdict.failing.push({ corpus: outcome.regressed, baseline });
    else if (outcome.rebaseline.length) head.verdict.reasons.push(`corpus baseline needs a rebaseline on WordPress ${wordpress}: ${outcome.rebaseline.map((r) => `${r.site} (measured on ${r.baseline})`).join(', ')}`.slice(0, 500));
    else if (outcome.unmeasured.length) head.verdict.reasons.push(`corpus replay could not measure: ${outcome.unmeasured.join('; ').slice(0, 500)}`);
  }), Math.max(1, Number(concurrency) || 1));
  for (const head of measured) if (replayed.has(head)) summary.heads.push(replayed.get(head));
  return { summary };
}
