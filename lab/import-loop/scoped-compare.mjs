#!/usr/bin/env node
// Run from the pinned client's installed entry point. The CLI exposes profiles only;
// its public checkFidelity API also bounds routes and widths without rewriting
// (and invalidating) the capture's hash-pinned reference evidence.
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
// `sourceObservations`: the shared directory, given only to a client that knows it.
const [entry, capture, candidateUrl, scopeFile, sourceObservations] = process.argv.slice(2);
const { checkFidelity } = await import(pathToFileURL(path.join(path.dirname(entry), 'capture-engine.bundle.mjs')));
const scope = JSON.parse(fs.readFileSync(scopeFile, 'utf8'));
const cells = scope.flatMap((s) => s.cells).map((c) => ({ route: c.source_route ?? c.route, width: c.width })).filter((c) => c.route != null && c.width != null);
// Batch routes with the same width set without introducing extra cells.
const byWidths = new Map();
for (const route of new Set(cells.map((c) => c.route))) {
  const widths = [...new Set(cells.filter((c) => c.route === route).map((c) => c.width))].sort((a, b) => a - b);
  const key = JSON.stringify(widths);
  if (!byWidths.has(key)) byWidths.set(key, { widths, routes: [] });
  byWidths.get(key).routes.push(route);
}
const reports = [];
for (const { routes, widths } of byWidths.values()) {
  reports.push(await checkFidelity({ directory: capture, candidateUrl, stage: 'materialization', routes, widths, log: console.error, ...(sourceObservations ? { sourceObservations } : {}) }));
}
const report = { scores: reports.flatMap((r) => r.scores || []), pending: reports.flatMap((r) => r.pending || []) };
const out = path.join(capture, 'compare', 'materialization');
fs.mkdirSync(out, { recursive: true });
fs.writeFileSync(path.join(out, 'report.json'), JSON.stringify(report));
