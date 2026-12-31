#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import { args } from './lib.mjs';
import { checkImport } from './checks.mjs';
import { restartBrokenSite, startSite, stopSite } from './studio.mjs';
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
  if (args['wp-url']) await restartBrokenSite(args['wp-url'], args.site, args['wp-cli']);
}
// The site was started above (and stops on exit): checkImport does not serve it again.
const { output } = await checkImport(args, { serve: false, freezeReference: true, measureSolved: true });
fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', JSON.stringify(output));
