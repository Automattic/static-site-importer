#!/usr/bin/env node
// Trusted comparator. Only checkImport is loaded from the candidate.
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { isDeepStrictEqual, parseArgs } from 'node:util';
import { captureIdentity, replayCorpus } from '../corpus.mjs';
import { corpusSites } from '../corpus-sites.mjs';
import { baseEvaluations, cacheKey, fileDigest, readCached, treeDigest, writeCached } from '../evaluation-cache.mjs';
import { gh, linkCapture, mergedHead } from '../lib.mjs';
import { captureName } from '../capture-dir.mjs';
import { privateGateEnv } from '../gate-env.mjs';
import { logSourceObservations } from '../source-observations.mjs';
import { excess, occurrences, unmeasuredFindings } from '../progress.mjs';
import { STUDIO_WP, wordpressVersion } from '../studio.mjs';
import { WIDTHS } from '../visual.mjs';
import { isEntry } from '../entry.mjs';
import { TOOLS_LANE } from '../decide.mjs';
import { splitFlaky } from '../flake.mjs';
import { isToolsPath, TOOLS_PATHS, underPath as under } from '../tools-paths.mjs';

const importer = () => JSON.parse(fs.readFileSync(new URL('../repos.json', import.meta.url), 'utf8'))['static-site-importer'];
// The importer's candidate paths, as the corpus and confirm read them.
const importerPaths = () => importer().candidate.paths;
// Why a head is not a tools head, or null when it is: a tools head changes (or
// renames from) a tools path (repos.json `tools.paths`) and no candidate path.
// Other paths (docs, tests, the test manifest) do not reach the gate, which
// overlays only the tools paths.
export const toolsHeadRefusal = (files, candidatePaths, toolsPaths = TOOLS_PATHS) => {
  const paths = (files || []).flatMap(({ path: file, previous_filename }) => [file, previous_filename].filter(Boolean));
  if (paths.some((file) => candidatePaths.some((p) => under(file, p)))) return 'head changes importer paths';
  if (!paths.some((file) => isToolsPath(file, toolsPaths))) return `head changes no loop tools path (${toolsPaths.join(', ')})`;
  return null;
};
export const touchesToolsNotCandidate = (files, candidatePaths, toolsPaths = TOOLS_PATHS) => toolsHeadRefusal(files, candidatePaths, toolsPaths) === null;
const json = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const notApplicable = (result) => (result.coverage || []).filter((c) => c.status === 'not_applicable');
const structural = (entry) => entry.reason && typeof entry.reason === 'object' && !Array.isArray(entry.reason) && Object.values(entry.reason).length > 0 && Object.values(entry.reason).every((v) => typeof v === 'boolean' || Number.isFinite(v) || (typeof v === 'string' && v.trim()));
const measurement = (finding) => finding.measurement || finding.check;
const routeOf = (cell) => cell.source_route ?? cell.route;
const covers = (a, b) => (a.route == null || routeOf(a) === routeOf(b)) && (a.width == null || a.width === b.width);
const overlaps = (a, b) => (a.route == null || b.route == null || routeOf(a) === routeOf(b)) && (a.width == null || b.width == null || a.width === b.width);

// A measured target (a finding a design round rerouted to the tools because
// the check measures it wrongly) may be removed, have fewer occurrences or
// less excess, or receive the structural advisory reclassification below.
// Returns the corpus comparison, less that allowed change, and whether the
// target changed so. The site and corpus apply the same target rule.
export function measuredTargetDifferences(base, candidate, signature) {
  const { differences, newly_measured } = compareEvaluations(base, candidate);
  const was = base.findings.find((f) => f.signature === signature && f.measured !== false);
  if (!was) return { changed: false, differences, newly_measured };
  const now = candidate.findings.find((f) => f.signature === signature);
  const changed = !now || (now.measured !== false && (was.severity === now.severity
    ? occurrences(now) < occurrences(was) || (occurrences(now) === occurrences(was) && excess(now) < excess(was))
    : structuralAdvisoryTransition(was, now)));
  const allowed = `${was.check}: changed or removed measured finding ${signature}`;
  return { changed, differences: changed ? differences.filter((reason) => reason !== allowed) : differences, newly_measured };
}

