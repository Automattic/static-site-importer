#!/usr/bin/env node
// Compare a disposable candidate with the pass's evaluation. On another host
// re-measure the base in the same scope: pixel scores are host-dependent.
import fs from 'node:fs';
import { execFileSync, spawnSync } from 'node:child_process';
import os from 'node:os';
import path from 'node:path';
import { args, linkCapture, predicateExit, reproEnv } from '../lib.mjs';
import { captureName } from '../capture-dir.mjs';
import { privateGateEnv } from '../gate-env.mjs';
import { compareScope, routeOf } from '../changed-routes.mjs';
import { checkImport, WIDTHS } from '../checks.mjs';
import { measurementOf } from '../progress.mjs';
import { acceptanceConfirmation, acceptanceVerdict, ownFindingScope, refusalIsFinal, regressionLines, stoppedVerdict, trunkConfirmation, unmeasuredLines } from '../acceptance.mjs';
import { deleteSite, siteErrorLogs } from '../studio.mjs';
import { wordpressRunner } from '../wordpress.mjs';
import { evaluatePass } from './tools.mjs';

for (const key of ['base-findings', 'candidate-url', 'candidate-site', 'capture', 'url', 'signature', 'wp-cli', 'out']) if (!args[key]) throw new Error(`accept_argument_missing: ${key}`);
const source = path.join(args.out, 'source');
linkCapture(args.capture, path.join(source, captureName(args.url)));
const before = JSON.parse(fs.readFileSync(args['base-findings'], 'utf8'));
const finding = before.findings.find(({ signature }) => signature === args.signature);
const cells = args.cells ? JSON.parse(args.cells) : (finding?.occurrences || []).map(({ route, source_route, width }) => ({ route, source_route, width }));
const common = { url: args.url, source, 'wp-cli': args['wp-cli'] };
function phase(line) {
  console.log(line);
  // Cook buffers stdout; when it provides fd 3 the phase is live.
  if (process.env.IMPORT_LOOP_STREAM_PHASES === '1') {
    try { fs.writeSync(3, `${line}\n`); } catch (error) { if (error.code !== 'EBADF') throw error; }
  }
}
// A site that stopped answering is a fault of the tools or the host. No verdict
// is printed, so triage does not count it against the head (collateralResult),
// and Homeboy reads "gate transport failed" as an environment failure.
process.on('uncaughtException', (error) => {
  process.exitCode = 1;
  if (!/^site_not_serving: /.test(error?.message)) { console.error(error); return; }
  phase(`import-loop-gate phase=acceptance_stopped reason=site_not_serving side=${error.message.includes(args['candidate-url']) ? 'candidate' : 'trunk'}`);
  console.error(`Error: gate transport failed: ${error.message}`);
});
const baseSite = args['base-site'];
const baseSource = path.join(args.out, 'base-source');
linkCapture(args['base-capture'] || args.capture, path.join(baseSource, captureName(args.url)));
const baseInputs = (out, scope) => ({ ...common, source: baseSource, 'client-package': null, out: path.join(args.out, out), 'check-scope': scope });
// Both sides must answer (whileServed). Trunk answering 5xx cannot be compared
// with; a candidate answering 5xx is measured, and refused, as its own failure.
const measureBase = async (out, scope, site = baseSite, url = args['base-url']) => (await checkImport({ ...baseInputs(out, scope), site, 'wp-url': url }, { serve: 'required' })).measuredResult;
const checkCandidate = (out, extra) => checkImport({ ...common, site: args['candidate-site'], 'wp-url': args['candidate-url'], out: path.join(args.out, out), ...extra }, { serve: 'answering' });
// Measures the candidate, selecting the scope once the import's digests are read.
let decision, checks;
const measureCandidate = (out, select) => checkCandidate(out, { inherit: before,
  'check-scope': ({ digests, routes, derivedRoutes, templateReport, routeForUrl }) => {
    decision = compareScope(before, digests, routes, templateReport, cells, before.widths ?? WIDTHS, routeForUrl, Boolean(process.env.IMPORT_LOOP_CLIENT_PACKAGE), derivedRoutes);
    return [select(decision)];
  },
});
// `sides`: what was measured, for the log's account of what could not be and of
// what got worse; `pair`: the confirmation's flags and retries, when it ran.
function finish(result, sides, pair = null) {
  const serverLogs = siteErrorLogs(args['candidate-site']);
  if (serverLogs.length) fs.writeFileSync(path.join(args.out, 'server-errors.log'), serverLogs.flatMap((log) => fs.readFileSync(log, 'utf8').split('\n')).filter((line) => /\[5\d\d\]|PHP (Fatal|Parse|Warning)/.test(line)).join('\n'));
  fs.writeFileSync(path.join(args.out, 'acceptance.json'), JSON.stringify(result, null, 2));
  for (const line of unmeasuredLines(sides, result, finding && measurementOf(finding))) console.log(line);
  for (const line of regressionLines(sides, result, pair)) console.log(line);
  // Homeboy records a failure with this whole line at once instead of running the gate again.
  if (refusalIsFinal(result, pair)) console.log('homeboy-gate-verdict final');
  const count = (f) => `${f.signature}:${f.after}`;
  console.log(JSON.stringify({ pass: result.pass, skipped: result.skipped, own: result.own, own_proved: result.own_proved, own_repro: result.own_repro, own_unmeasured: result.own_unmeasured, own_view_gone: result.own_view_gone, unmeasured_on_base: result.unmeasured_on_base, own_site: result.own_site, blockers_regressed: result.blockers.regressed.map(count), warnings: result.warnings, visual_regressions: result.visual_regressions, visual_dropped: result.visual_dropped.map((v) => `${v.route}@${v.width}:${v.profile}:${v.state}`), unconfirmed: { blockers: result.unconfirmed.blockers.map(count), visual: result.unconfirmed.visual }, visual_unmeasured: result.visual_unmeasured, confirmation_unmeasured: result.confirmation_unmeasured.length, noise: result.noise.length, measured_cells: result.acceptance_scope.measured_cells }));
  process.exitCode = result.pass ? 0 : 1;
}
async function stop(result, sides = []) {
  const { reason, checks: skipped, cells: unmeasured } = result.skipped;
  phase(`import-loop-gate phase=acceptance_stopped reason=${reason} skipped=${skipped.join(',')}${unmeasured == null ? '' : ` skipped_cells=${unmeasured}`}`);
  finish(result, sides);
  await new Promise((resolve) => process.stdout.write('', resolve));
  process.exit();
}

