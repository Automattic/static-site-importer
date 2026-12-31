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
// untouched for `maxAgeDays` (old passes, corpus snapshots),
// except the long-lived roots (PROTECTED), the scoreboards, status pages, import ledgers
// and chain definitions (run.sh: Homeboy reads one again for every next pass),
// and any entry holding a site Studio reports running. Before an entry goes,
// every Studio site registered under it is deleted from Studio, so no stale
// registration outlives its files.
//
// Removing any of this leaves the modification times of the directories it was
// in as they were (quietly): they are how the backstop tells when a pass was
// last used, and pruning is not use.
//
// <runs>/corpus-pr changes on every corpus-pr.mjs run, so its children expire
// one at a time (expireCorpusWork): replay output after REPLAY_MAX_AGE_DAYS,
// the trees runs reuse after `maxAgeDays`. A run may be using them meanwhile, so
// it claims each before use (claimWork), and a claimed one is never removed.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { clientCacheDir } from './client-cache.mjs';
import { withLock } from './lock.mjs';
import { RECORDS, expireRecords } from './finding-record.mjs';
import { SITE_SECRET } from './public-text.mjs';
import { sourceObservationsDir } from './source-observations.mjs';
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

// Runs `remove`, which deletes something directly in `dir`, and puts back the
// directory's modification time. A file another process adds meanwhile still
// shows the directory as used: `touched` reads its own time. A time that cannot
// be put back only keeps the pass longer.
function quietly(dir, remove) {
  const stat = fs.statSync(dir, { throwIfNoEntry: false });
  remove();
  if (stat) try { fs.utimesSync(dir, stat.atimeMs / 1000, stat.mtimeMs / 1000); } catch {}
}
const removeQuietly = (target) => quietly(path.dirname(target), () => fs.rmSync(target, { recursive: true, force: true }));

// Removes everything under `dir` but the `keep` files (relative paths), which
// are left in place, unwritten. Returns whether it removed anything.
function pruneTo(dir, keep) {
  let removed = false, children;
  // Another sweep may be pruning it too.
  try { children = fs.readdirSync(dir, { withFileTypes: true }); } catch (error) { if (error.code === 'ENOENT') return false; throw error; }
  for (const child of children) {
    if (keep.includes(child.name)) continue;
    const target = path.join(dir, child.name);
    const inside = child.isDirectory() ? keep.filter((rel) => rel.startsWith(`${child.name}/`)).map((rel) => rel.slice(child.name.length + 1)) : [];
    if (inside.length) removed = pruneTo(target, inside) || removed;
    else { removeQuietly(target); removed = true; }
  }
  return removed;
}

function pruneParityCapture(capture) {
  const keep = PARITY_RECORD.filter((rel) => fs.existsSync(path.join(capture, rel)));
  if (keep.length) return pruneTo(capture, keep);
  removeQuietly(capture);
  return true;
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

// Returns how many it pruned; one already pruned is neither written nor counted.
export function pruneGateOutputs(dir) {
  return gateOutputs(dir).filter((output) => {
    if (path.basename(output) === 'parity-capture') return pruneParityCapture(output);
    removeQuietly(output);
    return true;
  }).length;
}

export function retain(runs, slug, keep) {
  const kept = path.join(runs, `${slug}-p${keep}`, 'site');
  let removed = 0;
  for (const dir of dirs(runs)) {
    const [, owner] = path.basename(dir).match(PASS) || [];
    if (owner !== slug) continue;
    for (const site of sites(dir)) {
      if (site === kept) { stopSite(site); continue; }
      quietly(path.dirname(site), () => deleteSite(site));
      removed++;
    }
    pruneGateOutputs(dir);
  }
  return removed;
}

// Roots the loop keeps across passes: the loop checkouts, the corpus and the
// repository clones. The age backstop never removes them.
// `captures` expires per site instead: by its kept capture's last use.
// `uploads` holds staged inputs that an active or resumed workflow still names.
// `corpus-pr` expires per child instead (expireCorpusWork), and `findings` per
// record once its issues are closed (finding-record.mjs expireRecords).
export const CORPUS_WORK = 'corpus-pr';
// The secret behind the sites' public ids stays: a new one would rename every site.
export const PROTECTED = new Set(['loops', 'corpus', 'clones', 'captures', 'uploads', CORPUS_WORK, RECORDS, SITE_SECRET]);
const RECORD = /-(scoreboard\.jsonl|status\.md|imports\.jsonl|loop\.json)$/;
export const DEFAULT_MAX_AGE_DAYS = 7;
// Replay output is failure evidence to read soon after its run, and one run can
// keep 18 GB. A shorter `maxAgeDays` applies to it too.
export const REPLAY_MAX_AGE_DAYS = 2;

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

// Claims: how a corpus-pr run and a sweep in another process agree on a child
// of the work directory, without either waiting on a lock its holder left.
// Each process writes only files of its own under <work>/.claims, whole
// (rename), and each writes its own before it reads the other's:
// - a run records the path in its `held-*` file, then waits out any
//   `condemned-*` file naming it;
// - a sweep writes a `condemned-*` file for the path, then withdraws if any
//   `held-*` file names it.
// So at least one sees the other, and a run never uses a tree a sweep is about
// to remove. A file whose process has exited counts for nothing.
const CLAIMS = '.claims';
const TRASH = '.expired-';
const alive = (pid) => { try { process.kill(pid, 0); return true; } catch (error) { return error.code !== 'ESRCH'; } };
const pause = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);
const claimFile = (work, kind) => path.join(work, CLAIMS, `${kind}-${process.pid}-${crypto.randomUUID()}.json`);