// The site check for a measured target: the candidate's re-evaluation of the
// pass changes the target as measuredTargetDifferences allows and leaves every
// other finding and coverage entry as compareToolsCorpus reads them.
function measuredTargetOutcome(base, candidate, target) {
  const { signature, check } = target;
  const { changed, differences: collateral, newly_measured } = measuredTargetDifferences(base, candidate, signature);
  const reason = !changed ? 'measured target is unchanged' : collateral.length ? `measured target changed with other differences: ${collateral.join('; ')}` : null;
  const attempts = candidate.check_attempts?.[measurement(target)];
  return { pass: !reason, check, measured: true, ...(attempts ? { attempts } : {}), ...(reason ? { reason } : {}),
    ...(changed && collateral.length ? { differences: collateral } : {}), ...(newly_measured.length ? { newly_measured } : {}) };
}

export function toolsSiteOutcome(base, candidate, signature) {
  const found = base.findings.find((f) => f.signature === signature);
  if (!found) return { pass: false, reason: 'target is not a finding on the pass' };
  if (found.measured !== false) return measuredTargetOutcome(base, candidate, found);
  const target = found;
  const check = measurement(target);
  const coverage = (candidate.coverage || []).find((c) => c.check === check);
  const matches = (f) => measurement(f) === check && f.occurrences.some((o) => target.occurrences.some((t) => overlaps(t, o)));
  const measured = !unmeasuredFindings(candidate.findings).some(matches);
  const outcome = coverage?.status === 'not_applicable' ? structural(coverage)
    : coverage?.status === 'measured' || target.occurrences.every((t) => candidate.findings.some((f) => measurement(f) === check && f.measured !== false && f.occurrences.some((o) => covers(t, o))));
  const attempts = candidate.check_attempts?.[check];
  return { pass: Boolean(measured && outcome), check, coverage, ...(attempts ? { attempts } : {}), ...(!measured || !outcome ? { reason: 'target has no complete measurement' } : {}) };
}

// The check-scope (checks.mjs) an unmeasured target's verdict needs: its check
// on every cell where the pass could not measure that check. The check's
// coverage counts all of them, not only the target's own. Null when the
// verdict needs the whole evaluation: a measured target, whose other findings
// must stay the same. A cell the capture never sampled cannot be measured, and
// does not count towards coverage, so it is left out unless it is the target.
export function toolsSiteScope(pass, signature) {
  const target = pass.findings.find((f) => f.signature === signature);
  if (target?.measured !== false) return null;
  const check = measurement(target);
  const gaps = unmeasuredFindings(pass.findings).filter((f) => measurement(f) === check && (f === target || f.subject !== 'reference_sample'));
  const cells = new Map(gaps.flatMap((f) => f.occurrences.map(({ route, source_route, width }) => [`${source_route ?? route}@${width}`, { route, source_route, width }])));
  return [{ check, cells: [...cells.keys()].sort().map((key) => cells.get(key)) }];
}

// The site verdict for the gate's targets: one target's own outcome, or, for
// the unmeasured findings one Cook repairs together, every target's.
function siteVerdict(outcomes) {
  if (outcomes.length === 1) return outcomes[0].site;
  const failed = outcomes.filter(({ site }) => !site.pass);
  return { pass: !failed.length, targets: outcomes.map(({ signature, site }) => ({ signature, ...site })),
    ...(failed.length ? { reason: failed.map(({ signature, site }) => `${site.check ?? signature}: ${site.reason}`).join('; ') } : {}) };
}

// A finding's identity: what it measured and where, without its evidence or retry history.
// Evidence carries the measurement's raw output (pixel regions, tile counts),
// which differs between two evaluations of one materialization.
// Sort only the comparison copy, using every retained field as a sort key.
const occurrenceKey = (cell) => JSON.stringify(cell, (_, value) => value && typeof value === 'object' && !Array.isArray(value)
  ? Object.fromEntries(Object.keys(value).sort().map((key) => [key, value[key]])) : value);
const identity = ({ evidence, attempts, occurrences, ...finding }) => ({ ...finding, occurrences: (occurrences || [])
  .map(({ evidence: _, source_route, ...cell }) => ({ ...cell, route: source_route ?? cell.route }))
  .map((cell) => [occurrenceKey(cell), cell])
  .sort(([a], [b]) => a < b ? -1 : a > b ? 1 : 0)
  .map(([, cell]) => cell) });