// The candidate's own finding is decided before anything else is measured: a
// candidate that does not improve it is refused whatever the rest shows. A reduced
// page decides alone; else the finding's own check runs on its own cells.
let repro = null;
if (args.repro) {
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
  const refusal = (base) => stoppedVerdict(base, measuredResult, result, args.signature, { ...decision, cells: own.cells }, null, before, decision);
  let refused = refusal(before);
  // The pass measured its base on another host: only this host's base may refuse.
  const sides = [{ side: 'candidate', state: measuredResult, cells: own.cells }];
  if (refused && baseSite) {
    const trunk = await measureBase('own-before', [own]);
    sides.push({ side: 'trunk', state: trunk, cells: own.cells });
    refused = refusal(trunk);
  }
  if (refused) await stop(refused, sides);
}
const after = await measureCandidate('after', (scope) => {
  const { cells: selected, ...rest } = scope;
  const selection = { cells: selected.filter((cell) => routeOf(cell) != null) };
  checks = [selection];
  phase(`import-loop-gate phase=acceptance_scope acceptance_scope=${JSON.stringify({ ...rest, selected_cells: selected.length })}`);
  return selection;
});
// Why the pass's own trunk site cannot be measured here, or null.
const passSiteRefusal = () => (before.host !== os.hostname() ? 'other_host'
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
// The trunk side of a confirmation: the base site the gate was given, else the
// site the pass imported and evaluated, else a new import of the same trunk.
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
const flags = acceptanceConfirmation(base, after.measuredResult, args.signature, decision, repro);
const sides = [{ side: 'candidate', state: after.measuredResult, cells: decision.cells }, { side: 'trunk', state: base, cells: decision.cells }];
let pair = null;
if (flags.cells.length && !flags.provable) phase('import-loop-gate phase=acceptance_confirmation skipped=own_finding_not_proved');
else if (flags.cells.length) {
  const routed = (list) => list.filter((cell) => routeOf(cell) != null);
  const retry = [{ cells: routed(flags.cells) }];
  phase(`import-loop-gate phase=acceptance_confirmation selected_cells=${retry[0].cells.length}`);
  const candidate = (await checkCandidate('confirm-after', { 'check-scope': retry })).measuredResult;
  const trunk = trunkConfirmation(base, decision, flags, candidate);
  phase(`import-loop-gate phase=confirmation_candidate confirmed_cells=${retry[0].cells.length} trunk_cells=${routed(trunk.cells).length} flags_cleared=${trunk.cleared} flags_failed=${trunk.failed} flags_open=${trunk.open}${trunk.skipped ? ` trunk_skipped=${trunk.skipped}` : ''}`);
  sides.unshift({ side: 'candidate_retry', state: candidate, cells: flags.cells });
  pair = { ...flags, before: trunk.skipped ? null : await confirmTrunk('confirm-before', [{ cells: routed(trunk.cells) }]), after: candidate };
  if (pair.before) sides.splice(1, 0, { side: 'trunk_retry', state: pair.before, cells: trunk.cells });
}
const result = acceptanceVerdict(base, after.measuredResult, after.result, args.signature, decision, repro, before, pair);
finish(result, sides, pair);
