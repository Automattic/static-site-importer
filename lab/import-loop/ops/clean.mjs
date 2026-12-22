#!/usr/bin/env node
// Clean up a by-hand loop root (docs/lab/import-loop.md, step 10): the
// directory, such as /tmp/loop, that holds by-hand sites, captures and
// evaluations.
//
//   node lab/import-loop/ops/clean.mjs <root> [--apply] [--age-days <n>]
//     [--keep <path under root>]... [--studio <executable>]
//
// Dry run unless --apply. By-hand sites live in the operator's own Studio, so
// this calls their `studio`, never studio.sh (the loop's private Studio home).
// A stopped, registered site unchanged for --age-days is unregistered with
// `site delete --no-files` and only then removed from disk: Studio's own file
// removal would move it to the Trash. Evaluations are pruned as the automated
// loop prunes them (pruneGateOutputs). Everything else is kept, with the reason.
import { spawnSync } from 'node:child_process';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { parseArgs } from 'node:util';
import { isEntry } from '../entry.mjs';
import { gateOutputs, PARITY_RECORD, pruneGateOutputs } from '../retain.mjs';

export const DEFAULT_AGE_DAYS = 2;

const real = (p) => { try { return fs.realpathSync.native(p); } catch { return path.resolve(p); } };
const within = (dir, p) => p === dir || p.startsWith(dir.endsWith(path.sep) ? dir : dir + path.sep);
const overlap = (a, b) => within(a, b) || within(b, a);
const has = (dir, name) => fs.lstatSync(path.join(dir, name), { throwIfNoEntry: false }) !== undefined;
// A checkout, a linked worktree (`.git` is a file) or a bare repository.
const isGit = (dir) => has(dir, '.git') || ['HEAD', 'objects', 'refs'].every((name) => has(dir, name));
// Studio writes wp-config.php on a site's first start; before that it has only core.
const isSite = (dir) => has(dir, 'wp-config.php') || ['wp-load.php', 'wp-includes'].every((name) => has(dir, name));
const isSource = (dir) => /-source$/.test(path.basename(dir));
const holdsReceipt = (dir) => has(dir, 'capture-receipt.json') || fs.readdirSync(dir, { withFileTypes: true }).some((e) => e.isDirectory() && has(path.join(dir, e.name), 'capture-receipt.json'));
const isEvaluation = (dir) => /-eval$|-checks-/.test(path.basename(dir)) || has(dir, 'findings.json') || has(dir, 'acceptance.json');

// Every site in the operator's Studio, or null when it cannot be asked. Stricter
// than studio.mjs's listSites: an entry without an absolute path or a definite
// running state makes the whole list unusable, because a site read as stopped
// or missed here would be deleted.
function operatorSites(studio) {
  const listed = spawnSync(studio, ['site', 'list', '--format', 'json'], { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] });
  if (listed.error || listed.status !== 0) return null;
  const line = listed.stdout.split('\n').map((l) => l.trim()).filter((l) => l.startsWith('[')).at(-1);
  try {
    const sites = JSON.parse(line);
    if (!sites.every((s) => typeof s.path === 'string' && path.isAbsolute(s.path) && typeof s.running === 'boolean')) return null;
    return sites.map((s) => ({ given: s.path, paths: [path.resolve(s.path), real(s.path)], running: s.running }));
  } catch { return null; }
}

// The resolved root, or an error naming why it is unsafe. Directories are
// compared by identity, so another spelling of /tmp or of the home is caught.
function safeRoot(given) {
  const refuse = (why) => { throw new Error(`refusing ${given}: ${why}`); };
  const stat = fs.lstatSync(path.resolve(given), { throwIfNoEntry: false });
  if (!stat) refuse('it does not exist');
  if (stat.isSymbolicLink()) refuse('it is a symlink');
  if (!stat.isDirectory()) refuse('it is not a directory');
  const root = real(given);
  const id = (p) => { const s = fs.statSync(p); return `${s.dev}:${s.ino}`; };
  const parents = (p) => (path.dirname(p) === p ? [p] : [p, ...parents(path.dirname(p))]);
  const homes = [os.homedir(), os.userInfo().homedir];
  const shared = [...homes, ...homes.map((home) => path.join(home, 'Studio')), os.tmpdir(), '/tmp', '/var/tmp'].filter((p) => fs.existsSync(p));
  if (path.dirname(root) === path.parse(root).root || shared.flatMap((p) => parents(real(p))).some((p) => id(p) === id(root))) refuse('it is, or holds, a system, home, Studio or temporary directory; name the loop directory itself');
  if (isSource(root)) refuse('it is a frozen capture');
  for (const dir of parents(root)) {
    if (isGit(dir)) refuse(`${dir} is a Git checkout`);
    if (isSite(dir)) refuse(`${dir} is a WordPress site; name the directory that holds the sites`);
    if (has(dir, 'capture-receipt.json')) refuse(`${dir} is a frozen capture`);
  }
  return root;
}