// #4545: these three checks still report engine-wide structure on every pass.
// Accept the policy change in one direction only, without hiding a change in
// finding identity, measured cells, counts or threshold measurements. Other
// raw evidence (for example wrapper trial diagnostics) can vary between runs.
const structuralAdvisories = new Set(['block_nesting_deep', 'block_wrapper_heavy', 'editor_list_view']);
const cellMeasures = (finding) => (finding.occurrences || []).map(({ evidence, source_route, ...cell }) => occurrenceKey({
  ...cell, route: source_route ?? cell.route, count: evidence?.count ?? 1, measure: evidence?.measure,
})).sort();
const structuralAdvisoryTransition = (before, after) => before.severity === 'blocker' && after?.severity === 'advisory'
  && structuralAdvisories.has(before.check) && isDeepStrictEqual(identity({ ...before, severity: 'advisory' }), identity(after))
  && isDeepStrictEqual(cellMeasures(before), cellMeasures(after));

// The finding a difference names; reasons without one name their check.
const signatureOf = (reason) => reason.match(/finding ([0-9a-f]{12})/)?.[1] ?? reason.split(':')[0];

export function compareToolsCorpus(base, candidate) {
  return compareEvaluations(base, candidate).differences;
}

function compareEvaluations(base, candidate) {
  const known = new Set([...base.findings.map(measurement), ...(base.coverage || []).map((c) => c.check)]);
  const newly_measured = [];
  const gaps = unmeasuredFindings(base.findings);
  const gapAt = (check, cell = {}) => gaps.some((f) => measurement(f) === check && f.occurrences.some((o) => covers(o, cell)));
  const gapFor = (f) => f.occurrences.length && f.occurrences.every((o) => gapAt(measurement(f), o));
  const before = new Map(base.findings.filter((f) => f.measured !== false).map((f) => [f.signature, f]));
  const after = new Map(candidate.findings.filter((f) => f.measured !== false).map((f) => [f.signature, f]));
  const measured = new Set([...before.values()].flatMap((f) => [f.check, measurement(f)]));
  for (const c of base.coverage || []) if (c.status === 'measured') measured.add(c.check);
  const reasons = [];
  for (const [signature, finding] of before) {
    const next = after.get(signature);
    if (!next || (!isDeepStrictEqual(identity(finding), identity(next)) && !structuralAdvisoryTransition(finding, next))) {
      reasons.push(`${finding.check}: changed or removed measured finding ${signature}`);
    }
  }
  for (const [signature, finding] of after) {
    if (before.has(signature)) continue;
    if (!known.has(measurement(finding))) newly_measured.push(finding);
    else if (!gapFor(finding)) reasons.push(`${finding.check}: new finding ${signature} without a base measurement gap`);
  }
  for (const finding of unmeasuredFindings(candidate.findings)) if (!gapFor(finding)) reasons.push(`${finding.check}: new measurement gap`);
  for (const entry of base.coverage || []) {
    if (entry.status === 'measured' && !(candidate.coverage || []).some((c) => c.check === entry.check && c.status === 'measured')) reasons.push(`${entry.check}: lost measured coverage`);
  }
  // A structural reason earns not_applicable where the base had a gap, the
  // same entry, or the same check with a legacy (non-structural) reason.
  const earnedOnBase = (entry) => notApplicable(base).some((c) => isDeepStrictEqual(c, entry) || (c.check === entry.check && !structural(c)));
  for (const entry of notApplicable(candidate)) {
    if (!structural(entry) || measured.has(entry.check) || (!gapAt(entry.check) && !earnedOnBase(entry))) reasons.push(`${entry.check}: unearned not_applicable`);
  }
  return { differences: [...new Set(reasons)], newly_measured };
}

