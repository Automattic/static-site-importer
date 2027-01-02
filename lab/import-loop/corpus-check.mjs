// Cross-site no-regression for confirm.mjs, on the frozen corpus (corpus.mjs).
//
// A head that passes on the site under repair must also leave every frozen
// corpus site no worse than the pass's trunk transformer and importer release.
// The baseline for that trunk and release is recorded once, under a lock, since
// per-Cook confirms run at once; each head then replays against it. Page
// weight, import instructions and lost palette settings beyond their thresholds
// (corpus-metrics.mjs) are listed with the regressed cells.
// A regressed cell is rechecked on the head and on the head's own base
// (recheckRegressions): one the head's recheck drops is flaky, and one the base
// shows too is pre-existing on trunk; neither is a regression. Regressions
// refute the head, and confirm records them on its pull request (CORPUS_NOTE),
// where the next triage reads them to rework it. A head the corpus could not
// measure stays unconfirmed.
import fs from 'node:fs';
import path from 'node:path';
import { INSTRUCTIONS_CELL, metricChanges, metricRegressions, metricSummary, metricUnmeasured, phpMatches } from './corpus-metrics.mjs';
import { baselineDir, captureIdentity, staleBaselines, wordpressMatches } from './corpus.mjs';
import { deleteSite, useStudio, wordpressVersion } from './studio.mjs';
import { pooled, running } from './lib.mjs';
import { splitFlaky } from './flake.mjs';
import { withAsyncLock } from './lock.mjs';
import { corpusSites, publicReport } from './corpus-sites.mjs';
import { publicId } from './public-text.mjs';
import { compareCaptureSettings, compiledCaptureIdentity } from './corpus-palette.mjs';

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
export function corpusRefutation(comments, head, corpus) {
  const regressed = refutationNote(comments, CORPUS_NOTE, head)?.regressed ?? null;
  if (!corpus || !regressed) return regressed;
  const known = corpusSites(corpus);
  const current = regressed.filter(({ site, cells, capture }) => {
    if (cells?.[0]?.startsWith('compile_')) {
      try { return capture === compiledCaptureIdentity(corpus, site); }
      catch { return false; } // A missing compile capture is not a current refusal.
    }
    try { return !capture || capture === captureIdentity(path.join(corpus, site, 'capture'), known[site]?.routes); }
    catch { return true; } // An unreadable capture is not evidence of a recapture.
  });
  return current.length ? current : null;
}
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
// Structure and weight that moved against the baseline follow the cell verdict.
// Cells that flip between runs count as flaky, and cells the base also shows
// count as pre-existing; neither fails a head.
const NO_MEASURED_SITES = 'No corpus sites were measured.';
const cellCount = (list, label) => list.length ? [`${list.reduce((n, f) => n + f.cells.length, 0)} ${label}: ${list.map((f) => f.site).join(', ')}`] : [];
export function corpusStatus({ failing, reasons, structure = [], flaky = [], preexisting = [], unbaselined = [] }, sites, baselineLabel = 'trunk') {
  const regressed = failing.flatMap((f) => f.corpus || []);
  const moved = structure.length ? `; ${metricSummary(structure)}` : '';
  const notes = [...cellCount(flaky, 'flaky'), ...cellCount(preexisting, `pre-existing on ${baselineLabel}`)];
  const flickered = notes.length ? ` (${notes.join('; ')})` : '';
  if (regressed.length) return { state: 'failure', description: `${namingUnmeasured(`worse on ${regressed.map((r) => `${r.site} (${r.cells.length})`).join(', ')}`, unbaselined)}${flickered}${moved}`.slice(0, STATUS_LIMIT) };
  if (reasons.length) return { state: 'error', description: reasons[0].slice(0, STATUS_LIMIT) };
  if (!sites?.length) return { state: 'error', description: NO_MEASURED_SITES };
  const count = unbaselined.length ? `${sites.length} of ${sites.length + unbaselined.length}` : sites.length;
  return { state: 'success', description: `${namingUnmeasured(`no regression on ${count} corpus sites`, unbaselined)}${flickered}${moved}`.slice(0, STATUS_LIMIT) };
}

