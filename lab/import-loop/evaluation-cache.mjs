// What the tools gate has already measured, so no gate measures it again.
// Everything is keyed by content (tools trees, transformer, importer release,
// capture, WordPress version), never by a commit: a Cook's candidate and its
// published pull request head are different commits with the same tools files.
//
// - <corpus>/.tools-base/<key>/<site>.<n>.json: the base tools' nth evaluation
//   of a corpus site, shared by every gate (Cook, confirm, corpus-pr).
// - <pass evaluation dir>/tools-gate/evaluation-<key>.json: the unchanged Cook
//   base's evaluation of the pass, shared by the pass's repro gates.
// - <pass evaluation dir>/tools-gate/verdict-<key>.json: a passing gate's
//   verdict, which confirm reuses for the same tools files.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';

const skipped = new Set(['node_modules', 'vendor', '.git']);
// The digest of the files under `paths` of `root`: names and contents.
// Installed dependencies are left out: their lock files are in.
export function treeDigest(root, paths = ['.']) {
  const hash = crypto.createHash('sha256');
  const visit = (relative) => {
    const file = path.join(root, relative);
    const stat = fs.lstatSync(file, { throwIfNoEntry: false });
    if (!stat) return;
    if (stat.isDirectory()) {
      for (const name of fs.readdirSync(file).sort()) if (!skipped.has(name)) visit(path.join(relative, name));
      return;
    }
    const content = stat.isSymbolicLink() ? fs.readlinkSync(file) : fs.readFileSync(file);
    hash.update(`${relative}\0${Buffer.byteLength(content)}\0`).update(content);
  };
  for (const entry of [...paths].sort()) visit(entry);
  return hash.digest('hex');
}
export const fileDigest = (file) => (file ? crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex') : null);
export const cacheKey = (parts) => crypto.createHash('sha256').update(JSON.stringify(parts)).digest('hex').slice(0, 24);

export function readCached(file) {
  try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; }
}
// Written whole or not at all: another gate may read it at any moment.
export function writeCached(file, value) {
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const partial = `${file}.${process.pid}.${crypto.randomUUID()}`;
  fs.writeFileSync(partial, JSON.stringify(value));
  fs.renameSync(partial, file);
}

const KEEP_MS = 7 * 24 * 3600e3;
// The shared base evaluations' directory for `key`. Creating one removes those
// no gate has started for a week: each tools or engine change makes a new key.
export function baseEvaluations(corpus, key) {
  const root = path.join(path.resolve(corpus), '.tools-base'), dir = path.join(root, key);
  if (!fs.existsSync(dir)) {
    fs.mkdirSync(dir, { recursive: true });
    for (const name of fs.readdirSync(root)) {
      const stat = fs.statSync(path.join(root, name), { throwIfNoEntry: false });
      if (stat && Date.now() - stat.mtimeMs > KEEP_MS) fs.rmSync(path.join(root, name), { recursive: true, force: true });
    }
  }
  return dir;
}
