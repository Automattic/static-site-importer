import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { isEntry } from './entry.mjs';

const sha = /^[a-f0-9]{64}$/;
const emptyDigest = createHash('sha256').digest('hex');
// What may be left of a finding after a fix that does not clear it: at most this
// share of its occurrences or excess, or of a replayed measurement. A smaller
// change is within what two runs of the same code differ by.
export const IMPROVED_RATIO = 0.8;
// The most of `before` (to three decimals) that still counts as improved.
export const mostLeft = (before) => Math.floor(Math.round(before * 1000) * IMPROVED_RATIO) / 1000;
const positive = (n) => Number.isFinite(n) && n > 0;

export function replayTarget(check, evidence) {
  const limit = evidence?.measure?.limit;
  const ratio = evidence?.replay_ratio ?? IMPROVED_RATIO;
  if (!positive(limit) || !positive(ratio) || ratio >= 1) return null;
  const outputChange = evidence.replay_output_change;
  const criteria = { limit, ratio, ...(outputChange ? { outputChange } : {}) };
  if (check === 'page_compile' && typeof evidence.page === 'string' && evidence.page) return { mode: 'page', page: evidence.page, ...criteria };
  if (check === 'compose_step' && typeof evidence.step === 'string' && evidence.step) return { mode: 'compose', step: evidence.step, ...criteria };
  const phases = Object.entries(evidence.phase_ms ?? {}).sort((a, b) => b[1] - a[1]);
  if (check === 'import_wall' && phases[0]?.[0] === 'compose') {
    return { mode: 'compose', ...criteria, limit: limit - (evidence.measure.value - phases[0][1]) };
  }
  if (check === 'peak_memory' && evidence.phase === 'compose') return { mode: 'compose', memory: true, ...criteria };
  return null;
}

export function replayVerdict(target, base, candidate, unchanged = false) {
  const metric = (report) => target.memory ? report.peak_memory_bytes : target.mode === 'page' ? report.compile_ms
    : target.step ? report.step_timings?.find(({ step }) => step === target.step)?.ms : report.compose_ms;
  const hashes = target.mode === 'page' ? ['serialized_sha256', 'documents_sha256'] : ['sha256'];
  const valid = (target.mode !== 'page' || (base.pages === 1 && candidate.pages === 1)) &&
    hashes.every((key) => sha.test(base[key]) && sha.test(candidate[key]) &&
      base[key] !== emptyDigest && candidate[key] !== emptyDigest);
  const identical = valid && hashes.every((key) => base[key] === candidate[key]);
  // An exception must come from the frozen finding, never the candidate.
  // Bind both full outputs, not just a diagnostic count or a free-text excuse.
  const change = target.outputChange;
  const explained = valid && !identical && typeof change?.reason === 'string' && Boolean(change.reason.trim()) &&
    hashes.every((key) => base[key] === change.base?.[key] && candidate[key] === change.candidate?.[key]);
  const before = metric(base), after = metric(candidate);
  const pass = !unchanged && (identical || explained) && positive(before) && positive(after) &&
    ((before >= target.limit && after < target.limit) || (positive(target.ratio) && target.ratio < 1 && after <= before * target.ratio));
  return { pass, identical, explained, unchanged, before, after, target, base, candidate };
}

// Upstream currently prepares an artifact unconditionally. Replace only its
// input setup and pass the retained payload reader into the existing benchmark
// call. Keep timing, compilation and hashing in the same pinned driver for
// BOTH arms; fail closed if upstream changes the adapter points. `after` is PHP
// to run once the driver has printed its measurements (gates/compile-routes.sh).
export function preparedBenchmark(source, after = '') {
  const begin = source.indexOf('$transformerRoot = ');
  const end = source.indexOf('$profiler = null;');
  const call = '$compiler->compilePreparedPages($shared, array_values($pages))';
  if (begin < 0 || end <= begin || !source.slice(end).includes(call)) throw new Error('Unsupported compile-page-steps benchmark');
  return source.slice(0, begin) + `require getenv('IMPORT_LOOP_AUTOLOAD');
require getenv('IMPORT_LOOP_PREPARED_PAGE');
$compiler = new \\Automattic\\BlocksEngine\\PhpTransformer\\ArtifactCompiler\\ArtifactCompiler();
[$shared, $pages, $reader] = import_loop_prepared_page($argv[1], $argv[2]);

` + source.slice(end).replace(call, `${call.slice(0, -1)}, $reader)`) + after;
}

