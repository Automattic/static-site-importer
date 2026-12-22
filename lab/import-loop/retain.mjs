// Retention: a pass's WordPress sites are working state, not evidence. Every
// re-import (the pass site, triage's trunk site, each head checked) is a Studio
// site of about 300 MB with its own server. Once a slug's pass is scored,
// nothing reads them again: the next pass re-imports from the capture, and
// Cooks carry their own copies. retain() stops every site the slug's passes
// made and drops them from Studio and the disk, keeping only the scored pass's
// own site, stopped, as the latest result to inspect. Findings,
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
// except the long-lived roots (PROTECTED), the scoreboards, status pages and import ledgers,
// and any entry holding a site Studio reports running. Before an entry goes,
// every Studio site registered under it is deleted from Studio, so no stale
// registration outlives its files.
import fs from 'node:fs';
import path from 'node:path';
import { deleteSite, listSites, stopSite } from './studio.mjs';

const PASS = /^(.+)-p(\d+)(-.*)?$/;
const dirs = (dir) => { try { return fs.readdirSync(dir, { withFileTypes: true }).filter((d) => d.isDirectory()).map((d) => path.join(dir, d.name)); } catch { return []; } };

// Every re-imported site under one pass directory: <pass>/site,
// <pass>-triage/trunk-site, and <…>/heads/<head>-site at any depth.
function sites(dir) {
  const found = [];
  const walk = (d, depth) => {
    for (const child of dirs(d)) {
      if (/(^|-)site$/.test(path.basename(child)) && fs.existsSync(path.join(child, 'wp-config.php'))) found.push(child);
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
// Symlinks are not followed: a linked capture is not this pass's to prune.
export function gateOutputs(dir) {
  return dirs(dir).flatMap((child) => {
    const name = path.basename(child);
    if (name === 'parity-capture' || (name === 'source' && /-checks-/.test(path.basename(dir)))) return [child];
    return fs.existsSync(path.join(child, 'wp-config.php')) ? [] : gateOutputs(child);
  });
}

export function pruneGateOutputs(dir) {
  const outputs = gateOutputs(dir);
  for (const output of outputs) {
    if (path.basename(output) === 'parity-capture') pruneParityCapture(output);
    else fs.rmSync(output, { recursive: true, force: true });
  }
  return outputs.length;
}

export function retain(runs, slug, keep) {
  const kept = path.join(runs, `${slug}-p${keep}`, 'site');
  let removed = 0;
  for (const dir of dirs(runs)) {
    const [, owner] = path.basename(dir).match(PASS) || [];
    if (owner !== slug) continue;
    for (const site of sites(dir)) {
      if (site === kept) { stopSite(site); continue; }
      deleteSite(site);
      removed++;
    }
    pruneGateOutputs(dir);
  }
  return removed;
}

// Roots the loop keeps across passes: the loop checkouts, the corpus and the
// repository clones. The age backstop never removes them.
// `captures` expires per site instead: by its kept capture's last use.
export const PROTECTED = new Set(['loops', 'corpus', 'clones', 'captures']);
const RECORD = /-(scoreboard\.jsonl|status\.md|imports\.jsonl)$/;
export const DEFAULT_MAX_AGE_DAYS = 7;

// LOOP_RUNS_MAX_AGE_DAYS (or score.mjs --max-age-days, from loop.json's
// runs_max_age_days) overrides the backstop; anything but a positive number
// keeps the default.
export function maxAgeDays(value = process.env.LOOP_RUNS_MAX_AGE_DAYS) {
  const days = Number(value);
  return value !== undefined && value !== '' && Number.isFinite(days) && days > 0 ? days : DEFAULT_MAX_AGE_DAYS;
}

const real = (p) => { try { return fs.realpathSync(p); } catch { return path.resolve(p); } };
// Whether a Studio site path lies under a runs entry, compared as given and resolved.
const within = (entry, site) => site === entry || site.startsWith(entry + path.sep);
const under = (entries, site) => entries.some((entry) => [path.resolve(site), real(site)].some((p) => within(entry, p)));

// Whether anything under `entry` changed since `cutoff`. Symlinks are not
// followed: a linked capture is not this run's.
function touched(entry, cutoff) {
  let stat;
  try { stat = fs.lstatSync(entry); } catch { return false; }
  if (stat.mtimeMs > cutoff) return true;
  if (!stat.isDirectory()) return false;
  let children;
  try { children = fs.readdirSync(entry); } catch { return true; }
  return children.some((name) => touched(path.join(entry, name), cutoff));
}

// Whether `entry` holds a WordPress site at any depth (symlinks not followed).
function holdsSite(entry) {
  try { if (fs.existsSync(path.join(entry, 'wp-config.php'))) return true; } catch {}
  return dirs(entry).some(holdsSite);
}

// Removes the top-level entries of `runs` untouched for `days`. Liveness comes
// from Studio: an entry holding a site Studio reports running is in use. When
// Studio cannot be asked, an entry holding any site is kept. Every Studio site
// registered under a removed entry is deleted from Studio first.
export function expire(runs, days = maxAgeDays()) {
  const cutoff = Date.now() - days * 86400e3;
  const known = listSites();
  const at = (name) => [path.resolve(runs, name), path.join(real(runs), name)];
  const captures = dirs(path.join(runs, 'captures')).map((dir) => path.join('captures', path.basename(dir)));
  return [...fs.readdirSync(runs).filter((name) => !PROTECTED.has(name) && !RECORD.test(name)), ...captures].filter((name) => {
    const entry = path.join(runs, name);
    if (touched(entry, cutoff)) return false;
    if (!known) return !holdsSite(entry);
    return !known.some((site) => site.running && under(at(name), site.path));
  }).map((name) => {
    for (const site of known || []) if (under(at(name), site.path)) deleteSite(site.path);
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