// Everything under `dir`, symlinks not followed: a digest that changes when any
// entry does, the newest change, and the directories that need protecting.
// Throws when any of it cannot be read.
function scan(dir) {
  const hash = crypto.createHash('sha1');
  const found = { newest: 0, git: [], sites: [], sources: [] };
  const walk = (p) => {
    const stat = fs.lstatSync(p);
    hash.update(`${p}\0${stat.ino}\0${stat.mode}\0${stat.size}\0${stat.mtimeMs}\n`);
    found.newest = Math.max(found.newest, stat.mtimeMs);
    if (!stat.isDirectory()) return;
    if (isGit(p)) found.git.push(p);
    if (isSite(p)) found.sites.push(p);
    if (isSource(p)) found.sources.push(p);
    for (const name of fs.readdirSync(p).sort()) walk(path.join(p, name));
  };
  walk(dir);
  return { ...found, digest: hash.digest('hex') };
}

function diskUsage(p) {
  const stat = fs.lstatSync(p);
  return (stat.blocks ?? 0) * 512 + (stat.isDirectory() ? fs.readdirSync(p).reduce((sum, name) => sum + diskUsage(path.join(p, name)), 0) : 0);
}

// Whether a parity-capture holds only what pruning leaves behind.
const pruned = (dir, rel = '') => fs.readdirSync(dir, { withFileTypes: true }).every((e) => {
  const at = path.posix.join(rel, e.name);
  return PARITY_RECORD.includes(at) || (e.isDirectory() && PARITY_RECORD.some((record) => record.startsWith(`${at}/`)) && pruned(path.join(dir, e.name), at));
});
const bulky = (dir) => gateOutputs(dir).filter((output) => path.basename(output) !== 'parity-capture' || !pruned(output));

