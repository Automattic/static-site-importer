#!/usr/bin/env node
// Compile each page an import reports over the page_compile limit once more by
// itself, with the importer and PHP that imported it, and record the CPU times
// for performance.mjs. reimport.sh runs this while the site still has the importer.
// Usage: page-compile-alone.mjs <site> <wp-cli>
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { aloneRecord, completedRun, importTimeFindings } from './performance.mjs';
import { QUALITY } from './quality.mjs';
import { wordpressRunner } from './wordpress.mjs';

const [site, wpCli] = process.argv.slice(2);
if (!wpCli) throw new Error('usage: page-compile-alone.mjs <site> <wp-cli>');
const { time } = importTimeFindings(site);
const dir = completedRun(site)?.dir;
const pages = time?.page_compile?.clock === 'cpu' ? time.run.page_compiles.filter(({ value }) => value > QUALITY.page_compile_ms) : [];
if (dir && fs.existsSync(path.join(dir, 'shared-plan.json')) && pages.length) {
  const wp = wordpressRunner(site, wpCli);
  const script = fileURLToPath(new URL('./gates/compile-page-alone.php', import.meta.url));
  const alone = Object.fromEntries(pages.map(({ page }) => [page, Math.round(JSON.parse(wp('eval-file', script, dir, page).split('\n').at(-1)).cpu_ms)]));
  fs.writeFileSync(aloneRecord(site), JSON.stringify(alone) + '\n');
}