// Splits a site's differences between its two base and two candidate
// evaluations. A difference counts only when it holds for both candidate runs
// against both base runs. One that every self-comparison on both sides reports
// (each side against its own second run) is constant on trunk and on the head:
// pre-existing on trunk, not flicker. One that some pairing or some
// self-comparison reports, but not all of them, flips between runs: flaky.
// Neither fails a head. The rule is corpus-pr's (splitFlaky, flake.mjs).
export function classifyToolsDifferences(differences, { before, again, after, afterAgain }) {
  const pairs = [[again, after], [before, afterAgain], [again, afterAgain]].map(([b, c]) => new Set(compareToolsCorpus(b, c)));
  const selves = [[before, again], [again, before], [after, afterAgain], [afterAgain, after]].map(([a, b]) => new Set(compareToolsCorpus(a, b).map(signatureOf)));
  const constant = (r) => selves.every((self) => self.has(signatureOf(r)));
  const { regressed, flaky, preexisting } = splitFlaky(differences, {
    repeated: (r) => constant(r) || pairs.every((held) => held.has(r)),
    onBase: constant,
    flipping: (r) => selves.some((self) => self.has(signatureOf(r))),
  });
  return { differences: regressed, flaky, preexisting };
}

// The site check's second sample. A measured target that changed alongside
// other differences is re-evaluated once on each side: the base tools on the
// pass (`again`) and the candidate tools (`afterAgain`). The other differences
// go through classifyToolsDifferences against the pass's findings (`before`):
// one that flips between runs, or that the base shows too, does not fail the
// site; one the candidate repeats while the base stays steady still does.
export function recheckToolsSite(site, samples) {
  if (site.pass || !site.differences?.length) return site;
  const { differences, flaky, preexisting } = classifyToolsDifferences(site.differences, samples);
  const { reason: _, differences: __, ...rest } = site;
  const notes = { ...(flaky.length ? { flaky } : {}), ...(preexisting.length ? { preexisting } : {}) };
  if (!differences.length) return { ...rest, pass: true, ...notes };
  return { ...rest, pass: false, reason: `measured target changed with other differences: ${differences.join('; ')}`, differences, ...notes };
}

// Overlay only the candidate's tools paths (repos.json `tools.paths`), so an
// importer change cannot enter this gate; every other directory the tools
// reach (dependencies, the repository's tools/) comes from the trusted tree.
export function overlay(base, candidate, out, toolsPaths = TOOLS_PATHS) {
  fs.mkdirSync(out, { recursive: true });
  for (const dir of toolsPaths) {
    if (!fs.existsSync(path.join(candidate, dir))) continue;
    fs.mkdirSync(path.dirname(path.join(out, dir)), { recursive: true });
    fs.cpSync(path.join(candidate, dir), path.join(out, dir), { recursive: true });
  }
  for (const dir of ['lib', 'node_modules', 'tools']) if (!isToolsPath(dir, toolsPaths)) fs.symlinkSync(path.join(base, dir), path.join(out, dir));
  return out;
}

const EVALUATION_SECONDS = 60 * 60;
// Runs in the evaluation's own process, holding the pass's lock: a gate that
// waited for another gate's evaluation of the same tools reads that result.
const EVALUATE = `const fs = await import('node:fs');
const { readCached, writeCached } = await import(${JSON.stringify(new URL('../evaluation-cache.mjs', import.meta.url).href)});
const [module, inputs, clientEntry, saved, serve] = process.argv.slice(1);
const args = JSON.parse(inputs), findings = args.out + '/findings.json';
const cached = saved && readCached(saved);
if (Array.isArray(cached?.findings)) { fs.mkdirSync(args.out, { recursive: true }); fs.copyFileSync(saved, findings); }
else {
  if (args.inherit) args.inherit = JSON.parse(fs.readFileSync(args.inherit, 'utf8'));
  const { checkImport } = await import(module);
  await checkImport(args, { clientEntry: clientEntry || undefined, serve: serve || true });
  if (saved) {
    const result = JSON.parse(fs.readFileSync(findings, 'utf8'));
    if (!Array.isArray(result?.findings)) throw new Error('checkImport did not return findings');
    writeCached(saved, result);
  }
}`;

