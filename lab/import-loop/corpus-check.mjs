// Cross-site no-regression for confirm.mjs, on the frozen corpus (corpus.mjs).
//
// A head that passes on the site under repair must also leave every frozen
// corpus site no worse than the pass's trunk transformer and importer release.
// The baseline for that trunk and release is recorded once, under a lock, since
// per-Cook confirms run at once; each head then replays against it. Page
// weight and import instructions worse than the baseline's beyond their noise
// floor (corpus-metrics.mjs METRIC_NOISE) are listed with the regressed cells.
// A regressed cell is rechecked on the head and on the head's own base
// (recheckRegressions): one the head's recheck drops is flaky, and one the base
// shows too is pre-existing on trunk; neither is a regression. Regressions
// refute the head, and confirm records them on its pull request (CORPUS_NOTE),
// where the next triage reads them to rework it. A head the corpus could not
// measure stays unconfirmed.
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { INSTRUCTIONS_CELL, metricChanges, metricRegressions, metricSummary, metricUnmeasured, phpMatches } from './corpus-metrics.mjs';
import { baselineDir, staleBaselines, wordpressMatches } from './corpus.mjs';
import { useStudio, wordpressVersion } from './studio.mjs';
import { pooled, running } from './lib.mjs';
import { splitFlaky } from './flake.mjs';
import { publicId } from './public-text.mjs';

const KNOWN_SITES = JSON.parse(fs.readFileSync(new URL('./sites.json', import.meta.url), 'utf8'));
export const CORPUS_NOTE = '<!-- import-loop:corpus-refuted ';
const NAMES_NOTE = '<!-- import-loop:names-site ';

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
    // Sites whose baseline was measured on another WordPress version or PHP
    // build: neither regressed nor improved, they need a rebaseline (corpus.mjs).
    rebaseline: sites.filter((s) => s.rebaseline).map((s) => ({ site: s.site, ...s.rebaseline })),
    metrics: sites.map((s) => ({ site: s.site, before: s.baseline_metrics ?? null, after: s.metrics ?? null })),
    structure: metricChanges(sites.map((s) => ({ site: s.site, before: s.baseline_metrics, after: s.metrics }))),
  };
}

// What confirm recorded on a pull request under `marker` for this exact head, or null.
const refutationNote = (comments, marker, head) => {
  const body = comments.findLast((comment) => comment.body?.startsWith(marker))?.body;
  const note = body && JSON.parse(body.slice(marker.length, body.indexOf(' -->')));
  return note?.head === head ? note : null;
};
export const corpusRefutation = (comments, head) => refutationNote(comments, CORPUS_NOTE, head)?.regressed ?? null;
// The added lines (`file:line`) that name the imported site.
export const namesRefutation = (comments, head) => refutationNote(comments, NAMES_NOTE, head)?.lines ?? null;
export const namesNote = (head, lines) => [
  `${NAMES_NOTE}${JSON.stringify({ head, lines })} -->`,
  `Import loop refused head \`${head.slice(0, 8)}\`: its diff names the imported site, which is private, at:`,
  '',
  ...lines.map((line) => `- \`${line}\``),
  '',
  'The next pass reworks this head on its branch.',
].join('\n');

// GitHub caps status descriptions at 140 characters. Corpus sites without a
// baseline were not replayed: a verdict names them ahead of its notes, so the
// cap cuts the notes first, and names that do not fit are counted.
const STATUS_LIMIT = 140;
function namingUnmeasured(verdict, names) {
  if (!names.length) return verdict;
  const naming = (n) => `${verdict}; not measured: ${[...names.slice(0, n), ...(n < names.length ? [`+${names.length - n} more`] : [])].join(', ')}`;
  let n = names.length;
  while (n > 0 && naming(n).length > STATUS_LIMIT) n--;
  return naming(n);
}

