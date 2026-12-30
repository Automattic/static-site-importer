#!/usr/bin/env node
// Compare a disposable candidate with the pass's evaluation. For a client,
// confirm on the release's re-export, not the original import.
import fs from 'node:fs';
import { execFileSync, spawnSync } from 'node:child_process';
import os from 'node:os';
import path from 'node:path';
import { args, linkCapture, predicateExit, printedVerdict, reproEnv, treeAt } from '../lib.mjs';
import { captureName } from '../capture-dir.mjs';
import { privateGateEnv } from '../gate-env.mjs';
import { compareScope, routeOf } from '../changed-routes.mjs';
import { checkImport, WIDTHS } from '../checks.mjs';
import { measurementOf } from '../progress.mjs';
import { acceptanceConfirmation, acceptanceVerdict, ownFindingScope, refusalIsFinal, regressionLines, stoppedVerdict, trunkConfirmation, unmeasuredLines } from '../acceptance.mjs';
import { deleteSite, siteErrorLogs, wordpressVersion } from '../studio.mjs';
import { acceptanceVerdictFile, readCached, writeCached } from '../evaluation-cache.mjs';
import { wordpressRunner } from '../wordpress.mjs';
import { evaluatePass } from './tools.mjs';
import { clientRegressionRepro } from './client-regression-repro.mjs';