// `lock` serializes evaluations of one live site; `saved` is where this exact
// evaluation is shared (only trusted, unchanged tools may write one).
// `inputs.inherit` names a findings file: a pass does not fit in an argument.
// `serve` is checkImport's.
export function evaluate(repo, inputs, env, { lock, clientEntry, saved, serve, seconds = EVALUATION_SECONDS } = {}) {
  const findings = path.join(inputs.out, 'findings.json');
  fs.rmSync(findings, { force: true });
  // A published evaluation is already whole. Only a miss needs to queue,
  // and EVALUATE checks again after taking the site's lock.
  const cached = saved && readCached(saved);
  if (Array.isArray(cached?.findings)) {
    fs.mkdirSync(inputs.out, { recursive: true });
    fs.copyFileSync(saved, findings);
    return cached;
  }
  const module = pathToFileURL(path.join(repo, TOOLS_LANE.path, 'checks.mjs')).href;
  // A separate process also keeps WordPress/Studio environment private per replay.
  const argv = ['--input-type=module', '-e', EVALUATE, module, JSON.stringify(inputs), clientEntry || '', saved || '', serve || ''];
  // Editor and authoring checks temporarily write to WordPress. Parallel Cooks
  // and confirms on one pass must not run those probes at the same time. The
  // time limit starts once the lock is held: a gate that queued behind other
  // evaluations for an hour has not failed, and an error here reads as a failing
  // repro on the Cook base. --foreground keeps it in the gate's process group,
  // so cancelling the gate ends it and frees the lock.
  const command = lock ? ['flock', '--no-fork', lock, 'timeout', '--foreground', '--kill-after=30', String(seconds), process.execPath, ...argv] : [process.execPath, ...argv];
  const run = spawnSync(command[0], command.slice(1), { env, encoding: 'utf8', ...(lock ? {} : { timeout: seconds * 1000 }), maxBuffer: 64 << 20 });
  if (lock && [124, 137].includes(run.status)) throw new Error(`evaluation exceeded ${seconds} seconds`);
  if (run.status !== 0) throw new Error(run.error?.message || String(run.stderr || run.stdout).trim().slice(-1500));
  if (!inputs['private-corpus-site']) logSourceObservations(run.stderr);
  const result = json(findings);
  if (!Array.isArray(result.findings)) throw new Error('checkImport did not return findings');
  return result;
}

// Measure the pass's own site: the import it already made and evaluated. Real
// measurements (including accept.mjs on trunk) take turns on the one lock
// beside that site.
export const evaluatePass = (repo, pass, inputs, env, options = {}) => evaluate(repo, { 'wp-url': pass.wp_url, ...inputs, site: pass.site }, env,
  { ...options, lock: path.join(path.dirname(fs.realpathSync(pass.site)), '.tools-evaluation.lock') });

// The captures the corpus holds now, and the routes compared of a site that
// has chosen ones: either changes what a verdict proved.
const corpusCaptures = (corpus) => {
  const known = corpusSites(corpus);
  return Object.keys(known).sort().flatMap((site) => {
    const capture = path.join(corpus, site, 'capture');
    return fs.existsSync(path.join(capture, 'capture-receipt.json')) ? [[site, captureIdentity(capture, known[site].routes)]] : [];
  });
};

