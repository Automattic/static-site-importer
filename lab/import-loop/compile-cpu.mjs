// A head's CPU against its base's under the same load (SSI#4041, SSI#4063).
//
// CPU time for one input varies by over 30% between two runs on a loaded
// machine, so a head measured now and a baseline recorded earlier can differ
// past the noise floor with no code change. Measuring the base and the head in
// alternating pairs puts both under one load. A transformer pair compiles the
// kept import artifact (compileMs); an importer pair imports the frozen capture
// (importMs).
// Load only adds time, so each side's fastest run is its own cost: on 17
// trunk-against-trunk pairs from a loaded Lab, that ratio stays within the 10%
// noise floor where the pairs' median does not.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { METRIC_NOISE } from './corpus-metrics.mjs';
import { reimportRun, running } from './lib.mjs';
import { siteImportTime } from './performance.mjs';
import { deleteSite } from './studio.mjs';

const SCRIPT = path.join(path.dirname(fileURLToPath(import.meta.url)), 'compile-cpu.php');
export const PAIRS = { max: 15, min: 7, budgetMs: 5 * 60_000 };
// Whole imports vary more than one compile: over 46 pairs of one importer
// against itself on a loaded Lab, the fastest of 7 strayed past the noise floor
// in 3 of 34 windows and the fastest of 15 in none of 18. So `min` pairs only
// settle a head that is no slower (`settled`); one that looks slower runs on.
export const IMPORT_PAIRS = { max: 15, min: 7, budgetMs: 30 * 60_000, settled: 1 + METRIC_NOISE.import_cpu_ms_per_page };

// The kept site's direct artifact run, or null when the import left none.
export function artifactRun(site) {
  const root = path.join(site, 'wp-content', 'static-site-importer', 'direct-artifact-imports');
  const run = fs.existsSync(root) && fs.readdirSync(root).find((name) => name.startsWith('.ssi-artifact-run-direct-') && fs.existsSync(path.join(root, name, 'artifact.json')));
  return run ? path.join(root, run) : null;
}

async function compileMs(transformer, run) {
  const result = await running('php', [SCRIPT, transformer, run], {});
  if (result.status !== 0) throw new Error(`compile-cpu.php: ${String(result.stderr || result.stdout).trim().slice(-300)}`);
  return JSON.parse(result.stdout.trim().split('\n').at(-1)).ms;
}

// The import CPU per page (the metric the corpus gates) of `importer`'s sources
// on `capture`, imported into a site that is dropped once read. Nothing is
// compared: only the import is measured.
export const importMs = ({ transformer, reimport, wordpress, work }) => async (importer, capture) => {
  const dir = fs.mkdtempSync(path.join(work, 'import-cpu-')), site = path.join(dir, 'site');
  try {
    const [gate, ...rest] = reimportRun(transformer, { capture, ssi_zip: reimport.ssi_zip, studio: reimport.studio }, site, importer);
    const { env } = rest.pop();
    const result = await running('bash', [gate, ...rest], { env: { ...env, IMPORT_LOOP_WP_VERSION: wordpress, IMPORT_LOOP_IMPORT_ONLY: '1' } });
    if (result.status !== 0) throw new Error(`reimport.sh: ${String(result.stderr || result.stdout).trim().slice(-300)}`);
    const ms = siteImportTime(site)?.cpu_ms_per_page;
    if (!(ms > 0)) throw new Error('the import recorded no CPU time');
    return ms;
  } finally {
    if (fs.existsSync(site)) deleteSite(site);
    fs.rmSync(dir, { recursive: true, force: true });
  }
};

// { ratio, pairs }: the head's fastest run over the base's on one input. The
// side that runs first alternates. After `min` pairs, slow inputs stop at the
// time budget, and any stop once the ratio is at most `settled`, when given.
export async function pairedCpu({ base, head, input, compile = compileMs, pairs = PAIRS }) {
  const ms = { base: [], head: [] }, start = Date.now();
  const ratio = () => Math.min(...ms.head) / Math.min(...ms.base);
  let n = 0;
  for (; n < pairs.max && (n < pairs.min || (Date.now() - start < pairs.budgetMs && !(ratio() <= pairs.settled))); n++) {
    for (const side of n % 2 ? ['head', 'base'] : ['base', 'head']) ms[side].push(await compile(side === 'head' ? head : base, input));
  }
  return { ratio: ratio(), pairs: n };
}