function writeClaim(file, paths) {
  const partial = path.join(path.dirname(file), `.${path.basename(file)}`);
  fs.mkdirSync(path.dirname(file), { recursive: true });
  fs.writeFileSync(partial, JSON.stringify({ pid: process.pid, paths }));
  fs.renameSync(partial, file);
}

// The live `kind` file naming `rel`, or null. A file that cannot be read names
// everything: what its process uses is unknown.
function claimOn(work, kind, rel) {
  let names;
  try { names = fs.readdirSync(path.join(work, CLAIMS)); } catch (error) { if (error.code === 'ENOENT') return null; throw error; }
  return names.filter((name) => name.startsWith(`${kind}-`)).map((name) => path.join(work, CLAIMS, name)).find((file) => {
    let claim;
    try { claim = JSON.parse(fs.readFileSync(file, 'utf8')); } catch (error) { return error.code !== 'ENOENT'; }
    if (!Number.isInteger(claim?.pid) || claim.pid <= 0 || !Array.isArray(claim.paths)) return true;
    if (!alive(claim.pid)) { fs.rmSync(file, { force: true }); return false; }
    return claim.paths.includes(rel);
  }) || null;
}

// A run's claims on children of `work`, kept until the process exits. Call
// hold(dir) before looking whether `dir` exists: it returns once no sweep is
// removing it, and marks an existing one as used now, so a tree expires by its
// last use rather than its creation.
export function claimWork(work, { timeoutMs = 10 * 60_000 } = {}) {
  const file = claimFile(work, 'held');
  const paths = [];
  const release = () => fs.rmSync(file, { force: true });
  process.once('exit', release);
  return {
    hold(dir) {
      const rel = path.relative(work, dir);
      paths.push(rel);
      writeClaim(file, paths);
      const deadline = Date.now() + timeoutMs;
      for (let by; (by = claimOn(work, 'condemned', rel)); pause(50)) if (Date.now() > deadline) throw new Error(`corpus_work_condemned: ${dir} is being removed by the sweep recorded in ${by}`);
      const now = new Date();
      try { fs.utimesSync(dir, now, now); } catch (error) { if (error.code !== 'ENOENT') throw error; }
      return dir;
    },
    release() { process.off('exit', release); release(); },
  };
}

// Removes work/<rel> unless a run holds it, it changed since `cutoff`, or it
// holds a site that Studio reports running or cannot be asked about. It leaves
// its path in one rename, so a run finds a whole tree there or none.
// `registered`: Studio's sites when the sweep began, or null.
function removeWork(work, rel, cutoff, registered) {
  const entry = path.join(work, rel);
  if (touched(entry, cutoff)) return false;
  const condemned = claimFile(work, 'condemned');
  try {
    writeClaim(condemned, [rel]);
    if (claimOn(work, 'held', rel)) return false;
    // A run may have used it, or another sweep replaced it, before this one condemned it.
    if (!fs.existsSync(entry) || touched(entry, cutoff)) return false;
    const at = [path.resolve(entry), real(entry)];
    // Asked again per entry: removing the ones before it can take minutes.
    if (holdsSite(entry) || registered?.some((site) => under(at, site.path))) {
      const known = listSites();
      if (!known) return false;
      const inside = known.filter((site) => under(at, site.path));
      if (inside.some((site) => site.running)) return false;
      for (const site of inside) deleteSite(site.path);
    }
    const trash = path.join(work, `${TRASH}${crypto.randomUUID()}`);
    try { fs.renameSync(entry, trash); } catch (error) { if (error.code === 'ENOENT') return false; throw error; }
    return true;
  } finally { fs.rmSync(condemned, { force: true }); }
}