// Each regressed site may carry the capture identity from its replay baseline.
export const corpusNote = (head, regressed, baseline) => [
  `${CORPUS_NOTE}${JSON.stringify({ head, regressed })} -->`,
  `Import loop refuted head \`${head.slice(0, 8)}\`: replaying the frozen capture corpus with it (static-site-importer \`lab/import-loop/corpus.mjs\`) makes other sites worse than the pass's trunk and release (baseline \`${path.basename(baseline)}\`):`,
  '',
  ...regressed.map((r) => `- ${r.site}: ${r.cells.map((c) => `\`${c}\``).join(', ')}`),
  '',
  'A fix must leave every corpus site no worse. Triage reworks this head if any of these refusals still count.',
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

const parsed = (run, known) => {
  try { return JSON.parse(String(run.stdout || '').trim().split('\n').at(-1)); }
  catch {
    // Redact before clipping so a truncated URL cannot leave a host fragment.
    const { unmeasured: [detail] } = publicReport(known, { unmeasured: [String(run.stderr || run.stdout || '').trim()] });
    return { sites: [], unmeasured: [`corpus.mjs exit ${run.status}: ${detail.slice(-300)}`] };
  }
};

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
  const known = corpusSites(root);
  const selected = sites ? sites.split(',') : [...fs.readdirSync(root).filter((s) => known[s]), ...unmeasured.map((u) => u.split(': ')[0])];
  const have = baselinedSites(baseline);
  return [...new Set(selected)].filter((s) => !have.includes(s)).sort();
}

// Re-record baselines with a different capture, route selection, WordPress
// version or PHP build, along with sites newly added or lost to a setup failure
// (`retry`). Drop stale baselines that could not be replaced and report why.
async function rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress, php, retry = [] }) {
  const baselined = baselinedSites(baseline, sites);
  const stale = staleBaselines(root, baseline, baselined, wordpress, php);
  // Backfill from the baseline transformer, never from a head. If recording
  // fails, keep the old baseline usable for the other ratchets and retry later.
  const missingPalette = baselined.filter((site) => {
    if (stale.includes(site) || !fs.existsSync(path.join(root, site, 'capture', 'capture-receipt.json'))) return false;
    try {
      const { metrics } = JSON.parse(fs.readFileSync(path.join(baseline, `${site}.json`), 'utf8'));
      return !metrics?.palette || !metrics?.custom;
    } catch { return false; } // Replay reports an unreadable baseline.
  });
  const again = [...stale, ...missingPalette, ...retry];
  if (!again.length) return;
  const reasons = new Map(stale.map((site) => {
    const expected = JSON.parse(fs.readFileSync(path.join(baseline, `${site}.json`), 'utf8'));
    return [site, !wordpressMatches(expected, wordpress) ? `measured on another WordPress version than ${wordpress} (rebaseline)` : !phpMatches(expected, php) ? `not counted with PHP ${php} (rebaseline)` : 'recaptured'];
  }));
  const why = (site) => reasons.get(site), rebaselined = stale.filter((site) => why(site) !== 'recaptured');
  log(`corpus baseline ${path.basename(baseline)}: ${again.map((site) => `${site} ${why(site) || (missingPalette.includes(site) ? 'without palette counts' : 'without a baseline')}`).join(', ')}; recording again`);
  const result = await recordRun('record', ['--blocks-engine', triage.transformer, '--baseline', baseline, '--sites', again.join(',')]);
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
export async function corpusCheck({ corpus, heads, concurrency = 1, ...options }) {
  if (!corpus) return { summary: { status: 'not_configured' } };
  const summary = { status: 'checked', heads: heads.filter((h) => h.skip).map((h) => ({ pr: h.key, skipped: h.skip })) };
  const measured = heads.filter((h) => !h.skip);
  if (measured.length) await prepareCorpusCheck({ corpus, summary, ...options })(measured, concurrency);
  return { summary };
}

// Share the baseline and base rechecks even when a tools head comes between
// groups of product heads. The caller prepares the check only once, on admission.
export function prepareCorpusCheck({ corpus, sites, triage, here, log, summary, runCorpus, replayOut, onKept = () => {} }) {
  const root = path.resolve(corpus);
  // Every replay and recording runs one WordPress version: the pass's, else the loop's pin.
  const wordpress = triage.reimport.wordpress || wordpressVersion();
  const env = { ...process.env, SSI_ZIP: triage.reimport.ssi_zip, IMPORT_LOOP_STUDIO: useStudio(triage.reimport.studio), IMPORT_LOOP_WP_VERSION: wordpress };
  const argv = (mode, extra) => [path.join(here, 'corpus.mjs'), mode, '--corpus', root, ...extra, ...(replayOut ? ['--out', replayOut, '--keep-failures'] : [])];
  const known = corpusSites(root);
  const kept = (result) => {
    if (result.kept_path) onKept(result.kept_path);
    return result;
  };
  const corpusRun = async (mode, extra, signal) => {
    signal?.throwIfAborted();
    if (runCorpus) {
      const result = await runCorpus(mode, extra, signal);
      signal?.throwIfAborted();
      return kept(result);
    }
    const work = signal && replayOut ? fs.mkdtempSync(path.join(replayOut, 'run-')) : undefined;
    const run = await running('node', argv(mode, extra), { env: work ? { ...env, IMPORT_LOOP_CORPUS_WORK: work } : env }, signal);
    if (signal?.aborted && work) {
      // Studio's daemon can outlive the killed replay process.
      for (const name of fs.readdirSync(work, { throwIfNoEntry: false }) || []) {
        const site = path.join(work, name, 'site');
        if (fs.existsSync(site)) deleteSite(site);
      }
      fs.rmSync(work, { recursive: true, force: true });
    }
    signal?.throwIfAborted();
    return kept(parsed(run, known));
  };
  const baseline = baselineDir(root, triage.trunk, triage.bases['static-site-importer']);
  const baselineLabel = triage.baselineLabel || 'trunk';
  const recorded = path.join(baseline, '.recorded.json');
  fs.mkdirSync(path.dirname(baseline), { recursive: true });
  let unrecorded = null;
  const refreshBaseline = async (recordRun) => {
    if (fs.existsSync(recorded)) {
      const prior = JSON.parse(fs.readFileSync(recorded, 'utf8')).unmeasured || [];
      const retry = unbaselinedSites(root, baseline, sites, prior).filter((site) => {
        // A site added since the recording is in neither list.
        const reason = prior.find((u) => u.startsWith(`${site}: `));
        return known[site] && (!reason || SETUP_FAILURE.test(reason));
      });
      return rerecordStale({ root, baseline, recorded, sites, recordRun, triage, log, wordpress, retry });
    }
    const start = Date.now();
    const result = await recordRun('record', ['--blocks-engine', triage.transformer, '--baseline', baseline, ...(sites ? ['--sites', sites] : [])]);
    const unmeasured = corpusOutcome(result).unmeasured;
    // A recording that measured no site is retried by the next confirm.
    if (!fs.existsSync(baseline) || !fs.readdirSync(baseline).some((f) => f.endsWith('.json'))) { unrecorded = unmeasured; log(`corpus baseline not recorded: ${unmeasured.join('; ').slice(0, 500)}`); return; }
    // A run that died part-way reports no site: each one it left is listed by name.
    const reported = corpusOutcome({ sites: result.sites }).unmeasured;
    const unreported = unbaselinedSites(root, baseline, sites).filter((site) => !result.sites?.some((s) => s.site === site));
    fs.writeFileSync(recorded, JSON.stringify({ seconds: (Date.now() - start) / 1000, wordpress, unmeasured: [...reported, ...unreported.map((site) => `${site}: ${lossReason(result, site)}`)] }, null, 2));
  };
  let inventory;
  const loadBaseline = (signal) => withAsyncLock(`${baseline}.lock`, async () => {
    await refreshBaseline((mode, extra) => corpusRun(mode, extra, signal));
    // Take the inventory under the writer lock: the other cadence can share
    // this baseline when the release tag is at the PR check's trunk commit.
    const baselined = !fs.existsSync(recorded) ? [] : baselinedSites(baseline, sites);
    Object.assign(summary, { baseline, wordpress, sites: baselined, unbaselined: fs.existsSync(recorded) ? JSON.parse(fs.readFileSync(recorded, 'utf8')).unmeasured : unrecorded?.length ? unrecorded : [triage.baselineLabel ? `no site measured on ${baselineLabel}` : 'no site measured at trunk'] });
    return { baselined, unbaselined: baselined.length ? unbaselinedSites(root, baseline, sites, summary.unbaselined) : [] };
  }, { purpose: 'corpus_baseline', signal });
  const replay = (at, on, signal) => corpusRun('replay', ['--blocks-engine', at.transformer, '--baseline', baseline, '--sites', on.join(','), ...(at.importer ? ['--importer-source', at.importer] : [])], signal);
  // Recheck the baseline transformer once per site across heads, even when
  // concurrent heads ask for the same site. Use the importer sources an
  // importer head was merged onto (importerBase) when provided.
  const baseRechecked = new Map();
  const baseRecheck = async (importer, on, signal) => {
    const key = (site) => `${importer || ''}\n${site}`;
    const missing = on.filter((s) => !baseRechecked.has(key(s)));
    if (missing.length) {
      const again = replay({ transformer: triage.transformer, importer }, missing, signal).catch((error) => {
        for (const site of missing) baseRechecked.delete(key(site));
        if (!signal?.aborted) throw error;
        return null; // A live peer can retry a recheck owned by a stopped head.
      });
      for (const s of missing) baseRechecked.set(key(s), again);
    }
    const results = await Promise.all(on.map((site) => baseRechecked.get(key(site))));
    signal?.throwIfAborted();
    if (results.includes(null)) return baseRecheck(importer, on, signal);
    return corpusOutcome({ sites: on.flatMap((site, i) => (results[i].sites || []).filter((s) => s.site === site)) });
  };
  return async (heads, concurrency) => {
    if (!heads.length) return;
    const baselineRun = new AbortController();
    const stopBaseline = () => { if (heads.every((head) => head.signal?.aborted)) baselineRun.abort(); };
    const signals = heads.map((head) => head.signal).filter(Boolean);
    for (const signal of signals) signal.addEventListener('abort', stopBaseline);
    stopBaseline();
    try { inventory ??= await loadBaseline(signals.length ? baselineRun.signal : undefined); }
    catch (error) { if (baselineRun.signal.aborted) return; throw error; }
    finally { for (const signal of signals) signal.removeEventListener('abort', stopBaseline); }
    const replayed = new Map();
    await pooled(heads.map((head) => async () => {
      try { replayed.set(head, await replayHead(head)); }
      catch (error) {
        if (!head.signal) throw error;
        if (!head.signal.aborted) head.verdict.reasons.push(error.message);
      }
    }), Math.max(1, Number(concurrency) || 1));
    for (const head of heads) if (replayed.get(head)) summary.heads.push(replayed.get(head));
  };

  async function replayHead(head) {
    const { signal } = head, { baselined, unbaselined } = inventory;
    signal?.throwIfAborted();
    if (!baselined.length) { head.verdict.reasons.push(`the corpus has no measured baseline at ${path.basename(baseline)}`); return; }
    head.verdict.unbaselined = unbaselined;
    const start = Date.now();
    let result = await replay(head, baselined, signal);
    // The PHP build is known once an import ran on it: baselines counted with
    // another are recorded again, and only their sites replayed again.
    const recount = (result.sites || []).filter((s) => s.rebaseline?.php);
    if (recount.length) {
      await withAsyncLock(`${baseline}.lock`, () => rerecordStale({ root, baseline, recorded, sites, recordRun: (mode, extra) => corpusRun(mode, extra, signal), triage, log, wordpress, php: recount[0].rebaseline.php }), { purpose: 'corpus_baseline', signal });
      const on = recount.map((s) => s.site).filter((site) => fs.existsSync(path.join(baseline, `${site}.json`)));
      const again = on.length ? (await replay(head, on, signal)).sites || [] : [];
      result = { ...result, sites: result.sites.map((s) => again.find((a) => a.site === s.site) || s) };
    }
    const outcome = corpusOutcome(result);
    // A cell can fail one replay on a loaded machine; a regression stands only
    // when a second replay of its sites repeats it and the head's base stays put there.
    outcome.flaky = [];
    outcome.preexisting = [];
    if (outcome.regressed.length) {
      const sites = outcome.regressed.map((r) => r.site);
      const again = corpusOutcome(await replay(head, sites, signal));
      Object.assign(outcome, recheckRegressions(outcome.regressed, ...recheckedCells(again, await baseRecheck(head.importerBase, sites, signal))));
      outcome.unmeasured = [...outcome.unmeasured.filter((u) => !sites.some((site) => u.startsWith(`${site}: `))), ...again.unmeasured];
    }
    outcome.compiledSettings = await compareCaptureSettings(root, triage.transformer, head.transformer, signal);
    for (const row of outcome.compiledSettings) {
      if (row.unmeasured) {
        log(head.key, `corpus compile ${row.site}: ${row.unmeasured}`);
      } else if (row.cells.length) {
        outcome.regressed.push({ site: row.site, capture: row.capture, cells: row.cells.map((cell) => `compile_${cell}`) });
      }
    }
    const seconds = (Date.now() - start) / 1000;
    log(head.key, `corpus: ${outcome.regressed.length} regressed, ${outcome.flaky.length} flaky, ${outcome.preexisting.length} pre-existing on ${baselineLabel}, ${outcome.improved.length} improved, ${outcome.rebaseline.length} to rebaseline, ${outcome.unmeasured.length} unmeasured in ${seconds}s`);
    head.verdict.structure = outcome.structure;
    head.verdict.flaky = outcome.flaky;
    head.verdict.preexisting = outcome.preexisting;
    if (outcome.regressed.length) {
      // Use the replay's baseline identity: the files may have since been replaced.
      const captures = new Map(result.sites.map((s) => [s.site, s.capture]));
      const corpus = outcome.regressed.map((r) => {
        const capture = r.capture ?? captures.get(r.site);
        return capture ? { ...r, capture } : r;
      });
      head.verdict.failing.push({ corpus, baseline });
    } else if (outcome.rebaseline.length) head.verdict.reasons.push(`corpus baseline needs a rebaseline: ${outcome.rebaseline.map((r) => `${r.site} (measured on ${r.baseline}, now ${r.measured})`).join(', ')}`.slice(0, 500));
    else if (outcome.unmeasured.length) head.verdict.reasons.push(`corpus replay could not measure: ${outcome.unmeasured.join('; ').slice(0, 500)}`);
    else if (!result.sites?.length) head.verdict.reasons.push(NO_MEASURED_SITES);
    return { pr: head.key, seconds, ...outcome };
  }
}
