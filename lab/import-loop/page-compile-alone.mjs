#!/usr/bin/env node
// Time an import's slowest pages on their own, heaviest first by import CPU
// time, until one is over the page_compile limit or none is left that could be.
// A page's time is the instructions its compile runs at the rate of a quiet
// host (quiet-host.mjs), so the host's load does not change it. Where they
// cannot be counted, it is the lowest of up to three CPU readings, marked with
// whether the host was ever quiet.
// reimport.sh runs this while the site still has the importer.
// Usage: page-compile-alone.mjs <site>
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { aloneRecord, completedRun, siteImportTime } from './performance.mjs';
import { QUALITY } from './quality.mjs';
import { quietRate, quietTimer, timeOf } from './quiet-host.mjs';

const [siteArg] = process.argv.slice(2);
if (!siteArg) throw new Error('usage: page-compile-alone.mjs <site>');
const site = path.resolve(siteArg);
const imported = siteImportTime(site);
const dir = completedRun(site)?.dir;
const limit = QUALITY.page_compile_ms;
// siteImportTime already orders page_compiles by descending import CPU time.
const pages = imported?.page_compile?.clock === 'cpu' ? imported.run.page_compiles.filter(({ value }) => value > limit / 2) : [];
if (dir && fs.existsSync(path.join(dir, 'shared-plan.json')) && pages.length) {
  const file = (name) => fileURLToPath(new URL(name, import.meta.url));
  const record = JSON.parse(fs.readFileSync(file('./reference-rate.json'), 'utf8'));
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'page-compile-alone-'));
  const counted = path.join(scratch, 'instructions.json');
  // One PHP process: its last line of output, with what it ran.
  const run = (script, ...args) => {
    const stdout = execFileSync('bash', [file('./studio.sh'), 'count', '--one-process', counted, `--path=${site}`, 'eval-file', file(`./gates/${script}`), ...args], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: Infinity });
    return { ...JSON.parse(stdout.trim().split('\n').at(-1)), ...JSON.parse(fs.readFileSync(counted, 'utf8')) };
  };
  // What the work itself ran: starting PHP and WordPress and reading the input
  // are in both counts.
  const beyond = (work, idle) => ({ ...work, ...(work.instructions > 0 && idle.instructions > 0 ? { instructions: work.instructions - idle.instructions } : {}) });
  try {
    // The first start of PHP here may fill its opcode cache: take the second.
    const first = run('reference-work.php', '0');
    const rate = quietRate(first.instructions > 0 ? beyond(run('reference-work.php', String(record.reference.rounds)), run('reference-work.php', '0')) : first, record);
    const cpuTime = quietTimer({ waitMs: Number(process.env.IMPORT_LOOP_QUIET_WAIT_MS ?? 600_000) });
    const compile = (page, ...mode) => {
      const { cpu_ms, ...rest } = run('compile-page-alone.php', dir, page, ...mode);
      return { ...rest, cpu_ms: Math.round(cpu_ms) };
    };
    // The first compile may also have to fill PHP's opcode cache: one over the
    // limit is counted again, and the lower count kept.
    const byInstructions = (page) => {
      const prepared = compile(page, 'prepare');
      let best = null, readings = 0;
      do {
        const { cpu_ms, instructions } = beyond(compile(page), prepared);
        readings++;
        if (!best || instructions < best.instructions) best = { time_ms: timeOf(instructions, rate), instructions, cpu_ms };
      } while (best.time_ms > limit && readings < 2);
      return { ...best, readings, rate };
    };
    const byCpuTime = async (page) => ({ ...await cpuTime(() => ({ cpu_ms: compile(page).cpu_ms }), limit), uncounted: rate.unavailable });
    const alone = {};
    for (const [index, { page, value }] of pages.entries()) {
      // A machine faster than the quiet host must not clear the slowest page by
      // its own clock: with a rate, that one is counted from half the limit up.
      if (value <= (rate.unavailable || index > 0 ? limit : limit / 2)) break;
      alone[page] = rate.unavailable ? await byCpuTime(page) : byInstructions(page);
      if ((alone[page].time_ms ?? alone[page].cpu_ms) > limit) break;
    }
    if (Object.keys(alone).length) fs.writeFileSync(aloneRecord(site), JSON.stringify(alone) + '\n');
  } finally {
    fs.rmSync(scratch, { recursive: true, force: true });
  }
}