// Expires the children of <runs>/corpus-pr one at a time: replay-* output after
// `replayDays`, and after `days` the client baselines and trees runs reuse
// (trunk-*, importer-*, each of heads/*). The newest trunk and importer trees stay, since the next run
// most likely reuses them. Anything else there is not known to be disposable
// and stays.
export function expireCorpusWork(runs, days = maxAgeDays(), replayDays = Math.min(days, REPLAY_MAX_AGE_DAYS)) {
  const work = path.join(runs, CORPUS_WORK);
  const cutoff = (age) => Date.now() - age * 86400e3;
  const children = dirs(work).map((dir) => path.basename(dir));
  const older = (prefix) => {
    const trees = children.filter((name) => name.startsWith(prefix)).map((name) => [name, fs.lstatSync(path.join(work, name), { throwIfNoEntry: false })?.mtimeMs ?? 0]);
    return trees.sort((a, b) => b[1] - a[1]).slice(1).map(([name]) => name);
  };
  const registered = children.length ? listSites() : null;
  const expired = [
    ...children.filter((name) => name.startsWith('replay-')).map((name) => [name, cutoff(replayDays)]),
    ...[...older('trunk-'), ...older('importer-'), ...children.filter((name) => name.startsWith('client-base-')),
      ...dirs(path.join(work, 'heads')).map((dir) => path.join('heads', path.basename(dir)))].map((name) => [name, cutoff(days)]),
  ].filter(([rel, before]) => {
    const removed = removeWork(work, rel, before, registered);
    if (removed) emptyTrash(work);
    return removed;
  }).map(([rel]) => path.join(CORPUS_WORK, rel));
  emptyTrash(work);
  return expired;
}

// What removeWork renamed away, an interrupted sweep's included. Nothing reads
// it, and another sweep may be deleting it too: what fails is left for the next.
function emptyTrash(work) {
  for (const dir of dirs(work)) if (path.basename(dir).startsWith(TRASH)) try { fs.rmSync(dir, { recursive: true, force: true }); } catch {}
}

// Removes the shared source observations (source-observations.mjs) no compare
// has used for `days`, with what an interrupted write left. The client does not
// mark a reused entry, so last use is the later of its access and modification
// times: relatime records an access once a day, and without access times an
// entry goes `days` after it was stored and the next compare stores it again.
// A compare that loses an entry to this renders that source. Returns the count.
export function expireSourceObservations(days = maxAgeDays(), dir = sourceObservationsDir()) {
  const cutoff = Date.now() - days * 86400e3;
  let names;
  try { names = fs.readdirSync(dir); } catch { return 0; }
  return names.filter((name) => {
    const file = path.join(dir, name), stat = fs.lstatSync(file, { throwIfNoEntry: false });
    if (!stat?.isFile() || Math.max(stat.atimeMs, stat.mtimeMs) > cutoff) return false;
    fs.rmSync(file, { force: true });
    return true;
  }).length;
}

// Cache hits refresh the archive's mtime; interrupted downloads age out too.
// Do not wait for active downloads. Recheck the age under their lock.
export function expireClientPackages(days = maxAgeDays(), dir = clientCacheDir()) {
  const cutoff = Date.now() - days * 86400e3;
  let names;
  try { names = fs.readdirSync(dir); } catch { return; }
  for (const name of names) {
    if (!/^[a-f0-9]{64}\.tgz(?:\.part)?$/.test(name)) continue;
    const file = path.join(dir, name);
    if (touched(file, cutoff)) continue;
    try {
      withLock(`${file.replace(/\.part$/, '')}.lock`, () => {
        if (!touched(file, cutoff)) fs.rmSync(file, { force: true });
      }, { wait: false });
    } catch {} // An unavailable cache should not interrupt scoring.
  }
}

export function sweep(runs, staleDays = 2, ageDays = maxAgeDays(), gh = undefined) {
  const cutoff = Date.now() - staleDays * 86400e3;
  const stale = fs.readdirSync(runs).filter((name) => name.endsWith('-scoreboard.jsonl')).flatMap((name) => {
    const board = path.join(runs, name);
    if (fs.statSync(board).mtimeMs > cutoff) return [];
    const slug = name.replace(/-scoreboard\.jsonl$/, '');
    const last = fs.readFileSync(board, 'utf8').trim().split('\n').filter(Boolean).map((line) => JSON.parse(line)).at(-1);
    return [{ slug, removed: retain(runs, slug, last?.iteration ?? 0) }];
  });
  return { stale, expired: [...expire(runs, ageDays), ...expireCorpusWork(runs, ageDays), ...expireRecords(runs, ageDays, gh)] };
}