// `--cache-only` answers from a saved refusal, before the candidate has a site.
const required = ['base-findings', 'url', 'signature', ...(args['cache-only'] ? [] : ['candidate-url', 'candidate-site', 'capture', 'wp-cli', 'out'])];
for (const key of required) if (!args[key]) throw new Error(`accept_argument_missing: ${key}`);
const source = args['cache-only'] ? null : path.join(args.out, 'source');
if (source) linkCapture(args.capture, path.join(source, captureName(args.url)));
const before = JSON.parse(fs.readFileSync(args['base-findings'], 'utf8'));
const finding = before.findings.find(({ signature }) => signature === args.signature);
const cells = args.cells ? JSON.parse(args.cells) : (finding?.occurrences || []).map(({ route, source_route, width }) => ({ route, source_route, width }));
const savedVerdict = acceptanceVerdictFile({
  store: process.env.IMPORT_LOOP_ACCEPTANCE_FINDINGS, findings: args['base-findings'],
  head: args['candidate-tree'], candidate: args['candidate-spec'] && JSON.parse(args['candidate-spec']), base: args['base-pin'],
  tools: new URL('../../..', import.meta.url).pathname, capture: args['base-capture'] || args.capture,
  zip: process.env.SSI_ZIP, transformer: args['prepare-base-transformer'], plugins: process.env.IMPORT_LOOP_BASE_PLUGINS,
  wordpress: wordpressVersion(), url: args.url, signature: args.signature, cells, repro: args.repro,
});
const cached = savedVerdict && readCached(savedVerdict);
if (cached?.status === 1 && typeof cached.stdout === 'string' && cached.stdout.split('\n').includes('homeboy-gate-verdict final')
  && printedVerdict(cached.stdout)?.own_shared_clear) {
  await new Promise((resolve) => process.stdout.write(cached.stdout, resolve));
  process.exit(1);
}
if (args['cache-only']) process.exit(3);
const common = { url: args.url, source, 'wp-cli': args['wp-cli'] };
const phases = [];
function phase(line) {
  phases.push(line);
  console.log(line);
  // Cook buffers stdout; when it provides fd 3 the phase is live.
  if (process.env.IMPORT_LOOP_STREAM_PHASES === '1') {
    try { fs.writeSync(3, `${line}\n`); } catch (error) { if (error.code !== 'EBADF') throw error; }
  }
}
// There is no verdict for triage on transport failures. Homeboy reads
// "gate transport failed" as an environment failure.
function transportFailure(reason, side, detail) {
  phase(`import-loop-gate phase=acceptance_stopped reason=${reason} side=${side}`);
  return new Error(`gate transport failed: ${detail}`);
}
process.on('uncaughtException', (error) => {
  process.exitCode = 1;
  if (!/^site_not_serving: /.test(error?.message)) { console.error(error); return; }
  const side = error.message.includes(args['candidate-url']) ? 'candidate' : 'trunk';
  console.error(transportFailure('site_not_serving', side, error.message).toString());
});
const client = Boolean(process.env.IMPORT_LOOP_CLIENT_PACKAGE);
const fullClientScope = [{ cells: [{ route: null, width: null }] }];
const otherHost = before.host !== os.hostname();
const baseSite = client ? null : args['base-site'];
const baseSource = path.join(args.out, 'base-source');
if (!client) linkCapture(args['base-capture'] || args.capture, path.join(baseSource, captureName(args.url)));
const baseInputs = (out, scope) => ({ ...common, source: baseSource, 'client-package': null, out: path.join(args.out, out), 'check-scope': scope });
// Both sides must answer (whileServed). Trunk answering 5xx cannot be compared
// with; a candidate answering 5xx is measured, and refused, as its own failure.
const measureBase = async (out, scope, site = baseSite, url = args['base-url'], source = baseSource, reuseVisual) => (await checkImport({ ...baseInputs(out, scope), source, site, 'wp-url': url, 'reuse-visual': reuseVisual }, { serve: 'required' })).measuredResult;
const checkCandidate = (out, extra) => checkImport({ ...common, site: args['candidate-site'], 'wp-url': args['candidate-url'], out: path.join(args.out, out), ...extra }, { serve: 'answering' });
// Measures the candidate, selecting the scope once the import's digests are read.
let decision, checks;
const measureCandidate = (out, select) => checkCandidate(out, { inherit: before,
  'check-scope': async ({ digests, routes, derivedRoutes, templateReport, routeForUrl, captureDigest, render }) => {
    const widths = before.widths ?? WIDTHS;
    const captureChanged = Boolean(before.capture_digest && before.capture_digest !== captureDigest);
    const compare = (rendered) => compareScope(before, digests, routes, templateReport, cells, widths, routeForUrl, client, derivedRoutes, rendered, captureChanged);
    decision = compare(null);
    if (client && out === 'after') {
      const full = [...new Set([...routes, ...(before.routes ?? [])])].flatMap((route) => widths.map((width) => ({ route, width })));
      const derived = (derivedRoutes ?? []).map((route) => ({ route, width: null }));
      decision = { ...decision, cells: [...full, ...derived, ...cells.filter((cell) => routeOf(cell) == null)], visual_cells: full, sampled_routes: [], inherited_routes: [] };
    }
    if (out === 'after' && before.rendered_digests && !client && !captureChanged && decision.reason !== 'base_digests_missing') {
      const selected = decision.reason === 'site_inputs_changed' ? routes : decision.changed_routes;
      decision = compare(await render(selected, widths));
    }
    return [select(decision)];
  },
});
// `sides`: what was measured, for the log's account of what could not be and of
// what got worse; `pair`: the confirmation's flags and retries, when it ran.
function finish(result, sides, pair = null) {
  const serverLogs = siteErrorLogs(args['candidate-site']);
  if (serverLogs.length) fs.writeFileSync(path.join(args.out, 'server-errors.log'), serverLogs.flatMap((log) => fs.readFileSync(log, 'utf8').split('\n')).filter((line) => /\[5\d\d\]|PHP (Fatal|Parse|Warning)/.test(line)).join('\n'));
  fs.writeFileSync(path.join(args.out, 'acceptance.json'), JSON.stringify(result, null, 2));
  const lines = [...unmeasuredLines(sides, result, finding && measurementOf(finding)), ...regressionLines(sides, result, pair)];
  // Homeboy records a failure with this whole line at once instead of running the gate again.
  const final = refusalIsFinal(result, pair);
  if (final) lines.push('homeboy-gate-verdict final');
  const count = (f) => `${f.signature}:${f.after}`;
  lines.push(JSON.stringify({ pass: result.pass, skipped: result.skipped, own: result.own, own_proved: result.own_proved, own_reason: result.own_reason, own_shared_clear: result.own_shared_clear, own_proof: result.own_proof, client_regression: result.client_regression, client_lost_pages: result.client_lost_pages, own_repro: result.own_repro, own_unmeasured: result.own_unmeasured, own_view_gone: result.own_view_gone, unmeasured_on_base: result.unmeasured_on_base, own_site: result.own_site, blockers_regressed: result.blockers.regressed.map(count), warnings: result.warnings, visual_regressions: result.visual_regressions, visual_dropped: result.visual_dropped.map((v) => `${v.route}@${v.width}:${v.profile}:${v.state}`), unconfirmed: { blockers: result.unconfirmed.blockers.map(count), visual: result.unconfirmed.visual }, visual_unmeasured: result.visual_unmeasured, confirmation_unmeasured: result.confirmation_unmeasured.length, noise: result.noise.length, measured_cells: result.acceptance_scope.measured_cells }));
  const stdout = `${lines.join('\n')}\n`;
  process.stdout.write(stdout);
  process.exitCode = result.pass ? 0 : 1;
  if (savedVerdict && (result.pass || final) && (!result.own_repro || [result.own_repro.before, result.own_repro.after].every((exit) => exit === 0 || exit === 1))) {
    try { writeCached(savedVerdict, { status: process.exitCode, stdout: [...phases, stdout].join('\n') }); } catch { /* the verdict is optional */ }
  }
}
async function stop(result, sides = []) {
  const { reason, checks: skipped, cells: unmeasured } = result.skipped;
  phase(`import-loop-gate phase=acceptance_stopped reason=${reason} skipped=${skipped.join(',')}${unmeasured == null ? '' : ` skipped_cells=${unmeasured}`}`);
  finish(result, sides);
  await new Promise((resolve) => process.stdout.write('', resolve));
  process.exit();
}