export function clean({ root: given, apply = false, ageDays = DEFAULT_AGE_DAYS, keep = [], studio = 'studio' }) {
  const root = safeRoot(given);
  const keeps = keep.map((name) => {
    const p = path.resolve(root, path.isAbsolute(name) ? real(name) : name);
    if (p === root || !within(root, p) || !fs.existsSync(p)) throw new Error(`--keep ${name}: nothing by that name under ${root}`);
    return p;
  });
  const cutoff = Date.now() - ageDays * 86400e3;
  const recent = `changed within ${ageDays} day(s)`;
  const registered = operatorSites(studio);
  const at = (known, dir) => (known || []).filter((s) => s.paths.includes(dir));
  const result = { root, apply, removed: [], kept: [], failed: [] };
  const keepIt = (p, why) => result.kept.push({ path: p, why });

  // Why an item must stay, or its scan when nothing says so.
  function judge({ kind, dir }, known) {
    const stay = (why) => ({ why });
    if (real(dir) !== dir || !fs.lstatSync(dir).isDirectory()) return stay('moved or replaced by a symlink');
    if (keeps.some((k) => overlap(k, dir))) return stay('named by --keep');
    if (kind === 'site') {
      if (!known) return stay('Studio could not list its sites');
      const own = at(known, dir);
      if (!own.length) return stay('a site that is not registered in this Studio');
      if (own.some((s) => s.running)) return stay('running');
      if (known.some((s) => !own.includes(s) && s.paths.some((p) => overlap(p, dir)))) return stay('overlaps another registered site');
    }
    const seen = scan(dir);
    if (kind === 'site') {
      if (!seen.sites.includes(dir)) return stay('registered in Studio but not a WordPress directory');
      if (seen.sites.length > 1) return stay('holds another WordPress site');
      if (seen.git.length) return stay(`holds a Git checkout (${seen.git[0]})`);
      if (seen.sources.some(holdsReceipt)) return stay('holds a frozen capture');
    } else {
      const outputs = bulky(dir);
      if (!outputs.length) return stay('an evaluation with nothing to prune');
      const touches = (paths) => paths.some((p) => outputs.some((output) => overlap(p, output)));
      if (touches([...seen.sites, ...(known || []).flatMap((s) => s.paths)].filter((p) => within(dir, p)))) return stay('its output holds a site');
      if (touches(seen.git)) return stay('its output holds, or is in, a Git checkout');
      if (seen.sources.some((p) => outputs.some((output) => within(p, output) || (within(output, p) && holdsReceipt(p))))) return stay('its output holds, or is in, a frozen capture');
    }
    if (seen.newest > cutoff) return stay(recent);
    return seen;
  }
  const attempt = (item, known) => { try { return judge(item, known); } catch (error) { return { why: `could not be read (${error.message})` }; } };

  // Find sites and evaluations; true when `dir` holds anything recognized. What
  // is not recognized is reported once, at the highest directory that holds
  // nothing else. `outputs` is set inside an evaluation: its gate outputs are
  // skipped and its other files are part of it.
  const items = [];
  function find(dir, outputs = null) {
    const unknown = [];
    let recognized = false;
    for (const entry of fs.readdirSync(dir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
      const p = path.join(dir, entry.name);
      if (outputs?.includes(p)) continue;
      if (!entry.isDirectory()) { unknown.push([p, entry.isSymbolicLink() ? 'a symlink; not followed' : 'not a site or an evaluation']); continue; }
      let known = true;
      try {
        if (keeps.some((k) => within(k, p))) keepIt(p, 'named by --keep');
        else if (isSource(p) || has(p, 'capture-receipt.json')) keepIt(p, 'a frozen capture');
        else if (isGit(p)) keepIt(p, 'a Git checkout');
        else if (isSite(p) || at(registered, p).length) items.push({ kind: 'site', dir: p });
        else if (!outputs && isEvaluation(p)) { items.push({ kind: 'evaluation', dir: p }); find(p, gateOutputs(p)); }
        else known = find(p, outputs);
      } catch (error) { keepIt(p, `could not be read (${error.message})`); }
      if (known) recognized = true;
      else unknown.push([p, 'not a site or an evaluation']);
    }
    if (!outputs && (recognized || dir === root)) for (const [p, why] of unknown) keepIt(p, why);
    return recognized;
  }
  find(root);
  for (const site of registered || []) {
    if (!fs.existsSync(site.given) && site.paths.some((p) => within(root, p) || within(path.resolve(given), p))) keepIt(site.given, 'registered in Studio, but its directory is missing');
  }

  // Evaluations first: removing a site nested in one would change it.
  const planned = items.sort((a, b) => a.kind.localeCompare(b.kind)).flatMap((item) => {
    const seen = attempt(item, registered);
    if (seen.why) { keepIt(item.dir, seen.why); return []; }
    return [{ ...item, digest: seen.digest }];
  });
  for (const item of planned) {
    const { kind, dir } = item;
    let bytes = 0;
    try {
      bytes = (kind === 'site' ? [dir] : bulky(dir)).reduce((sum, p) => sum + diskUsage(p), 0);
      if (apply) {
        // Decide again on what is true now: deleting earlier items takes time.
        const known = kind === 'site' ? operatorSites(studio) : registered;
        const now = attempt(item, known);
        if (now.why || now.digest !== item.digest) { keepIt(dir, now.why || 'changed during this run'); continue; }
        if (kind === 'evaluation') pruneGateOutputs(dir);
        else {
          for (const site of at(known, dir)) {
            const gone = spawnSync(studio, ['site', 'delete', '--path', site.given, '--no-files'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });
            if (gone.error || gone.status !== 0) throw new Error(`Studio did not unregister it, so its files stay: ${gone.error?.message || gone.stderr.trim() || `exit ${gone.status}`}`);
          }
          try { fs.rmSync(dir, { recursive: true, force: true, maxRetries: 3 }); } catch (error) { throw new Error(`unregistered from Studio, but its files were not all removed; delete them by hand: ${error.message}`); }
        }
      }
      result.removed.push({ path: dir, kind, bytes });
    } catch (error) { result.failed.push({ path: dir, why: error.message }); }
  }
  return result;
}

const size = (bytes) => (bytes >= 1e9 ? `${(bytes / 1e9).toFixed(1)} GB` : `${(bytes / 1e6).toFixed(1)} MB`);

function main() {
  let result;
  try {
    const { values, positionals } = parseArgs({ allowPositionals: true, options: { apply: { type: 'boolean' }, 'age-days': { type: 'string' }, keep: { type: 'string', multiple: true }, studio: { type: 'string' } } });
    if (positionals.length !== 1 || !positionals[0]) throw new Error('usage: clean.mjs <root> [--apply] [--age-days <n>] [--keep <path under root>]... [--studio <executable>]');
    const age = values['age-days'] ?? String(DEFAULT_AGE_DAYS);
    if (!/^\d+(\.\d+)?$/.test(age)) throw new Error(`--age-days ${age}: not a number of days`);
    result = clean({ root: positionals[0], apply: values.apply, ageDays: Number(age), keep: values.keep, studio: values.studio });
  } catch (error) {
    console.error(`clean.mjs: ${error.message}`);
    process.exitCode = 2;
    return;
  }
  const { apply, removed, kept, failed } = result;
  for (const { path: p, why } of kept) console.log(`keep ${p}: ${why}`);
  const verb = apply ? { site: 'removed', evaluation: 'pruned' } : { site: 'would remove', evaluation: 'would prune' };
  for (const { path: p, kind, bytes } of removed) console.log(`${verb[kind]} ${kind} ${p} (${size(bytes)})`);
  for (const { path: p, why } of failed) console.error(`failed ${p}: ${why}`);
  console.log(`${apply ? 'freed' : 'dry run: would free'} ${size(removed.reduce((sum, { bytes }) => sum + bytes, 0))}${apply ? '' : '; add --apply to delete'}`);
  if (failed.length) process.exitCode = 1;
}

if (isEntry(import.meta.url)) main();
