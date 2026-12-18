#!/usr/bin/env node
// The candidate is a disposable, served re-import; the base is the pass's own
// evaluation at the same trunk, measured once (--base-findings). Pixel scores
// from two hosts do not compare: a gate on another host than the base's
// re-imports trunk beside the candidate and passes it as --base-site and
// --base-url, and that site, evaluated here, is the base instead.
import fs from 'node:fs';
import path from 'node:path';
import { args, linkCapture } from '../lib.mjs';
import { captureName } from '../capture-dir.mjs';
import { checkImport } from '../checks.mjs';
import { compareImports } from '../progress.mjs';
import { siteErrorLogs } from '../studio.mjs';
for (const key of ['base-findings', 'candidate-url', 'candidate-site', 'capture', 'url', 'signature', 'wp-cli', 'out']) if (!args[key]) throw new Error(`accept_argument_missing: ${key}`);
const source = path.join(args.out, 'source');
linkCapture(args.capture, path.join(source, captureName(args.url)));
const common = { url: args.url, source, 'wp-cli': args['wp-cli'] };
const before = args['base-site']
  ? (await checkImport({ ...common, site: args['base-site'], 'wp-url': args['base-url'], out: path.join(args.out, 'before') })).result
  : JSON.parse(fs.readFileSync(args['base-findings'], 'utf8'));
// Against the pass's own evaluation, only routes whose served output changed
// are compared; the others inherit the base's cells (changed-routes.mjs). A
// base measured here is measured whole, so the candidate is too. A candidate
// capture client may change the comparison itself even if it serves the same
// pages, so only the pinned compare can reuse the pass's measurements.
const canInherit = !args['base-site'] && !process.env.IMPORT_LOOP_CLIENT_PACKAGE;
const after = (await checkImport({ ...common, site: args['candidate-site'], 'wp-url': args['candidate-url'], out: path.join(args.out, 'after'), ...(canInherit ? { inherit: before } : {}) })).result;
if (after.compare_scope) console.log(`import-loop-gate compare_scope=${after.compare_scope.mode} reason=${after.compare_scope.reason} compared=${after.compare_scope.compare.length} inherited=${after.compare_scope.inherit.length}`);
const result = compareImports(before, after, args.signature, args.cells ? JSON.parse(args.cells) : undefined);
// The candidate site is disposable; Studio's server log (its 5xx request lines
// and PHP errors) is the only record of why a page failed to serve.
const serverLogs = siteErrorLogs(args['candidate-site']);
if (serverLogs.length) fs.writeFileSync(path.join(args.out, 'server-errors.log'), serverLogs.flatMap((log) => fs.readFileSync(log, 'utf8').split('\n')).filter((line) => /\[5\d\d\]|PHP (Fatal|Parse|Warning)/.test(line)).join('\n'));
fs.writeFileSync(path.join(args.out, 'acceptance.json'), JSON.stringify(result, null, 2));
// The verdict, compact: a gate report keeps only its output's tail.
console.log(JSON.stringify({ pass: result.pass, own: result.own, blockers_regressed: result.blockers.regressed.map((f) => `${f.signature}:${f.after}`), warnings: result.warnings.map((f) => `${f.signature}:excess ${f.excess.before}->${f.excess.after}`), blockers_removed: result.blockers.removed.map((f) => `${f.signature}:${f.before}->${f.after}`), blockers_newly_measured: result.blockers.newly_measured.map((f) => `${f.signature}:${f.count}`), visual_regressions: result.visual_regressions, visual_unmeasured: result.visual_unmeasured.length, visual_measured: result.visual_measured, compare_scope: after.compare_scope ? { mode: after.compare_scope.mode, reason: after.compare_scope.reason, compared: after.compare_scope.compare.length, inherited: after.compare_scope.inherit.length } : null }));
process.exitCode = result.pass ? 0 : 1;