// Compare both evaluations of each single materialization before deleting it.
// Use the same output path on both runs: it is part of some check evidence.
// The base tree's first evaluation of a corpus site is shared by gates with
// the same base tools, transformer, importer release and capture, as each one
// imports the same frozen capture the same way (evaluation-cache.mjs). A
// passing verdict on a pass (`findings`) is kept beside its evaluation, and a
// later gate with the same tools files and inputs returns it (`reused`):
// confirm does not repeat what the Cook's gate just proved.
// unchanged: the candidate is the Cook base itself (Homeboy's repro run before
// dispatch). It uses the pass's findings for a measured target when the tools
// match the pin; otherwise its evaluation is shared by the pass's Cooks. It
// skips the corpus.
// An unmeasured target's site evaluation is scoped (toolsSiteScope), with the
// pass's evidence for the rest of the site; the scope is in both cache keys.
// `signature` can list several unmeasured targets (findings that share a Cook):
// one evaluation and one corpus replay check them, every one must pass, and the
// passing verdict is kept per target, so confirm reuses it for each finding.
export async function toolsGate({ base, candidate, corpus, sites, transformer, zip, findings, signature, targets = [], capture, wpCli = STUDIO_WP, wpUrl, out, unchanged = false, replayOut, replay = replayCorpus }) {
  if (!corpus || !transformer || !base || !candidate) throw new Error('tools gate needs --base, --candidate, --corpus and --blocks-engine');
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'import-loop-tools-'));
  try {
    const pinned = path.resolve(base);
    const tree = overlay(pinned, path.resolve(candidate), path.join(scratch, 'candidate'));
    const baseTools = treeDigest(pinned, TOOLS_PATHS), candidateTools = treeDigest(tree, TOOLS_PATHS);
    const imports = { baseTools, transformer: treeDigest(path.resolve(transformer)), zip: fileDigest(zip), wordpress: wordpressVersion() };
    const saved = findings && path.join(path.dirname(path.resolve(findings)), 'tools-gate');
    const pass = findings && json(findings), signatures = findings ? [signature].flat().filter(Boolean) : [];
    if (findings && (!signatures.length || !capture)) throw new Error('the site gate needs --signature and --capture');
    const own = signatures.map((target) => {
      const scope = toolsSiteScope(pass, target);
      return { signature: target, scope, verdictFile: path.join(saved, `verdict-${cacheKey([imports, candidateTools, target, scope, sites || null, fileDigest(findings), corpusCaptures(corpus)])}.json`) };
    });
    if (own.length > 1 && own.some((target) => !target.scope)) throw new Error('only unmeasured findings can share a tools gate');
    const scope = own.length && own[0].scope ? [...new Map(own.flatMap((target) => target.scope).map((entry) => [JSON.stringify(entry), entry])).values()] : null;
    const proved = unchanged ? [] : own.map((target) => ({ signature: target.signature, ...readCached(target.verdictFile) }));
    if (proved.length && proved.every((verdict) => verdict.pass)) {
      const { signature: _, ...verdict } = proved[0];
      return { ...verdict, site: siteVerdict(proved), reused: true };
    }
    let site;
    const inputs = ({ capture, site, url, sourceUrl, dir, wp = wpCli }) => {
      const source = path.join(dir, 'source');
      linkCapture(path.resolve(capture), path.join(source, captureName(sourceUrl)));
      return { url: sourceUrl, 'wp-url': url, site, source, out: path.join(dir, 'checks'), 'wp-cli': wp };
    };
    if (findings) {
      const target = unchanged && candidateTools === baseTools && pass.findings.find((f) => f.signature === signatures[0]);
      if (target && target.measured !== false) {
        const site = measuredTargetOutcome(pass, pass, target);
        return { pass: site.pass, site, corpus: [] };
      }
      const args = inputs({ capture, site: pass.site, url: wpUrl || pass.wp_url, sourceUrl: pass.url, dir: path.resolve(out || path.join(scratch, 'site')) });
      const env = privateGateEnv(scratch);
      // An unchanged Cook can start from newer tools than the pinned base.
      // Key both base runs by the tools they actually measure.
      const passDigest = fileDigest(findings);
      const baseSample = (tools, scope) => ({ saved: path.join(saved, `evaluation-${cacheKey([baseTools, tools, scope, passDigest])}.json`) });
      // checkImport retries a thrown target probe under the same lock before
      // reporting its final measurement. Do not rerun the whole evaluation.
      const after = evaluatePass(tree, pass, scope ? { ...args, 'check-scope': scope, inherit: path.resolve(findings) } : args, env, unchanged ? baseSample(candidateTools, scope) : {});
      for (const target of own) target.site = toolsSiteOutcome(pass, after, target.signature);
      site = siteVerdict(own);
      // A finding near its threshold can appear in only some evaluations.
      // Take a second sample of each side before other differences fail the site.
      if (!site.pass && site.differences?.length) {
        const again = evaluatePass(pinned, pass, args, env, baseSample(baseTools, null));
        const afterAgain = evaluatePass(tree, pass, args, env);
        site = recheckToolsSite(site, { before: pass, again, after, afterAgain });
      }
      if (!site.pass || unchanged) return { pass: site.pass, site, corpus: [] };
    }
    // A measured target's allowed change holds on every corpus site, as on the
    // pass; any other difference, or the target growing, still counts. Without
    // `findings` (corpus-pr.mjs), `targets` are the corpus targets: the tools pull
    // request's linked issue's (toolsTargetSignatures), each applied wherever the
    // base measures it. Without either, the corpus compares as is.
    const allowed = findings ? (site.measured ? signatures : []) : targets;
    const replayed = await replay('tools', { corpus, sites, 'blocks-engine': transformer, 'ssi-zip': zip, jobs: '1', ...(replayOut ? { out: replayOut, 'keep-failures': true } : {}) }, ({ site: name, capture, wp, url, sourceUrl, routes, dir, env, clientEntry }) => {
      const args = { ...inputs({ capture, site: wp, url, sourceUrl, dir, wp: STUDIO_WP }),
        ...(routes ? { 'private-corpus-site': true, 'check-scope': [{ cells: routes.flatMap((route) => WIDTHS.map((width) => ({ route, width }))) }] } : {}) };
      const shared = baseEvaluations(corpus, cacheKey([imports, captureIdentity(capture, routes)]));
      const file = path.join(shared, `${name}.1.json`);
      let before = readCached(file);
      if (!before) {
        before = evaluate(pinned, args, env, { clientEntry });
        writeCached(file, before);
      }
      const after = evaluate(tree, args, env, { clientEntry });
      const comparison = compareEvaluations(before, after);
      const differences = allowed.reduce((left, target) => {
        const kept = measuredTargetDifferences(before, after, target).differences;
        return left.filter((reason) => kept.includes(reason));
      }, comparison.differences);
      const newly_measured = comparison.newly_measured;
      if (!differences.length) return { differences, flaky: [], preexisting: [], newly_measured };
      // A finding near its threshold can appear in one evaluation and not the next.
      // Evaluate each side again: a difference counts only when it holds for
      // both candidate runs against both base runs (classifyToolsDifferences).
      // The cached base may have measured a different import; retry on this one.
      const again = evaluate(pinned, args, env, { clientEntry });
      const afterAgain = evaluate(tree, args, env, { clientEntry });
      return { ...classifyToolsDifferences(differences, { before, again, after, afterAgain }), newly_measured };
    });
    const results = replayed.sites.map(({ site, unmeasured, evaluation }) => ({ site, errors: unmeasured, differences: evaluation?.differences || [],
      flaky: evaluation?.flaky || [], preexisting: evaluation?.preexisting || [], newly_measured: evaluation?.newly_measured || [] }));
    const verdict = { pass: results.length > 0 && results.every((r) => !r.errors.length && !r.differences.length), site, corpus: results };
    if (verdict.pass) for (const target of own) writeCached(target.verdictFile, { ...verdict, site: own.length > 1 ? target.site : site });
    return { ...verdict, kept_path: replayed.kept_path };
  } finally { fs.rmSync(scratch, { recursive: true, force: true }); }
}