// The status a replay verdict posts: GitHub caps descriptions at 140 characters.
// Structure and weight that moved against the trunk baseline follow the cell verdict.
// Cells that flipped between runs are counted as flaky, and cells trunk shows
// too as pre-existing on trunk (corpus-check.mjs); neither fails a head.
const cellCount = (list, label) => list.length ? [`${list.reduce((n, f) => n + f.cells.length, 0)} ${label}: ${list.map((f) => f.site).join(', ')}`] : [];
export function corpusStatus({ failing, reasons, structure = [], flaky = [], preexisting = [], unbaselined = [] }, sites) {
  const regressed = failing.flatMap((f) => f.corpus || []);
  const moved = structure.length ? `; ${metricSummary(structure)}` : '';
  const notes = [...cellCount(flaky, 'flaky'), ...cellCount(preexisting, 'pre-existing on trunk')];
  const flickered = notes.length ? ` (${notes.join('; ')})` : '';
  if (regressed.length) return { state: 'failure', description: `${namingUnmeasured(`worse on ${regressed.map((r) => `${r.site} (${r.cells.length})`).join(', ')}`, unbaselined)}${flickered}${moved}`.slice(0, STATUS_LIMIT) };
  if (reasons.length) return { state: 'error', description: reasons[0].slice(0, STATUS_LIMIT) };
  const count = unbaselined.length ? `${sites.length} of ${sites.length + unbaselined.length}` : sites.length;
  return { state: 'success', description: `${namingUnmeasured(`no regression on ${count} corpus sites`, unbaselined)}${flickered}${moved}`.slice(0, STATUS_LIMIT) };
}

export const corpusNote = (head, regressed, baseline) => [
  `${CORPUS_NOTE}${JSON.stringify({ head, regressed })} -->`,
  `Import loop refuted head \`${head.slice(0, 8)}\`: replaying the frozen capture corpus with it (static-site-importer \`lab/import-loop/corpus.mjs\`) makes other sites worse than the pass's trunk and release (baseline \`${path.basename(baseline)}\`):`,
  '',
  ...regressed.map((r) => `- ${r.site}: ${r.cells.map((c) => `\`${c}\``).join(', ')}`),
  '',
  'A fix must leave every corpus site no worse. The next pass reworks this head on its branch.',
].join('\n');

// The comment on a confirmed head that ran other over-budget blockers further
// past their limit. `warnings` are accept.mjs's entries; `findings` name them,
// by check alone for a site that is no public demo: a subject quotes the page.
export const warningsNote = (head, site, warnings, findings = []) => {
  const lines = new Map(warnings.map(({ signature, after, excess }) => {
    const finding = findings.find((f) => f.signature === signature);
    const subject = publicId() ? null : finding?.subject;
    const name = finding ? `${finding.check}${subject && subject !== finding.check ? ` (${subject})` : ''} ` : '';
    return [signature, `- ${name}\`${signature}\`: ${after} occurrence${after === 1 ? '' : 's'}, ${excess.before} -> ${excess.after} past the limit`];
  }));
  return `Import loop confirmed this head \`${head.slice(0, 8)}\` as incremental progress on ${site}: its own finding improves with no regression. It lands with these warnings, blockers that fail in the same places and run further past their limit; each stays tracked and the next pass measures it:\n\n${[...lines.values()].join('\n')}`;
};

// Cell keys per site, from [{site, cells}].
const cellsOf = (list, site) => list.find((r) => r.site === site)?.cells || [];

// Separates a regression from flicker and from trunk's own state. A regressed
// cell stands only when the head's recheck repeats it and its base, replayed
// against the same baseline, stays put on it. One the head repeats and the base
// reports too is pre-existing on trunk. One the head's recheck drops flipped
// between runs and is flaky. Neither fails a head (splitFlaky, flake.mjs).
export function recheckRegressions(first, headAgain, baseAgain) {
  const regressed = [], flaky = [], preexisting = [];
  for (const { site, cells } of first) {
    const split = splitFlaky(cells, { repeated: cellsOf(headAgain, site), onBase: cellsOf(baseAgain, site) });
    if (split.regressed.length) regressed.push({ site, cells: split.regressed });
    if (split.preexisting.length) preexisting.push({ site, cells: split.preexisting });
    if (split.flaky.length) flaky.push({ site, cells: split.flaky });
  }
  return { regressed, flaky, preexisting };
}

