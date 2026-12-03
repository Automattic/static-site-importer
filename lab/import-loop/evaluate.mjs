#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { args } from './lib.mjs';
import { checkImport } from './checks.mjs';
import { UNCHECKED } from './progress.mjs';
import { captureProvenance } from './provenance.mjs';
import { stopSite, studio } from './studio.mjs';
// Workflow pass directories are <slug>-pN-eval. Persist real progress
// automatically between live imports, including unchanged blocker counts.
if (!args.before && args.out) {
  const match = /^(.*-p)(\d+)(-eval)$/.exec(args.out);
  if (match && Number(match[2]) > 1) {
    const prior = path.join(`${match[1]}${Number(match[2]) - 1}${match[3]}`, 'findings.json');
    if (fs.existsSync(prior)) args.before = prior;
  }
}
// The import's server does not outlive a runner restart: start the Studio site
// again, at the same URL, before measuring it (a no-op while it runs).
if (args.site && fs.existsSync(path.join(args.site, 'wp-config.php'))) {
  // Studio's server outlives evaluate unless it is stopped explicitly.
  process.on('exit', () => stopSite(args.site));
  for (const signal of ['SIGTERM', 'SIGINT']) process.once(signal, () => process.exit(128 + (signal === 'SIGTERM' ? 15 : 2)));
  studio('site', 'start', '--path', args.site, '--skip-browser', '--skip-log-details');
}
// A capture that deferred its compare reference (`captureOptions.deferReference`,
// as Studio captures with `studio create --from … --keep-source`) declares its
// reference cells but froze none. Freeze them once, into the kept capture, with
// the release that made it (`data-liberation reference <dir>`, which Studio's
// own compare runs in place too), so every later pass compares with the same
// frozen evidence. When freezing fails, compare retries it in its working
// copy, and a cell still without reference stays a blocker.
if (args.source && args.url) {
  const captureRoot = path.join(args.source, new URL(args.url).hostname);
  const stage = path.join(captureRoot, 'reference-stage.json');
  if (fs.existsSync(stage) && JSON.parse(fs.readFileSync(stage, 'utf8')).status === 'pending') {
    const client = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));
    const frozen = spawnSync('npx', ['--yes', `--package=${captureProvenance(captureRoot).package}`, client.executable, 'reference', captureRoot], { stdio: ['ignore', 2, 2], timeout: 60 * 60_000 });
    if (frozen.status !== 0) console.error(`evaluate: freezing the deferred reference of ${captureRoot} failed (${frozen.error?.message || `exit ${frozen.status}`}); compare retries it`);
  }
}
const { output } = await checkImport(args);
fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', JSON.stringify(output));
// An incomplete measurement must not reach triage: blockers a check could not
// see would read as fixed. Fail the step so the workflow retries it.
const unchecked = JSON.parse(fs.readFileSync(path.join(args.out, 'findings.json'), 'utf8')).findings.filter((f) => UNCHECKED.has(f.check));
if (unchecked.length) {
  console.error(`evaluate_incomplete: ${unchecked.map((f) => `${f.check}: ${JSON.stringify(f.occurrences?.[0]?.evidence ?? f.evidence).slice(0, 300)}`).join('; ')}`);
  process.exit(1);
}