// A tools Cook needs access to the live pass and its corpus, so it runs locally.
// Do not fall back to a different import or a remote runner with missing inputs.
// The scope is the candidate's own changes, measured from the commit the Cook
// worktree started from, plus untracked files. The pass's pinned tools commit
// is usually older: importer commits that merged upstream after the pin are
// already in the Cook base and are not the candidate's. The Cook base is the
// newest of HEAD's merge-bases with the pin and with the upstream branch
// (`@{upstream}`, `origin/HEAD`, `origin/main`): a Cook branches from the
// up-to-date upstream, so that merge-base is where it started, and the pin
// keeps the check working where no upstream ref exists. The measurement still
// compares against the pinned tools (`toolsGate` with `base`).
export function cookBase(repo, base) {
  const git = (...args) => spawnSync('git', ['-C', repo, ...args], { encoding: 'utf8' });
  const pinned = execFileSync('git', ['-C', base, 'rev-parse', 'HEAD'], { encoding: 'utf8' }).trim();
  const refs = [pinned, '@{upstream}', 'origin/HEAD', 'origin/main'];
  const forks = [...new Set(refs.map((ref) => git('merge-base', 'HEAD', ref)).filter((r) => r.status === 0).map((r) => r.stdout.trim()).filter(Boolean))];
  if (!forks.length) throw new Error(`tools worktree shares no history with the pinned tools ${pinned}`);
  return forks.find((fork) => forks.every((other) => other === fork || git('merge-base', '--is-ancestor', other, fork).status === 0)) || forks[0];
}

// Returns the candidate's changed files: none when it is the Cook base itself.
export function verifyToolsScope(repo, base) {
  const fork = cookBase(repo, base);
  const modified = execFileSync('git', ['-C', repo, 'diff', '--no-renames', '--name-only', '-z', fork], { encoding: 'utf8' });
  const added = execFileSync('git', ['-C', repo, 'ls-files', '--others', '--exclude-standard', '-z'], { encoding: 'utf8' });
  const files = `${modified}${added}`.split('\0').filter(Boolean);
  const outside = files.filter((file) => !isToolsPath(file));
  if (outside.length) throw new Error(`tools worktree changes paths outside the loop tools (${TOOLS_PATHS.join(', ')}): ${outside.join(', ')}`);
  return files;
}