// Both rechecks' regressed cells, with the instruction cell decided by
// comparing the two counts, not each with the baseline: the head repeats it when
// its count is worse than its base's, or when either went unmeasured.
export function recheckedCells(headAgain, baseAgain) {
  const after = (outcome, site) => outcome.metrics.find((m) => m.site === site)?.after;
  const others = (outcome, site) => cellsOf(outcome.regressed, site).filter((c) => c !== INSTRUCTIONS_CELL);
  const sites = headAgain.metrics.map((m) => m.site);
  const worse = (site) => {
    const base = after(baseAgain, site), head = after(headAgain, site);
    return metricUnmeasured({ base, head }).length > 0 || metricRegressions(base, head).includes(INSTRUCTIONS_CELL);
  };
  return [
    sites.map((site) => ({ site, cells: [...others(headAgain, site), ...(worse(site) ? [INSTRUCTIONS_CELL] : [])] })),
    sites.map((site) => ({ site, cells: others(baseAgain, site) })),
  ];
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

// Failures of the recording's own setup (playwright.mjs, or the whole run),
// which say nothing about the site: the next run records it again. Any other
// reason is what trunk measured, and stands for this trunk and release.
const SETUP_FAILURE = /\b(?:capture_client_install_failed|capture_client_missing_entry|playwright_browser_unavailable|corpus_recording_failed): /;

// Why a recording wrote no baseline for a site. One the run never reported was
// lost with the run itself.
function lossReason(result, site) {
  const own = result.sites?.find((s) => s.site === site);
  return own ? own.unmeasured?.join('; ') || 'no baseline written' : `corpus_recording_failed: ${result.unmeasured?.join('; ') || 'the run did not report the site'}`;
}

const baselinedSites = (baseline, sites) => fs.readdirSync(baseline).filter((f) => f.endsWith('.json') && !f.startsWith('.')).map((f) => f.slice(0, -5)).filter((s) => !sites || sites.split(',').includes(s));

// The selected corpus sites with no baseline: of `sites`, or of every site the
// corpus holds or a recording listed (`unmeasured`, each `<site>: <reason>`).
function unbaselinedSites(root, baseline, sites, unmeasured = []) {
  const selected = sites ? sites.split(',') : [...fs.readdirSync(root).filter((s) => KNOWN_SITES[s]), ...unmeasured.map((u) => u.split(': ')[0])];
  const have = baselinedSites(baseline);
  return [...new Set(selected)].filter((s) => !have.includes(s)).sort();
}

// A site recaptured since this baseline was recorded (corpus.mjs recapture)
// has a baseline from its previous capture, and one measured on another
// WordPress version than the loop's (studio.mjs wordpressVersion), or with
// another PHP build than `php` or no instruction count, needs a rebaseline. Each
// is recorded again, with the sites in `retry` (lost to a setup failure); one
// that cannot be is dropped from the baseline and listed with the reason among
// its unmeasured sites, never replayed against the old cells nor left out silently.
function rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress, php, retry = [] }) {
  const stale = staleBaselines(root, baseline, baselinedSites(baseline, sites), wordpress, php);
  const again = [...stale, ...retry];
  if (!again.length) return;
  const reasons = new Map(stale.map((site) => {
    const expected = JSON.parse(fs.readFileSync(path.join(baseline, `${site}.json`), 'utf8'));
    return [site, !wordpressMatches(expected, wordpress) ? `measured on another WordPress version than ${wordpress} (rebaseline)` : !phpMatches(expected, php) ? `not counted with PHP ${php} (rebaseline)` : 'recaptured'];
  }));
  const why = (site) => reasons.get(site), rebaselined = stale.filter((site) => why(site) !== 'recaptured');
  log(`corpus baseline ${path.basename(baseline)}: ${again.map((site) => `${site} ${why(site) || 'lost to a setup failure'}`).join(', ')}; recording again`);
  const result = recordRun('record', ['--blocks-engine', triage.transformer, '--baseline', baseline, '--sites', again.join(',')]);
  const lostStale = staleBaselines(root, baseline, stale, wordpress, php);
  for (const site of lostStale) fs.rmSync(path.join(baseline, `${site}.json`), { force: true });
  const lost = again.filter((site) => !fs.existsSync(path.join(baseline, `${site}.json`)));
  const prior = JSON.parse(fs.readFileSync(recorded, 'utf8'));
  fs.writeFileSync(recorded, JSON.stringify({
    ...prior,
    unmeasured: [...(prior.unmeasured || []).filter((u) => !again.some((site) => u.startsWith(`${site}: `))), ...lost.map((site) => `${site}: ${why(site) ? `${why(site)}, and its baseline could not be recorded again: ` : ''}${lossReason(result, site)}`)],
    rerecorded: [...(prior.rerecorded || []), ...again.filter((site) => !lost.includes(site))],
    ...(rebaselined.length ? { rebaselined: [...(prior.rebaselined || []), ...rebaselined.filter((site) => !lost.includes(site))], wordpress } : {}),
  }, null, 2));
}

