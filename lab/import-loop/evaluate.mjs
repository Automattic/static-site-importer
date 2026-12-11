#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { args } from './lib.mjs';
import { checkImport } from './checks.mjs';
import { captureProvenance } from './provenance.mjs';
import { captureDir } from './capture-dir.mjs';
import { assertClientBrowser, clientCommand } from './playwright.mjs';
import { startSite, stopSite } from './studio.mjs';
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
// again, at the same URL, before measuring it (a no-op while it runs). The
// Studio that serves it is the one --wp-cli names (`studio wp`: the global
// `studio`; the loop's own `studio.sh wp` by default), whose registry holds it.
if (args.site && fs.existsSync(path.join(args.site, 'wp-config.php'))) {
  // Studio's server outlives evaluate unless it is stopped explicitly.
  process.on('exit', () => stopSite(args.site, args['wp-cli']));
  for (const signal of ['SIGTERM', 'SIGINT']) process.once(signal, () => process.exit(128 + (signal === 'SIGTERM' ? 15 : 2)));
  startSite(args.site, args['wp-cli']);
}
// A capture that deferred its compare reference (`captureOptions.deferReference`,
// as Studio captures with `studio create --from … --keep-source`) declares its
// reference cells but froze none. Freeze them once, into the kept capture, with
// the release that made it (`data-liberation reference <dir>`, which Studio's
// own compare runs in place too), so every later pass compares with the same
// frozen evidence. When freezing fails, compare retries it in its working
// copy, and a cell still without reference stays a blocker.
if (args.source && args.url) {
  const captureRoot = captureDir(args.source, args.url);
  const stage = path.join(captureRoot, 'reference-stage.json');
  if (fs.existsSync(stage) && JSON.parse(fs.readFileSync(stage, 'utf8')).status === 'pending') {
    const client = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));
    const frozen = spawnSync('npx', clientCommand(captureProvenance(captureRoot).package, client.executable, 'reference', captureRoot), { stdio: ['ignore', 2, 2], timeout: 60 * 60_000 });
    assertClientBrowser(frozen, null, captureRoot);
    if (frozen.status !== 0) console.error(`evaluate: freezing the deferred reference of ${captureRoot} failed (${frozen.error?.message || `exit ${frozen.status}`}); compare retries it`);
  }
}
// The site was started above (and stops on exit): checkImport does not serve it again.
const { output } = await checkImport(args, { serve: false });
fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', JSON.stringify(output));
