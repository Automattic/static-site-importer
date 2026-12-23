#!/usr/bin/env node
// Compare a disposable candidate with the pass's evaluation. On another host
// re-measure the base in the same scope: pixel scores are host-dependent.
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { args, linkCapture, predicateEnv, predicateExit } from '../lib.mjs';
import { captureName } from '../capture-dir.mjs';
import { privateGateEnv } from '../gate-env.mjs';
import { compareScope, routeOf } from '../changed-routes.mjs';
import { checkImport, WIDTHS } from '../checks.mjs';
import { acceptanceConfirmation, acceptanceVerdict } from '../acceptance.mjs';
import { deleteSite, siteErrorLogs } from '../studio.mjs';
import { wordpressRunner } from '../wordpress.mjs';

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
let decision, checks;
const after = await checkImport({ ...common, site: args['candidate-site'], 'wp-url': args['candidate-url'], out: path.join(args.out, 'after'), inherit: before,
  'check-scope': ({ digests, routes, templateReport, routeForUrl }) => {
    decision = compareScope(before, digests, routes, templateReport, cells, before.widths ?? WIDTHS, routeForUrl, Boolean(process.env.IMPORT_LOOP_CLIENT_PACKAGE));
    checks = [{ cells: decision.cells.filter((cell) => routeOf(cell) != null) }];
    const { cells: selected, ...scope } = decision;
    phase(`import-loop-gate phase=acceptance_scope acceptance_scope=${JSON.stringify({ ...scope, selected_cells: selected.length })}`);
    return checks;
  },
});
let baseSite = args['base-site'], baseUrl = args['base-url'];
const baseSource = path.join(args.out, 'base-source');
linkCapture(args['base-capture'] || args.capture, path.join(baseSource, captureName(args.url)));
const measureBase = async (out, scope) => (await checkImport({ ...common, source: baseSource, site: baseSite, 'wp-url': baseUrl, 'client-package': null, out: path.join(args.out, out), 'check-scope': scope })).measuredResult;
const base = baseSite ? await measureBase('before', checks) : before;
let repro = null;
if (args.repro) {
  const { subject, check, cell, target, captureContext } = JSON.parse(fs.readFileSync(args.repro, 'utf8'));
  if (!/^[a-z0-9_]+$/.test(check)) throw new Error('accept_invalid_predicate');
  const predicate = new URL(`../predicates/${check}.mjs`, import.meta.url).pathname;
  const document = path.join(path.dirname(args.repro), 'source.html');
  const env = predicateEnv(subject, cell, args['candidate-site']);
  delete env.PREDICATE_CAPTURE;
  if (captureContext) env.PREDICATE_CAPTURE = path.resolve(args.capture);
  if (target) env.PREDICATE_TARGET = JSON.stringify(target);
  const wp = wordpressRunner(args['candidate-site'], args['wp-cli']);
  // Keep SSI out of the measured import. Form predicates need its materializer
  // loaded, so install it just for this paired reduced-page check.
  const zip = args['ssi-zip'];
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
const flags = acceptanceConfirmation(base, after.measuredResult, args.signature, decision, repro);
let pair = null;
if (flags.cells.length && !flags.provable) phase('import-loop-gate phase=acceptance_confirmation skipped=own_finding_not_proved');
else if (flags.cells.length) {
  phase(`import-loop-gate phase=acceptance_confirmation selected_cells=${flags.cells.filter((cell) => routeOf(cell) != null).length}`);
  const disposable = !baseSite && args['prepare-base-site'];
  try {
    if (disposable && args['prepare-base-transformer']) {
      baseSite = path.resolve(disposable);
      const gate = new URL('./reimport.sh', import.meta.url).pathname;
      baseUrl = execFileSync('bash', [gate, args['prepare-base-transformer'], args['base-capture'] || args.capture, baseSite], {
        encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit'], env: privateGateEnv(path.dirname(baseSite), { ...process.env, SSI_SOURCE: '' }),
      }).trim().split('\n').at(-1);
    }
    if (!baseSite || !baseUrl) throw new Error('accept_confirmation_requires_base: supply --base-site and --base-url');
    const retry = [{ cells: flags.cells.filter((cell) => routeOf(cell) != null) }];
    pair = { ...flags, before: await measureBase('confirm-before', retry), after: (await checkImport({ ...common, site: args['candidate-site'], 'wp-url': args['candidate-url'], out: path.join(args.out, 'confirm-after'), 'check-scope': retry })).measuredResult };
  } finally {
    if (disposable && baseSite && fs.existsSync(baseSite)) deleteSite(baseSite);
  }
}
const result = acceptanceVerdict(base, after.measuredResult, after.result, args.signature, decision, repro, before, pair);
const serverLogs = siteErrorLogs(args['candidate-site']);
if (serverLogs.length) fs.writeFileSync(path.join(args.out, 'server-errors.log'), serverLogs.flatMap((log) => fs.readFileSync(log, 'utf8').split('\n')).filter((line) => /\[5\d\d\]|PHP (Fatal|Parse|Warning)/.test(line)).join('\n'));
fs.writeFileSync(path.join(args.out, 'acceptance.json'), JSON.stringify(result, null, 2));
const count = (f) => `${f.signature}:${f.after}`;
console.log(JSON.stringify({ pass: result.pass, own: result.own, own_proved: result.own_proved, own_repro: repro, own_unmeasured: result.own_unmeasured, own_view_gone: result.own_view_gone, unmeasured_on_base: result.unmeasured_on_base, own_site: result.own_site, blockers_regressed: result.blockers.regressed.map(count), warnings: result.warnings, visual_regressions: result.visual_regressions, visual_dropped: result.visual_dropped.map((v) => `${v.route}@${v.width}:${v.profile}:${v.state}`), unconfirmed: { blockers: result.unconfirmed.blockers.map(count), visual: result.unconfirmed.visual }, visual_unmeasured: result.visual_unmeasured, confirmation_unmeasured: result.confirmation_unmeasured.length, noise: result.noise.length, measured_cells: result.acceptance_scope.measured_cells }));
process.exitCode = result.pass ? 0 : 1;