// A client tries the re-export proof first, then the source test if needed.
// Other candidates prove their fix before the full measurement, with a reduced
// page or with the finding's own check on its own cells.
let repro = null;
let triedClientTest = false;
async function tryClientTest() {
  if (triedClientTest || !finding || finding.measured === false) return;
  triedClientTest = true;
  const tree = args['candidate-tree'];
  const tests = args['client-tests'];
  if (!tree || !tests || !fs.existsSync(tests) || !fs.statSync(tests).size || !args['client-repo'] || !args['base-pin']) {
    phase('import-loop-gate phase=acceptance_own_finding proof=client_regression_test skipped=no_changed_test');
    return;
  }
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'client-regression-'));
  try {
    const base = treeAt(args['base-pin'], path.join(scratch, 'base'), { clone: args['client-repo'], paths: ['.'] });
    const result = await clientRegressionRepro(base, tree, tests, scratch);
    if (result?.failure) {
      const { side, step, problem } = result.failure;
      throw transportFailure('client_regression_test', side, `client_regression_test: ${side} ${step} ${problem}`);
    }
    repro = result;
    phase(`import-loop-gate phase=acceptance_own_finding proof=client_regression_test before=${repro?.before ?? null} after=${repro?.after ?? null}`);
  } finally {
    fs.rmSync(scratch, { recursive: true, force: true });
  }
}
if (!client && args.repro) {
  const saved = JSON.parse(fs.readFileSync(args.repro, 'utf8'));
  const { check } = saved;
  if (!/^[a-z0-9_]+$/.test(check)) throw new Error('accept_invalid_predicate');
  const predicate = new URL(`../predicates/${check}.mjs`, import.meta.url).pathname;
  const document = path.join(path.dirname(args.repro), 'source.html');
  const env = reproEnv(saved, args['candidate-site'], args.capture);
  const wp = wordpressRunner(args['candidate-site'], args['wp-cli']);
  // Keep SSI out of the measured import, which is read after this. Form
  // predicates need its materializer loaded, so install it just for this
  // paired reduced-page check.
  // Homeboy hands a gate its input as a file named `input`, and WP-CLI only
  // installs a local file whose name ends in .zip.
  const zip = args['ssi-zip'] && path.resolve(args.out, 'static-site-importer.zip');
  if (zip) fs.copyFileSync(args['ssi-zip'], zip);
  if (zip) wp('plugin', 'install', zip, '--activate');
  try {
    repro = { before: predicateExit(predicate, args['base-transformer'], document, env), after: predicateExit(predicate, args['candidate-transformer'], document, env) };
  } finally {
    if (zip) {
      wp('plugin', 'deactivate', 'static-site-importer');
      wp('plugin', 'delete', 'static-site-importer');
    }
  }
}
const ownSkipped = repro ? null : !finding ? 'finding_not_in_base' : finding.measured === false ? 'finding_unmeasured_in_base' : null;
if (repro) {
  phase(`import-loop-gate phase=acceptance_own_finding proof=reduced_page before=${repro.before} after=${repro.after}`);
  const refused = stoppedVerdict(before, null, null, args.signature, { finding_cells: cells, cells: [] }, repro);
  if (refused) await stop(refused);
} else if (ownSkipped) phase(`import-loop-gate phase=acceptance_own_finding skipped=${ownSkipped} scope=full`);
else {
  const started = Date.now();
  let own;
  const { measuredResult, result } = await measureCandidate('own', (scope) => { own = ownFindingScope(finding, scope); return own; });
  phase(`import-loop-gate phase=acceptance_own_finding check=${own.check} cells=${own.cells.length} seconds=${Math.round((Date.now() - started) / 1000)}`);
  const ownDecision = { ...decision, cells: own.cells,
    ...(client && { visual_cells: ['visual_parity', 'capture_route_unexported'].includes(own.check) ? own.cells : [] }) };
  const refusal = (base) => stoppedVerdict(base, measuredResult, result, args.signature, ownDecision, repro, before, decision, { client });
  let refused = refusal(before);
  // The pass measured its base on another host: only this host's base may refuse.
  const sides = [{ side: 'candidate', state: measuredResult, cells: own.cells }];
  if (refused && baseSite) {
    const trunk = await measureBase('own-before', [own]);
    sides.push({ side: 'trunk', state: trunk, cells: own.cells });
    refused = refusal(trunk);
  }
  if (client && refused) {
    await tryClientTest();
    refused = refusal(before);
  }
  if (refused) await stop(refused, sides);
}
const after = await measureCandidate('after', (scope) => {
  const { cells: selected, visual_cells: visualCells, ...rest } = scope;
  const selection = client ? fullClientScope[0]
    : { cells: selected.filter((cell) => routeOf(cell) != null), visualCells: visualCells?.filter((cell) => routeOf(cell) != null) };
  checks = [selection];
  phase(`import-loop-gate phase=acceptance_scope acceptance_scope=${JSON.stringify({ ...rest, selected_cells: selected.length,
    served_changed: scope.changed_routes.length, rendered_changed: scope.rendered_changed_routes?.length ?? null,
    sampled: scope.sampled_routes.length, selected_visual_cells: visualCells?.length ?? selected.length })}`);
  return selection;
});
// Why the pass's own trunk site cannot be measured here, or null.
const passSiteRefusal = () => (otherHost ? 'other_host'
  : !before.site || !before.wp_url || !fs.existsSync(path.join(before.site, 'wp-config.php')) ? 'site_missing'
    : spawnSync('flock', ['--version']).error ? 'flock_missing' : null);