export async function toolsHead(item, pr, at) {
  try {
    const files = JSON.parse(gh('api', '--paginate', '--slurp', `repos/${pr.github}/pulls/${pr.number}/files?per_page=100`)).flat();
    const refusal = toolsHeadRefusal(files.map(({ filename, previous_filename }) => ({ path: filename, previous_filename })), importerPaths());
    if (refusal) return { pass: false, reason: refusal };
    const base = execFileSync('git', ['-C', at.base, 'rev-parse', 'HEAD'], { encoding: 'utf8' }).trim();
    const candidate = mergedHead(item, pr, { ...at, base, candidate: { paths: TOOLS_PATHS } });
    if (!fs.existsSync(candidate)) return { pass: false, reason: 'head conflicts with the pinned tools' };
    return await toolsGate({ ...at, candidate, signature: item.signature });
  } catch (error) { return { pass: false, error: error.message }; }
}

// The Cook gate for a tools finding and the findings that share its Cook
// (`item.shared`). Cook publishes its gate command for
// review, so machine-local values travel as gate environment (`gate_env`,
// Homeboy `--gate-env`) and the command names only the variables.
export function toolsGateCommand(item, at, studio) {
  const options = { base: at.base, corpus: at.corpus, sites: at.sites, 'blocks-engine': at.transformer, 'ssi-zip': at.zip, findings: at.findings, capture: at.capture, 'wp-cli': at.wpCli };
  // The gate's sites run the pass's WordPress version (studio.sh).
  const env = { IMPORT_LOOP_STUDIO: studio, IMPORT_LOOP_WP_VERSION: wordpressVersion(), IMPORT_LOOP_TOOLS_GATE: fileURLToPath(import.meta.url) };
  // The contracts CI runs that the repository's verify does not (repos.json
  // `contracts`), from the trusted tools, on the candidate's root, as the
  // importer lane's acceptance gate runs them.
  const contracts = importer().contracts;
  if (contracts) env.IMPORT_LOOP_TOOLS_CONTRACTS = fileURLToPath(new URL(`../${contracts}`, import.meta.url));
  const args = Object.entries(options).filter(([, value]) => value).map(([key, value]) => {
    const name = `IMPORT_LOOP_TOOLS_${key.replace(/-/g, '_').toUpperCase()}`;
    env[name] = value;
    return `--${key} "$${name}"`;
  });
  const command = ['node "$IMPORT_LOOP_TOOLS_GATE" --candidate . --worktree-only', ...args, ...[item, ...(item.shared || [])].map(({ signature }) => `--signature ${signature}`)].join(' ');
  return {
    repro: `${contracts ? 'bash "$IMPORT_LOOP_TOOLS_CONTRACTS" || exit 1; ' : ''}${command} & gate=$!; (while kill -0 "$gate" 2>/dev/null; do sleep 60; echo "import-loop tools gate running"; done) & heartbeat=$!; wait "$gate"; status=$?; kill "$heartbeat" 2>/dev/null || true; exit "$status"`,
    gate_env: Object.entries(env).map(([name, value]) => `${name}=${value}`),
  };
}

if (isEntry(import.meta.url)) {
  try {
    const { values: a } = parseArgs({ options: { ...Object.fromEntries(['base', 'candidate', 'corpus', 'sites', 'blocks-engine', 'ssi-zip', 'findings', 'capture', 'wp-cli', 'wp-url', 'out'].map((key) => [key, { type: 'string' }])), signature: { type: 'string', multiple: true }, 'worktree-only': { type: 'boolean' } } });
    const unchanged = Boolean(a['worktree-only']) && !verifyToolsScope(a.candidate, a.base).length;
    const verdict = await toolsGate({ ...a, unchanged, transformer: a['blocks-engine'], zip: a['ssi-zip'], wpCli: a['wp-cli'], wpUrl: a['wp-url'] });
    console.log(JSON.stringify(verdict));
    process.exitCode = verdict.pass ? 0 : 1;
  } catch (error) {
    console.log(JSON.stringify({ pass: false, error: error.message }));
    process.exitCode = 2;
  }
}
