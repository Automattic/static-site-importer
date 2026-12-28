#!/usr/bin/env node
// Re-time pages over the page_compile limit on their own, heaviest first,
// until one is still over. Record their CPU times for performance.mjs.
// reimport.sh runs this while the site still has the importer.
// Usage: page-compile-alone.mjs <site> <wp-cli>
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { aloneRecord, completedRun, siteImportTime } from './performance.mjs';
import { QUALITY } from './quality.mjs';
import { wordpressRunner } from './wordpress.mjs';

const [site, wpCli] = process.argv.slice(2);
if (!wpCli) throw new Error('usage: page-compile-alone.mjs <site> <wp-cli>');
const time = siteImportTime(site);
const dir = completedRun(site)?.dir;
const limit = QUALITY.page_compile_ms;
// siteImportTime already orders page_compiles by descending import CPU time.
const pages = time?.page_compile?.clock === 'cpu' ? time.run.page_compiles.filter(({ value }) => value > limit) : [];
if (dir && fs.existsSync(path.join(dir, 'shared-plan.json')) && pages.length) {
  const wp = wordpressRunner(site, wpCli);
  const script = fileURLToPath(new URL('./gates/compile-page-alone.php', import.meta.url));
  const alone = {};
  for (const { page } of pages) {
    const ms = Math.round(JSON.parse(wp('eval-file', script, dir, page).split('\n').at(-1)).cpu_ms);
    alone[page] = ms;
    if (ms > limit) break;
  }
  fs.writeFileSync(aloneRecord(site), JSON.stringify(alone) + '\n');
}
