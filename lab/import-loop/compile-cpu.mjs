// A head's compile CPU against trunk's under the same load (SSI#4041).
//
// CPU time for one input varies by over 30% between two runs on a loaded
// machine, so a head measured now and a baseline recorded earlier can differ
// past the noise floor with no code change. Compiling the kept import artifact
// with trunk and with the head in alternating pairs puts both under one load.
// Load only adds time, so each side's fastest compile is its own cost: on 17
// trunk-against-trunk pairs from a loaded Lab, that ratio stays within the 10%
// noise floor where the pairs' median does not.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { running } from './lib.mjs';

const SCRIPT = path.join(path.dirname(fileURLToPath(import.meta.url)), 'compile-cpu.php');
export const PAIRS = { max: 15, min: 7, budgetMs: 5 * 60_000 };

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

// { ratio, pairs }: the head's fastest compile over trunk's. The side that
// compiles first alternates. Slow artifacts stop at the time budget, after
// `min` pairs.
export async function pairedCpu({ trunk, head, run, compile = compileMs, pairs = PAIRS }) {
  const ms = { trunk: [], head: [] }, start = Date.now();
  let n = 0;
  for (; n < pairs.max && (n < pairs.min || Date.now() - start < pairs.budgetMs); n++) {
    for (const side of n % 2 ? ['head', 'trunk'] : ['trunk', 'head']) ms[side].push(await compile(side === 'head' ? head : trunk, run));
  }
  return { ratio: Math.min(...ms.head) / Math.min(...ms.trunk), pairs: n };
}
