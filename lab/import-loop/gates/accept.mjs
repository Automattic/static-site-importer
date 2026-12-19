#!/usr/bin/env node
// Compare a disposable candidate with the pass's evaluation. On another host
// re-measure the base in the same scope: pixel scores are host-dependent.
import fs from 'node:fs';
import path from 'node:path';
import { args, linkCapture, predicateEnv, predicateExit } from '../lib.mjs';
import { captureName } from '../capture-dir.mjs';
import { compareScope, routeOf } from '../changed-routes.mjs';
import { checkImport, WIDTHS } from '../checks.mjs';
import { acceptanceVerdict } from '../acceptance.mjs';
import { siteErrorLogs } from '../studio.mjs';
import { wordpressRunner } from '../wordpress.mjs';

for (const key of ['base-findings', 'candidate-url', 'candidate-site', 'capture', 'url', 'signature', 'wp-cli', 'out']) if (!args[key]) throw new Error(`accept_argument_missing: ${key}`);
const source = path.join(args.out, 'source');
linkCapture(args.capture, path.join(source, captureName(args.url)));
const before = JSON.parse(fs.readFileSync(args['base-findings'], 'utf8'));
const finding = before.findings.find(({ signature }) => signature === args.signature);
const cells = args.cells ? JSON.parse(args.cells) : (finding?.occurrences || []).map(({ route, source_route, width }) => ({ route, source_route, width }));
const common = { url: args.url, source, 'wp-cli': args['wp-cli'] };
let decision, checks;
const after = await checkImport({ ...common, site: args['candidate-site'], 'wp-url': args['candidate-url'], out: path.join(args.out, 'after'), inherit: before,
  'check-scope': ({ digests, routes, templateReport, routeForUrl }) => {
    decision = compareScope(before, digests, routes, templateReport, cells, before.widths ?? WIDTHS, routeForUrl, Boolean(process.env.IMPORT_LOOP_CLIENT_PACKAGE));
    checks = [{ cells: decision.cells.filter((cell) => routeOf(cell) != null) }];
    const { cells: selected, ...scope } = decision;
    const line = `import-loop-gate phase=acceptance_scope acceptance_scope=${JSON.stringify({ ...scope, selected_cells: selected.length })}`;
    console.log(line);
    // Cook's command buffers stdout; when it provides fd 3 the phase is live.
    if (process.env.IMPORT_LOOP_STREAM_PHASES === '1') {
      try { fs.writeSync(3, `${line}\n`); } catch (error) { if (error.code !== 'EBADF') throw error; }
    }
    return checks;
  },
});
let base = before;
if (args['base-site']) {
  const baseSource = path.join(args.out, 'base-source');
  linkCapture(args['base-capture'] || args.capture, path.join(baseSource, captureName(args.url)));
  base = (await checkImport({ ...common, source: baseSource, site: args['base-site'], 'wp-url': args['base-url'], 'client-package': null, out: path.join(args.out, 'before'), 'check-scope': checks })).result;
}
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
const result = acceptanceVerdict(base, after.measuredResult, after.result, args.signature, decision, repro, before);
const serverLogs = siteErrorLogs(args['candidate-site']);
if (serverLogs.length) fs.writeFileSync(path.join(args.out, 'server-errors.log'), serverLogs.flatMap((log) => fs.readFileSync(log, 'utf8').split('\n')).filter((line) => /\[5\d\d\]|PHP (Fatal|Parse|Warning)/.test(line)).join('\n'));
fs.writeFileSync(path.join(args.out, 'acceptance.json'), JSON.stringify(result, null, 2));
console.log(JSON.stringify({ pass: result.pass, own: result.own, own_proved: result.own_proved, own_repro: repro, own_unmeasured: result.own_unmeasured, own_site: result.own_site, blockers_regressed: result.blockers.regressed.map((f) => `${f.signature}:${f.after}`), warnings: result.warnings, visual_regressions: result.visual_regressions, visual_unmeasured: result.visual_unmeasured, measured_cells: result.acceptance_scope.measured_cells }));
process.exitCode = result.pass ? 0 : 1;
