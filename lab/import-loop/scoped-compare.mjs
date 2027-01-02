#!/usr/bin/env node
// Run from the pinned client's installed entry point. The CLI exposes profiles only;
// its public checkFidelity API also bounds routes and widths without rewriting
// (and invalidating) the capture's hash-pinned reference evidence.
import { createHash, randomUUID } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
// For materialization, pass the shared directory only to clients that support
// it. For capture, this wrapper owns the cache entries in that directory.
const [entry, capture, candidateUrl, scopeFile, sourceObservations] = process.argv.slice(2);
const bundle = path.join(path.dirname(entry), 'capture-engine.bundle.mjs');
const loadClient = () => import(pathToFileURL(bundle));
const scope = JSON.parse(fs.readFileSync(scopeFile, 'utf8'));
const cells = scope.flatMap((s) => s.cells).map((c) => ({ route: c.source_route ?? c.route, width: c.width, views: c.views })).filter((c) => c.route != null && c.width != null);
// Batch routes with the same width set without introducing extra cells.
const byWidths = new Map();
for (const route of new Set(cells.map((c) => c.route))) {
  const widths = [...new Set(cells.filter((c) => c.route === route).map((c) => c.width))].sort((a, b) => a - b);
  const key = JSON.stringify(widths);
  if (!byWidths.has(key)) byWidths.set(key, { widths, routes: [] });
  byWidths.get(key).routes.push(route);
}
if (candidateUrl === '--capture') {
  await captureStage();
} else {
  await materializationStage();
}

async function captureStage() {
  // The receipt identifies the export; include the frozen reference because
  // compare can freeze it on demand. Hash the installed bundle, not its path
  // or package label (different candidate builds can share a version).
  const digest = (data) => createHash('sha256').update(data).digest('hex');
  const inputs = ['capture-receipt.json', 'fidelity-reference.json', 'website/manifest.json'].map((name) => path.join(capture, name));
  const clientInputs = [bundle, entry, path.join(path.dirname(entry), 'package.json')];
  const identity = digest(JSON.stringify([...clientInputs, ...inputs].map((file) => fs.existsSync(file) ? digest(fs.readFileSync(file)) : null).concat(process.env.IMPORT_LOOP_UPLOAD_DATE || [])));
  const cacheFile = (route, width) => path.join(sourceObservations, `capture-parity-v1-${digest(JSON.stringify([identity, route, width]))}.json`);
  const results = [];
  const misses = new Map();
  const validScore = (s) => typeof s.profile === 'string' && typeof s.state === 'string' && typeof s.pass === 'boolean'
    && Array.isArray(s.failures) && s.failures.every((f) => typeof f === 'string') && (s.pass || s.failures.length > 0);
  const keyOf = (route, width) => JSON.stringify([route, width]);
  const selected = new Map(cells.map((cell) => [keyOf(cell.route, cell.width), cell]));
  const valid = (scores, route, width) => Array.isArray(scores) && scores.length > 0 && scores.every(validScore)
    && new Set(scores.map(({ profile, state }) => JSON.stringify([profile, state]))).size === scores.length
    && (selected.get(keyOf(route, width)).views || []).every((view) => scores.some((s) => s.profile === view.profile && s.state === view.state));
  for (const { route, width } of selected.values()) {
    try {
      const scores = JSON.parse(fs.readFileSync(cacheFile(route, width), 'utf8'));
      if (!valid(scores, route, width)) throw new Error('Incomplete capture scores');
      results.push({ route, width, scores });
    } catch { misses.set(width, [...(misses.get(width) || []), route]); }
  }
  // Group misses by width so the API never renders a passing or cached cell
  // as an accidental routes × widths cross product.
  const pathname = (value) => new URL(value, 'https://capture.invalid').pathname;
  for (const [width, routes] of misses) {
    let report;
    try {
      const { checkFidelity } = await loadClient();
      report = await checkFidelity({ directory: capture, stage: 'capture', routes, widths: [width], log: console.error });
    } catch (error) {
      results.push(...routes.map((route) => ({ route, width, error: error.message })));
      continue;
    }
    for (const route of routes) {
      const scores = (report?.scores || []).filter((s) => pathname(s.route) === route && s.viewport === width)
        .map(({ profile, state, pass, failures }) => ({ profile, state, pass, failures })).filter(validScore);
      const pending = (report?.pending || []).filter((p) => pathname(p.route) === route && (p.affectedViewports ?? [p.viewport]).includes(width));
      const error = pending.length ? pending[0].reason || 'Capture stage has pending views' : !valid(scores, route, width) ? 'Capture stage did not score every failing view in this cell' : null;
      results.push({ route, width, scores, ...(error ? { error } : {}) });
      if (error) continue;
      const file = cacheFile(route, width), temporary = `${file}.${randomUUID()}.tmp`;
      try {
        fs.mkdirSync(sourceObservations, { recursive: true });
        fs.writeFileSync(temporary, JSON.stringify(scores));
        fs.renameSync(temporary, file);
      } catch (error) {
        console.error(`Capture stage could not cache scores: ${error.message}`);
        if (fs.existsSync(temporary)) fs.rmSync(temporary, { force: true });
      }
    }
  }
  fs.mkdirSync(path.join(capture, 'compare'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'compare', 'capture-attribution.json'), JSON.stringify({ results }));
}

async function materializationStage() {
  const { checkFidelity } = await loadClient();
  const reports = [];
  for (const { routes, widths } of byWidths.values()) {
    reports.push(await checkFidelity({ directory: capture, candidateUrl, stage: 'materialization', routes, widths, log: console.error, ...(sourceObservations ? { sourceObservations } : {}) }));
  }
  const report = { scores: reports.flatMap((r) => r.scores || []), pending: reports.flatMap((r) => r.pending || []) };
  const out = path.join(capture, 'compare', 'materialization');
  fs.mkdirSync(out, { recursive: true });
  fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify(report));
}
