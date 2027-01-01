#!/usr/bin/env node
// Re-time pages over the page_compile limit on their own, heaviest first,
// until one is still over. Keep the lowest of up to three CPU readings per
// page (quiet-host.mjs), with its instruction count when available.
// reimport.sh runs this while the site still has the importer.
// Usage: page-compile-alone.mjs <site>
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { aloneRecord, completedRun, siteImportTime } from './performance.mjs';
import { QUALITY } from './quality.mjs';
import { quietTimer } from './quiet-host.mjs';

const [siteArg] = process.argv.slice(2);
if (!siteArg) throw new Error('usage: page-compile-alone.mjs <site>');
const site = path.resolve(siteArg);
const imported = siteImportTime(site);
const dir = completedRun(site)?.dir;
const limit = QUALITY.page_compile_ms;
// siteImportTime already orders page_compiles by descending import CPU time.
const pages = imported?.page_compile?.clock === 'cpu' ? imported.run.page_compiles.filter(({ value }) => value > limit) : [];
if (dir && fs.existsSync(path.join(dir, 'shared-plan.json')) && pages.length) {
  const studio = fileURLToPath(new URL('./studio.sh', import.meta.url));
  const script = fileURLToPath(new URL('./gates/compile-page-alone.php', import.meta.url));
  const time = quietTimer({ waitMs: Number(process.env.IMPORT_LOOP_QUIET_WAIT_MS ?? 600_000) });
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'page-compile-alone-'));
  const counted = path.join(scratch, 'instructions.json');
  const alone = {};
  try {
    for (const { page } of pages) {
      alone[page] = await time(() => {
        const stdout = execFileSync('bash', [studio, 'count', counted, `--path=${site}`, 'eval-file', script, dir, page], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: Infinity });
        const { cpu_ms } = JSON.parse(stdout.trim().split('\n').at(-1));
        const { instructions } = JSON.parse(fs.readFileSync(counted, 'utf8'));
        return { cpu_ms: Math.round(cpu_ms), ...(instructions > 0 ? { instructions } : {}) };
      }, limit);
      if (alone[page].cpu_ms > limit) break;
    }
    fs.writeFileSync(aloneRecord(site), JSON.stringify(alone) + '\n');
  } finally {
    fs.rmSync(scratch, { recursive: true, force: true });
  }
}
