import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { settingRegressions } from './corpus-metrics.mjs';
import { running } from './lib.mjs';
import { captureIdentity } from './corpus.mjs';

const driver = fileURLToPath(new URL('./gates/compile-palette.php', import.meta.url));

function captures(root) {
  const manifest = path.join(root, '.palette-captures.json');
  return fs.existsSync(manifest) ? JSON.parse(fs.readFileSync(manifest, 'utf8')) : {};
}

export function compiledCaptureIdentity(root, site) {
  const relative = captures(root)[site];
  return relative ? captureIdentity(path.resolve(root, relative)) : null;
}

export async function compareCaptureSettings(root, base, head, signal) {
  const results = [];
  for (const [site, relative] of Object.entries(captures(root))) {
    if (!/^site-[a-f0-9]{12}$/.test(site)) throw new Error('Invalid palette capture site ID');
    const capture = path.resolve(root, relative);
    if (!capture.startsWith(root + path.sep)) throw new Error('Palette capture path must be inside the corpus');
    if (!fs.existsSync(path.join(capture, 'capture-receipt.json')) || !fs.statSync(path.join(capture, 'website'), { throwIfNoEntry: false })?.isDirectory()) {
      results.push({ site, unmeasured: 'not measured: missing compile capture' });
      continue;
    }
    // The reproduction took 9m20s on the corpus host. Allow it 50% headroom.
    const timeout = AbortSignal.timeout(site === 'site-7c2620f574ba' ? 840_000 : 180_000);
    const budget = signal ? AbortSignal.any([signal, timeout]) : timeout;
    const measure = async (engine) => {
      const transformer = fs.existsSync(path.join(engine, 'php-transformer.php')) ? engine : path.join(engine, 'php-transformer');
      const run = await running('php', ['-d', 'memory_limit=1536M', driver, transformer, capture], {}, budget);
      if (run?.status !== 0) throw new Error('compile failed');
      return JSON.parse(run.stdout);
    };
    const identity = captureIdentity(capture);
    const [before, after] = await Promise.allSettled([measure(base), measure(head)]);
    signal?.throwIfAborted();
    if (before.status === 'fulfilled' && after.status === 'fulfilled') {
      results.push({ site, capture: identity, before: before.value, after: after.value, cells: settingRegressions(before.value, after.value) });
    } else {
      results.push({ site, unmeasured: `not measured: compile ${timeout.aborted ? 'timed out' : 'failed'}` });
    }
  }
  return results;
}
