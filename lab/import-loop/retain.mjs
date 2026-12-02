// Retention: a pass's WordPress sites are working state, not evidence. Every
// re-import (the pass site, triage's trunk site, each head checked) is a full
// WordPress copy of about 300 MB served by its own `php -S`. Once a slug's pass
// is scored, nothing reads them again: the next pass re-imports from the
// capture, and Cooks carry their own copies. retain() stops every server the
// slug's passes started and removes their sites, keeping only the scored
// pass's own site, stopped, as the latest result to inspect. Findings,
// triage, confirm verdicts, prompts and logs stay: they are small and they are
// the record.
//
// Gate outputs are working state too. Each check (gates/accept.mjs, under a
// `<head>-checks-<sig>` directory) holds its source tree and every evaluation
// holds a parity-capture: the capture copied for compare to write into, about
// 300 MB each. retain() removes every check's source and every parity-capture
// under the slug's pass directories, keeping only the small files triage reads
// back (PARITY_RECORD). acceptance.json, findings.json, compare.log,
// confirm.json, triage.json, prompts and logs stay.
//
// sweep() applies the same to every slug whose scoreboard has not moved for
// `staleDays`: a chain that was cancelled or crashed never scores its last pass.
// Then an age backstop removes every top-level entry of the runs directory
// untouched for `maxAgeDays` (old passes, bisect caches, corpus snapshots),
// except the long-lived roots (PROTECTED), the scoreboards and status pages,
// and any entry a live server still serves.
import fs from 'node:fs';
import path from 'node:path';

const PASS = /^(.+)-p(\d+)(-.*)?$/;
const dirs = (dir) => { try { return fs.readdirSync(dir, { withFileTypes: true }).filter((d) => d.isDirectory()).map((d) => path.join(dir, d.name)); } catch { return []; } };

// Each site's server leads its own process group (reimport.sh starts it under
// setsid), with PHP_CLI_SERVER_WORKERS workers: stop the whole group.
export function stopServer(site) {
  try { process.kill(-Number(fs.readFileSync(path.join(site, '.server.pid'), 'utf8')), 'SIGTERM'); } catch {}
}

// Every re-imported site under one pass directory: <pass>/site,
// <pass>-triage/trunk-site, and <…>/heads/<head>-site at any depth.
function sites(dir) {
  const found = [];
  const walk = (d, depth) => {
    for (const child of dirs(d)) {
      if (fs.existsSync(path.join(child, '.server.pid')) || /(^|-)site$/.test(path.basename(child)) && fs.existsSync(path.join(child, 'wp-config.php'))) found.push(child);
      else if (depth < 4) walk(child, depth + 1);
    }
  };
  walk(dir, 0);
  return found;
}

// What triage reads back from an evaluation's parity-capture (triage.mjs).
export const PARITY_RECORD = ['compare/materialization/report.json'];

function pruneParityCapture(capture) {
  const kept = PARITY_RECORD.map((rel) => [rel, path.join(capture, rel)]).filter(([, file]) => fs.existsSync(file)).map(([rel, file]) => [rel, fs.readFileSync(file)]);
  fs.rmSync(capture, { recursive: true, force: true });
  for (const [rel, bytes] of kept) {
    fs.mkdirSync(path.dirname(path.join(capture, rel)), { recursive: true });
    fs.writeFileSync(path.join(capture, rel), bytes);
  }
}

// Bulky, reconstructable gate outputs under one pass directory: each check's
// source tree and every parity-capture, at any depth (never inside a site).
export function pruneGateOutputs(dir) {
  let pruned = 0;
  const walk = (d) => {
    for (const child of dirs(d)) {
      const name = path.basename(child);
      if (name === 'parity-capture') { pruneParityCapture(child); pruned++; continue; }
      if (name === 'source' && /-checks-/.test(path.basename(d))) { fs.rmSync(child, { recursive: true, force: true }); pruned++; continue; }
      if (fs.existsSync(path.join(child, 'wp-config.php')) || fs.existsSync(path.join(child, '.server.pid'))) continue;
      walk(child);
    }
  };
  walk(dir);
  return pruned;
}

export function retain(runs, slug, keep) {
  const kept = path.join(runs, `${slug}-p${keep}`, 'site');
  let removed = 0;
  for (const dir of dirs(runs)) {
    const [, owner] = path.basename(dir).match(PASS) || [];
    if (owner !== slug) continue;
    for (const site of sites(dir)) {
      stopServer(site);
      if (site === kept) continue;
      fs.rmSync(site, { recursive: true, force: true });
      removed++;
    }
    pruneGateOutputs(dir);
  }
  return removed;
}

// Roots the loop keeps across passes: the loop checkouts, the corpus and the
// repository clones. The age backstop never removes them.
export const PROTECTED = new Set(['loops', 'corpus', 'clones']);
const RECORD = /-(scoreboard\.jsonl|status\.md)$/;
export const DEFAULT_MAX_AGE_DAYS = 7;

// LOOP_RUNS_MAX_AGE_DAYS (or score.mjs --max-age-days, from loop.json's
// runs_max_age_days) overrides the backstop; anything but a positive number
// keeps the default.
export function maxAgeDays(value = process.env.LOOP_RUNS_MAX_AGE_DAYS) {
  const days = Number(value);
  return value !== undefined && value !== '' && Number.isFinite(days) && days > 0 ? days : DEFAULT_MAX_AGE_DAYS;
}

const groupAlive = (pidFile) => {
  const pid = Number(fs.readFileSync(pidFile, 'utf8').trim());
  if (!Number.isInteger(pid) || pid <= 0) return false;
  try { process.kill(-pid, 0); return true; } catch (error) { return error.code === 'EPERM'; }
};

// Whether anything under `entry` changed since `cutoff` or a server it holds is
// still alive. Symlinks are not followed: a linked capture is not this run's.
function inUse(entry, cutoff) {
  let stat;
  try { stat = fs.lstatSync(entry); } catch { return false; }
  if (stat.mtimeMs > cutoff) return true;
  if (!stat.isDirectory()) return false;
  let children;
  try { children = fs.readdirSync(entry); } catch { return true; }
  for (const name of children) {
    const child = path.join(entry, name);
    if (name === '.server.pid') { try { if (groupAlive(child)) return true; } catch {} }
    if (inUse(child, cutoff)) return true;
  }
  return false;
}

// Removes the top-level entries of `runs` untouched for `days`.
export function expire(runs, days = maxAgeDays()) {
  const cutoff = Date.now() - days * 86400e3;
  return fs.readdirSync(runs).filter((name) => !PROTECTED.has(name) && !RECORD.test(name)).filter((name) => !inUse(path.join(runs, name), cutoff)).map((name) => {
    fs.rmSync(path.join(runs, name), { recursive: true, force: true });
    return name;
  });
}

export function sweep(runs, staleDays = 2, ageDays = maxAgeDays()) {
  const cutoff = Date.now() - staleDays * 86400e3;
  const stale = fs.readdirSync(runs).filter((name) => name.endsWith('-scoreboard.jsonl')).flatMap((name) => {
    const board = path.join(runs, name);
    if (fs.statSync(board).mtimeMs > cutoff) return [];
    const slug = name.replace(/-scoreboard\.jsonl$/, '');
    const last = fs.readFileSync(board, 'utf8').trim().split('\n').filter(Boolean).map((line) => JSON.parse(line)).at(-1);
    return [{ slug, removed: retain(runs, slug, last?.iteration ?? 0) }];
  });
  return { stale, expired: expire(runs, ageDays) };
}