export function stageReplayRun(source, dest, target) {
  const names = target.mode === 'page'
    ? ['run.json', 'shared-plan.json', 'shared-files', `page-plans/${createHash('sha256').update(target.page).digest('hex')}.json`, 'payloads']
    : ['workspace.json', 'run.json', 'artifact.json', 'artifact-files', 'shared-plan.json', 'shared-files', 'page-plans', 'receipts', 'payloads'];
  fs.mkdirSync(dest, { recursive: true });
  for (const name of names) {
    const from = path.join(source, name);
    if (!fs.existsSync(from)) {
      if (name === 'payloads' || name.endsWith('-files')) continue;
      throw new Error(`Missing retained replay input: ${name}`);
    }
    const to = path.join(dest, name);
    fs.mkdirSync(path.dirname(to), { recursive: true });
    fs.cpSync(from, to, { recursive: true });
  }
}

// Opaque media by its captured name. Anything else, all text included, is kept.
const media = /\.(?:avif|bmp|gif|ico|jpe?g|png|tiff?|webp|m4v|mov|mp4|ogv|webm|m4a|mp3|ogg|wav|eot|otf|ttf|woff2?|pdf)$/i;

/**
 * Remove the largest media payloads from a staged run until its archive is
 * about `excess` bytes smaller, and name them in payloads/left-out.json for
 * gates/prepared-page.php. Returns how many files it removed.
 */
export function leaveOutMedia(run, excess) {
  const shards = path.join(run, 'artifact-files');
  // Equal payloads are one copy in the archive: only removing them all saves anything.
  const contents = new Map();
  for (const name of fs.existsSync(shards) ? fs.readdirSync(shards) : []) {
    const { file } = JSON.parse(fs.readFileSync(path.join(shards, name), 'utf8'));
    const reference = file.payload_reference ?? file.payload?.reference;
    if (!reference) continue;
    const relative = `payloads/${createHash('sha256').update(reference.id).digest('hex')}.bin`;
    if (!fs.existsSync(path.join(run, relative))) continue;
    if (!contents.has(reference.sha256)) contents.set(reference.sha256, { bytes: reference.bytes, files: new Map(), opaque: true });
    const content = contents.get(reference.sha256);
    content.files.set(relative, file.path);
    content.opaque &&= media.test(file.path);
  }
  const list = path.join(run, 'payloads/left-out.json');
  const leftOut = fs.existsSync(list) ? JSON.parse(fs.readFileSync(list, 'utf8')) : {};
  let removed = 0;
  for (const { files } of [...contents.values()].filter(({ opaque }) => opaque).sort((a, b) => b.bytes - a.bytes)) {
    if (excess <= 0) break;
    excess -= gzipSync(fs.readFileSync(path.join(run, files.keys().next().value))).length;
    for (const [relative, source] of files) {
      fs.rmSync(path.join(run, relative));
      leftOut[relative] = source;
      removed++;
    }
  }
  if (removed) fs.writeFileSync(list, JSON.stringify(leftOut));
  return removed;
}

if (isEntry(import.meta.url)) {
  const [command, ...args] = process.argv.slice(2);
  const read = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
  if (command === 'benchmark') fs.writeFileSync(args[1], preparedBenchmark(fs.readFileSync(args[0], 'utf8'), args[2]));
  else if (command === 'compare') {
    const verdict = replayVerdict(...args.map(read), process.env.IMPORT_LOOP_UNCHANGED === '1');
    console.log(JSON.stringify(verdict));
    process.exitCode = verdict.pass ? 0 : 1;
  } else throw new Error('Unknown performance replay command');
}