async function importTrunk(out, scope, reason) {
  if (!args['prepare-base-site'] || !args['prepare-base-transformer']) throw new Error(`accept_confirmation_requires_base: supply --base-site and --base-url (pass site: ${reason})`);
  const site = path.resolve(args['prepare-base-site']);
  try {
    const gate = new URL('./reimport.sh', import.meta.url).pathname;
    const url = execFileSync('bash', [gate, args['prepare-base-transformer'], args['base-capture'] || args.capture, site], {
      encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], env: privateGateEnv(path.dirname(site), { ...process.env, SSI_SOURCE: '' }),
    }).trim().split('\n').at(-1);
    return await measureBase(out, scope, site, url);
  } finally {
    if (fs.existsSync(site)) deleteSite(site);
  }
}
// Run after the candidate re-export and retry, never alongside its live capture.
async function withBaseClient(measure) {
  const started = Date.now();
  const site = args['prepare-base-site'] && path.resolve(args['prepare-base-site']);
  const capture = site && `${site}-capture`;
  const frozen = args['base-capture'];
  let work;
  const cleanup = () => {
    try { if (site && fs.existsSync(site)) deleteSite(site); }
    finally {
      for (const temporary of [capture, work, ...['confirm-before', 'release-before'].map((out) => path.join(args.out, out, 'parity-capture'))]) {
        if (temporary) fs.rmSync(temporary, { recursive: true, force: true });
      }
    }
  };
  const interrupt = () => process.exit(130);
  const terminate = () => process.exit(143);
  process.once('exit', cleanup);
  process.once('SIGINT', interrupt);
  process.once('SIGTERM', terminate);
  try {
    if (!site || !frozen || !args['prepare-base-transformer']) throw new Error('missing frozen capture or trunk import inputs');
    const { producer } = JSON.parse(fs.readFileSync(path.join(frozen, 'capture-receipt.json'), 'utf8'));
    if (typeof producer?.package !== 'string' || !producer.package.trim()) throw new Error('capture receipt has no producer.package');
    fs.mkdirSync(path.dirname(site), { recursive: true });
    work = fs.mkdtempSync(`${site}-work-`);
    const gate = new URL('./client-candidate.sh', import.meta.url).pathname;
    const url = execFileSync('bash', [gate, producer.package, args.url, frozen, capture, args['prepare-base-transformer'], site], {
      encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], env: privateGateEnv(work, { ...process.env, SSI_SOURCE: '' }),
    }).trim().split('\n').at(-1);
    if (!url) throw new Error('base import returned no URL');
    if (otherHost) phase(`import-loop-gate phase=base_reimport reason=other_host seconds=${Math.round((Date.now() - started) / 1000)}`);
    const source = path.join(work, 'source');
    linkCapture(capture, path.join(source, captureName(args.url)));
    return await measure((out, scope, reuseVisual) => measureBase(out, scope, site, url, source, reuseVisual));
  } catch (error) {
    if (error.message.startsWith('gate transport failed: ')) throw error;
    throw transportFailure('base_client_reexport_unmeasured', 'trunk', `base_client_reexport: ${error.message}`);
  } finally {
    process.removeListener('exit', cleanup);
    process.removeListener('SIGINT', interrupt);
    process.removeListener('SIGTERM', terminate);
    cleanup();
  }
}
// For other candidates, use the given base, the pass site, or a fresh import.
// The pass's site is only measured: never deleted, no plugin installed on it.
async function confirmTrunk(out, scope) {
  const started = Date.now();
  const measured = (trunk) => phase(`import-loop-gate phase=confirmation_trunk trunk=${trunk} seconds=${Math.round((Date.now() - started) / 1000)}`);
  if (baseSite) {
    const result = await measureBase(out, scope);
    measured('import reason=base_site_given');
    return result;
  }
  let reason = passSiteRefusal();
  if (!reason) {
    phase('import-loop-gate phase=confirmation_trunk_turn trunk=pass_site');
    try {
      const result = evaluatePass(new URL('../../..', import.meta.url).pathname, before, baseInputs(out, scope), process.env, { serve: 'required' });
      measured('pass_site');
      return result;
    } catch (error) {
      if (!/Error: site_not_serving: /.test(error.message)) throw error;
      reason = 'site_not_serving';
    }
  }
  const result = await importTrunk(out, scope, reason);
  measured(`import reason=${reason}`);
  return result;
}
const base = baseSite ? await measureBase('before', checks) : before;
const testPassed = () => repro?.before === 0 && repro?.after === 1;
const verdict = (clientBase, pair, clientRelease, clientChecked) => acceptanceVerdict(base, after.measuredResult, after.result, args.signature, decision, repro, before, pair, { client, clientBase, clientRelease, clientChecked });
const confirmation = () => acceptanceConfirmation(base, after.measuredResult, args.signature, decision, client ? null : repro, { clientTest: client && testPassed() });
let flags = confirmation();
if (client && !flags.provable) {
  await tryClientTest();
  flags = confirmation();
}
const { cells: selectedCells, visual_cells } = decision;
const logScope = { cells: selectedCells, visual_cells };
const sides = [{ side: 'candidate', state: after.measuredResult, ...logScope }, { side: 'trunk', state: base, ...logScope }];
const routed = (list) => list.filter((cell) => routeOf(cell) != null);
let pair = null;
let trunkScope = [];
let trunkCells = [];
let clientChecked;
const ownScope = client && finding ? [ownFindingScope(finding, decision)] : [];
if (flags.cells.length && !flags.provable) phase('import-loop-gate phase=acceptance_confirmation skipped=own_finding_not_proved');
else if (flags.cells.length) {
  const retry = [{ cells: routed(flags.cells) }];
  phase(`import-loop-gate phase=acceptance_confirmation selected_cells=${retry[0].cells.length}`);
  const { measuredResult: candidate, result: retried } = await checkCandidate('confirm-after', {
    'check-scope': [...retry, ...ownScope], ...(client && { inherit: after.measuredResult }),
  });
  if (client) {
    // Use the retry only for the cells it opened. Site-wide counts from
    // scoped probes (e.g. shared templates) cannot replace full counts.
    const findings = new Map(retried.findings.map((f) => [f.signature, { ...f, occurrences: f.occurrences.filter((o) => routeOf(o) != null) }]));
    for (const f of after.measuredResult.findings) {
      const global = f.occurrences.filter((o) => routeOf(o) == null);
      if (!global.length) continue;
      const local = findings.get(f.signature)?.occurrences ?? [];
      findings.set(f.signature, { ...f, occurrences: [...global, ...local] });
    }
    const derived = new Map((after.measuredResult.derived_routes ?? []).map((page) => [page.route, page]));
    for (const page of retried.derived_routes ?? []) {
      derived.set(page.route, { ...page, checks: [...new Set([...(derived.get(page.route)?.checks ?? []), ...page.checks])] });
    }
    clientChecked = { ...retried, findings: [...findings.values()].filter((f) => f.occurrences.length),
      derived_routes: [...derived.values()], coverage: after.measuredResult.coverage };
  }
  const trunk = trunkConfirmation(base, decision, flags, candidate, { sameHost: !client || !otherHost });
  phase(`import-loop-gate phase=confirmation_candidate confirmed_cells=${retry[0].cells.length} trunk_cells=${routed(trunk.cells).length} flags_cleared=${trunk.cleared} flags_failed=${trunk.failed} flags_open=${trunk.open}${trunk.skipped ? ` trunk_skipped=${trunk.skipped}` : ''}`);
  sides.unshift({ side: 'candidate_retry', state: candidate, cells: flags.cells });
  trunkCells = trunk.cells;
  trunkScope = trunk.skipped ? [] : [{ cells: routed(trunkCells) }];
  pair = { ...flags, before: null, after: candidate, otherHost: client && otherHost };
}
if (client && !verdict(null, pair).own_proved && !triedClientTest) {
  await tryClientTest();
  // The retry may rule out re-export proof. Gaps already present in the
  // frozen pass are not failures when the proof comes from a source test.
  if (pair && testPassed()) pair = { ...pair, ...confirmation() };
}
const provisional = client ? verdict(null, pair) : null;
let clientBase = null, clientRelease = null;
if (!client && trunkScope.length) pair.before = await confirmTrunk('confirm-before', trunkScope);
// An open gap on the finding itself can still be resolved by the paired retry.
else if (client && (provisional.pass || (trunkScope.length && !provisional.own_unfixed && !provisional.own_view_gone))) {
  const started = Date.now();
  await withBaseClient(async (measure) => {
    if (provisional.own_proof === 'client_regression_test') {
      clientBase = clientRelease = await measure('confirm-before', fullClientScope);
    } else {
      clientBase = await measure('confirm-before', [...trunkScope, ...ownScope]);
    }
    if (trunkScope.length) pair.before = clientBase;
    if (!verdict(clientBase, pair).own_proved) {
      await tryClientTest();
      if (pair && testPassed()) pair = { ...pair, ...confirmation() };
    }
    const paired = verdict(clientBase, pair);
    if (!clientRelease && paired.own_proof === 'client_regression_test') {
      clientRelease = await measure('release-before', fullClientScope, path.join(args.out, 'confirm-before'));
    }
  });
  phase(`import-loop-gate phase=confirmation_trunk trunk=base_client_reexport seconds=${Math.round((Date.now() - started) / 1000)}`);
}
const trunkState = clientRelease ?? clientBase ?? pair?.before;
if (trunkState) sides.splice(pair ? 1 : 0, 0, { side: 'trunk_retry', state: trunkState, cells: clientRelease ? selectedCells : [...trunkCells, ...ownScope.flatMap(({ cells }) => cells)] });
finish(trunkState || !provisional ? verdict(clientBase, pair, clientRelease, clientChecked) : provisional, sides, pair);
