// Stands in for the WP Codebox command while a design is scored: runs the
// recipe with a preview lease, presses the controls while the import is still
// up, releases it, and hands back WP Codebox's own result.
//
//   node press-controls.mjs <wp-codebox> <original folder> <result.json> recipe-run …
import { spawn } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { wpCodeboxCommand } from './recipe.mjs';

const HOLD_SECONDS = 1200;
const here = path.dirname(fileURLToPath(import.meta.url));
const [bin, folder, out, ...args] = process.argv.slice(2);
const { command, args: prefix } = wpCodeboxCommand(bin);
const run = (argv, options = {}) => new Promise((resolve) => {
  const child = spawn(command, [...prefix, ...argv], { stdio: ['ignore', 'pipe', 'inherit'], ...options });
  let stdout = '';
  child.stdout.on('data', (data) => { stdout += data; });
  child.on('close', (status) => resolve({ status, stdout }));
});
const json = (text) => { try { return JSON.parse(text); } catch { return null; } };
const alive = (pid) => { try { process.kill(pid, 0); return true; } catch { return false; } };

if (args[0] !== 'recipe-run') {
  const { status, stdout } = await run(args);
  process.stdout.write(stdout);
  process.exit(status ?? 1);
}
// The caller stops a run that says nothing for long.
const heartbeat = setInterval(() => process.stderr.write('press-controls: working\n'), 20_000);
const { stdout } = await run([...args, '--preview-lease', '--preview-hold-seconds', String(HOLD_SECONDS)]);
const lease = json(stdout);
const url = lease?.preview?.localUrl ?? lease?.preview?.url;
if (lease?.status === 'available' && url) {
  // Not spawnSync: it would stop the heartbeat, and a page with many buttons takes minutes.
  await new Promise((resolve) => {
    const press = spawn(process.execPath, [path.join(here, '../../import-loop/upload.mjs'), 'serve', folder, process.execPath, path.join(here, '../score-controls.mjs'), '--source', '{origin}', '--import', url, '--out', out], { stdio: ['ignore', 'inherit', 'inherit'] });
    const late = setTimeout(() => press.kill(), (HOLD_SECONDS - 60) * 1000);
    press.on('close', () => { clearTimeout(late); resolve(); });
  });
}
if (lease?.leaseFile) {
  if (lease.status === 'available') await run(['preview-lease', 'release', '--lease-file', lease.leaseFile, '--json']);
  while (lease.pid && alive(lease.pid)) await new Promise((resolve) => setTimeout(resolve, 500));
}
clearInterval(heartbeat);
if (!existsSync(out)) writeFileSync(out, JSON.stringify({ error: `the import did not stay up: ${lease?.error?.message ?? lease?.status ?? 'no lease'}` }));
// WP Codebox writes its result to --output when the caller names one.
const read = (file) => { try { return readFileSync(file, 'utf8'); } catch { return ''; } };
const result = [args[args.indexOf('--output') + 1], lease?.outputFile].map((file) => file ? read(file) : '').find((text) => json(text)) ?? '';
process.stdout.write(result || stdout);
process.exit(json(result)?.success ? 0 : 1);
