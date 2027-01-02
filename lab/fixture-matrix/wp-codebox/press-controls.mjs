// Stands in for the WP Codebox command while a design is scored: runs the
// recipe with a preview lease, presses the controls and tests editing while the
// import is still up, then releases it and hands back WP Codebox's own result.
//
//   node press-controls.mjs <wp-codebox> <original folder> <result.json> <editing.json> recipe-run …
import { spawn } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { wpCodeboxCommand } from './recipe.mjs';
import { EDITING_LIMIT_MS, EDITING_TIMEOUT, unmeasuredEditing } from '../editing-results.mjs';

const HOLD_SECONDS = 1200 + EDITING_LIMIT_MS / 1000;
const errorLine = (message) => String(message).split('\n')[0].slice(0, 300);
const here = path.dirname(fileURLToPath(import.meta.url));
const [bin, folder, out, editing, ...args] = process.argv.slice(2);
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
    const late = setTimeout(() => press.kill(), HOLD_SECONDS * 1000 - EDITING_LIMIT_MS - 60_000);
    press.on('error', () => { clearTimeout(late); resolve(); });
    press.on('close', () => { clearTimeout(late); resolve(); });
  });
  // Matrix recovery can call the wrapper again for the same design. Never
  // restart the editing budget or replace a completed measurement.
  if (!existsSync(editing)) await measureEditing(url);
}

async function measureEditing(url) {
  const outcome = await new Promise((resolve) => {
    const child = spawn(process.execPath, [path.join(here, '../score-editing.mjs'), url, editing], { stdio: ['ignore', 'inherit', 'inherit'], detached: true });
    let expired = false;
    const timer = setTimeout(() => {
      expired = true;
      try { process.kill(-child.pid, 'SIGKILL'); } catch (error) { if (error.code !== 'ESRCH') throw error; }
    }, EDITING_LIMIT_MS);
    child.on('error', (error) => { clearTimeout(timer); resolve({ error: errorLine(error.message) }); });
    child.on('close', (code, signal) => {
      clearTimeout(timer);
      resolve(expired ? { expired } : { error: code === 0 ? null : `The editing checker stopped (${signal ?? `exit ${code}`}).` });
    });
  });
  if (outcome.expired || outcome.error || !existsSync(editing)) {
    const reason = outcome.expired ? EDITING_TIMEOUT : outcome.error ?? 'The editing checker exited without a result.';
    const results = existsSync(editing) ? JSON.parse(readFileSync(editing, 'utf8')) : unmeasuredEditing(reason);
    for (const item of [results.heading, results.paragraph, results.link, ...results.pictures, results.unchanged_save]) {
      if (item.reason === EDITING_TIMEOUT) item.reason = reason;
    }
    if (outcome.expired) results.timed_out = true;
    writeFileSync(editing, JSON.stringify(results));
  }
}
if (lease?.leaseFile) {
  if (lease.status === 'available') await run(['preview-lease', 'release', '--lease-file', lease.leaseFile, '--json']);
  const deadline = Date.now() + 30_000;
  while (Date.now() < deadline && lease.pid && alive(lease.pid)) await new Promise((resolve) => setTimeout(resolve, 500));
}
clearInterval(heartbeat);
if (!existsSync(out)) writeFileSync(out, JSON.stringify({ error: `the import did not stay up: ${lease?.error?.message ?? lease?.status ?? 'no lease'}` }));
if (!existsSync(editing)) {
  const detail = errorLine(lease?.error?.message ?? lease?.status ?? 'no preview lease');
  writeFileSync(editing, JSON.stringify(unmeasuredEditing(`The import did not stay up for editing: ${detail}`)));
}
// WP Codebox writes its result to --output when the caller names one.
const read = (file) => { try { return readFileSync(file, 'utf8'); } catch { return ''; } };
const result = [args[args.indexOf('--output') + 1], lease?.outputFile].map((file) => file ? read(file) : '').find((text) => json(text)) ?? '';
process.stdout.write(result || stdout);
process.exit(json(result)?.success ? 0 : 1);