// heads: [{verdict, key, transformer, importer?, importerBase?} | {verdict, key, skip}]
// runCorpus(mode, args) runs corpus.mjs and returns (or resolves to) its parsed
// report; tests replay fixtures through it. Recording the baseline runs alone;
// head replays then run `concurrency` at a time, each corpus.mjs run in its own
// scratch directory, and summary.heads keeps the order heads were given in.
export async function corpusCheck({ corpus, sites, triage, here, log, heads, runCorpus, concurrency = 1, replayOut, onKept = () => {} }) {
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
    if (fs.existsSync(recorded)) {
      const prior = JSON.parse(fs.readFileSync(recorded, 'utf8')).unmeasured || [];
      const retry = unbaselinedSites(root, baseline, sites, prior).filter((site) => prior.some((u) => u.startsWith(`${site}: `) && SETUP_FAILURE.test(u)));
      rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress, retry });
      return;
    }
    const start = Date.now();
    const result = recordRun('record', ['--blocks-engine', triage.transformer, '--baseline', baseline, ...(sites ? ['--sites', sites] : [])]);
    const unmeasured = corpusOutcome(result).unmeasured;
    // A recording that measured no site is retried by the next confirm.
    if (!fs.existsSync(baseline) || !fs.readdirSync(baseline).some((f) => f.endsWith('.json'))) { unrecorded = unmeasured; log(`corpus baseline not recorded: ${unmeasured.join('; ').slice(0, 500)}`); return; }
    // A run that died part-way reports no site: each one it left is listed by name.
    const reported = corpusOutcome({ sites: result.sites }).unmeasured;
    const unreported = unbaselinedSites(root, baseline, sites).filter((site) => !result.sites?.some((s) => s.site === site));
    fs.writeFileSync(recorded, JSON.stringify({ seconds: (Date.now() - start) / 1000, wordpress, unmeasured: [...reported, ...unreported.map((site) => `${site}: ${lossReason(result, site)}`)] }, null, 2));
  });
  // Sites trunk itself cannot measure have no baseline: reported, never dropped silently.
  const baselined = !fs.existsSync(recorded) ? [] : baselinedSites(baseline, sites);
  Object.assign(summary, { baseline, wordpress, sites: baselined, unbaselined: fs.existsSync(recorded) ? JSON.parse(fs.readFileSync(recorded, 'utf8')).unmeasured : unrecorded?.length ? unrecorded : ['no site measured at trunk'] });
  const unbaselined = baselined.length ? unbaselinedSites(root, baseline, sites, summary.unbaselined) : [];
  const replay = (at, on) => corpusRun('replay', ['--blocks-engine', at.transformer, '--baseline', baseline, '--sites', on.join(','), ...(at.importer ? ['--importer-source', at.importer] : [])]);
  // A base's own recheck, once per site across every head on that base, even
  // when heads replaying at once ask for the same site: trunk's transformer, with
  // the importer sources an importer head was merged onto (importerBase).
  const baseRechecked = new Map();
  const baseRecheck = async (importer, on) => {
    const key = (site) => `${importer || ''}\n${site}`;
    const missing = on.filter((s) => !baseRechecked.has(key(s)));
    if (missing.length) {
      const again = replay({ transformer: triage.transformer, importer }, missing);
      for (const s of missing) baseRechecked.set(key(s), again);
    }
    const results = await Promise.all(on.map((site) => baseRechecked.get(key(site))));
    return corpusOutcome({ sites: on.flatMap((site, i) => (results[i].sites || []).filter((s) => s.site === site)) });
  };
  const replayed = new Map();
  await pooled(measured.map((head) => async () => {
    if (!baselined.length) { head.verdict.reasons.push(`the corpus has no measured baseline at ${path.basename(baseline)}`); return; }
    head.verdict.unbaselined = unbaselined;
    const start = Date.now();
    let result = await replay(head, baselined);
    // The PHP build is known once an import ran on it: baselines counted with
    // another are recorded again, and only their sites replayed again.
    const recount = (result.sites || []).filter((s) => s.rebaseline?.php);
    if (recount.length) {
      withLock(`${baseline}.lock`, () => rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress, php: recount[0].rebaseline.php }));
      const on = recount.map((s) => s.site).filter((site) => fs.existsSync(path.join(baseline, `${site}.json`)));
      const again = on.length ? (await replay(head, on)).sites || [] : [];
      result = { ...result, sites: result.sites.map((s) => again.find((a) => a.site === s.site) || s) };
    }
    const outcome = corpusOutcome(result);
    // A cell can fail one replay on a loaded machine; a regression stands only
    // when a second replay of its sites repeats it and the head's base stays put there.
    outcome.flaky = [];
    outcome.preexisting = [];
    if (outcome.regressed.length) {
      const sites = outcome.regressed.map((r) => r.site);
      const again = corpusOutcome(await replay(head, sites));
      Object.assign(outcome, recheckRegressions(outcome.regressed, ...recheckedCells(again, await baseRecheck(head.importerBase, sites))));
      outcome.unmeasured = [...outcome.unmeasured.filter((u) => !sites.some((site) => u.startsWith(`${site}: `))), ...again.unmeasured];
    }
    const seconds = (Date.now() - start) / 1000;
    log(head.key, `corpus: ${outcome.regressed.length} regressed, ${outcome.flaky.length} flaky, ${outcome.preexisting.length} pre-existing on trunk, ${outcome.improved.length} improved, ${outcome.rebaseline.length} to rebaseline, ${outcome.unmeasured.length} unmeasured in ${seconds}s`);
    replayed.set(head, { pr: head.key, seconds, ...outcome });
    head.verdict.structure = outcome.structure;
    head.verdict.flaky = outcome.flaky;
    head.verdict.preexisting = outcome.preexisting;
    if (outcome.regressed.length) head.verdict.failing.push({ corpus: outcome.regressed, baseline });
    else if (outcome.rebaseline.length) head.verdict.reasons.push(`corpus baseline needs a rebaseline: ${outcome.rebaseline.map((r) => `${r.site} (measured on ${r.baseline}, now ${r.measured})`).join(', ')}`.slice(0, 500));
    else if (outcome.unmeasured.length) head.verdict.reasons.push(`corpus replay could not measure: ${outcome.unmeasured.join('; ').slice(0, 500)}`);
  }), Math.max(1, Number(concurrency) || 1));
  for (const head of measured) if (replayed.has(head)) summary.heads.push(replayed.get(head));
  return { summary };
}
