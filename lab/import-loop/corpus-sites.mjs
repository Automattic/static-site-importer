// The sites the frozen corpus holds (corpus.mjs), by name.
//
// The public demos are named in sites.json. Any other site the loop has worked
// on is `site-<12 hex>`, the id public-text.mjs gives it, and is described only
// on the machine that holds the corpus, in <corpus>/<id>/site.json: its URL,
// the names its import uses and the routes to compare. Results name such a site
// by its id and its routes by their place in that list (`page-2@390`), so
// statuses, comments, summaries and logs can quote them.
import fs from 'node:fs';
import path from 'node:path';
import { captureDir } from './capture-dir.mjs';
import { fileDigest } from './evaluation-cache.mjs';
import { importedNames } from './imported-names.mjs';
import { privateSite, redact, siteId, siteSecret, uploadId } from './public-text.mjs';
import { isUploadCapture, UPLOAD_FILES } from './upload.mjs';
import { captureProvenance } from './provenance.mjs';
import { receiptRoute, sourceKey } from './site-metadata.mjs';
import { WIDTHS } from './visual.mjs';

const json = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const { _comment, ...DEMOS } = json(new URL('./sites.json', import.meta.url));
const SITE_FILE = 'site.json';
// Solved sites join automatically; bound the new cells each adds to every PR.
const DEFAULT_PAGE_LIMIT = 6;

// Every site the corpus may hold: name → { url }, and for a site that is no
// public demo also { id, names, routes }.
export function corpusSites(corpus) {
  const ids = fs.existsSync(corpus) ? fs.readdirSync(corpus).filter((name) => /^site-[0-9a-f]{12}$/.test(name) && fs.existsSync(path.join(corpus, name, SITE_FILE))) : [];
  return Object.assign(Object.create(null), DEMOS, Object.fromEntries(ids.map((id) => {
    let record;
    try { record = json(path.join(corpus, id, SITE_FILE)); }
    catch { throw new Error(`corpus_site_unreadable: ${id}`); }
    if (!privateSite(record?.url) || !Array.isArray(record.names) || !Array.isArray(record.routes) || !record.routes.length) throw new Error(`corpus_site_invalid: ${id}`);
    return [id, { ...record, id }];
  })));
}

// Redact site names in report text and alias the keys of per-route metrics.
function publicValue(value, site) {
  const pages = new Map(site.routes.map((route, n) => [route, `page-${n + 1}`]));
  // The front page's route is one character: only a whole route or cell is it.
  const inText = [...pages].filter(([route]) => route.length > 1).sort(([a], [b]) => b.length - a.length);
  const text = (string) => {
    const [, route, width] = string.match(/^(.*?)(@\d+)?$/s);
    if (pages.has(route)) return pages.get(route) + (width ?? '');
    const safe = redact(string, { site: site.url, names: site.names, id: site.id, hideSharedHost: true });
    return inText.reduce((out, [from, to]) => out.replaceAll(from, `/${to}/`), safe);
  };
  const visit = (item, field) => typeof item === 'string' ? text(item)
    : Array.isArray(item) ? item.map((entry) => visit(entry))
      : item && typeof item === 'object' ? Object.fromEntries(Object.entries(item).map(([key, child]) => [field === 'routes' || field === 'classes' ? text(key) : key, visit(child, key)]))
        : item;
  return visit(value);
}

// A corpus.mjs report as it may be published.
export function publicReport(known, report) {
  const others = Object.values(known).filter((site) => site.id);
  return {
    ...report,
    ...(report.sites ? { sites: report.sites.map((result) => (known[result.site]?.id ? publicValue(result, known[result.site]) : result)) } : {}),
    // Reasons a run gives as a whole can quote any site.
    ...(report.unmeasured ? { unmeasured: others.reduce(publicValue, report.unmeasured) } : {}),
  };
}

// Start with the measured front page, then take one measured page per layout
// in descending size. Stable sort keeps the capture's order for ties.
function layoutRoutes(capture, measured) {
  const receipt = json(path.join(capture, 'capture-receipt.json'));
  const front = receiptRoute(receipt.entrypoint || 'website/index.html');
  const selected = new Set(measured.includes(front) ? [front] : []);
  const file = path.join(capture, 'template-groups.json');
  const groups = fs.existsSync(file) ? json(file).groups || [] : [];
  if (!groups.length) return { routes: selected.size ? [front] : measured.slice(0, 1), uncovered: 0 };
  const byUrl = new Map((receipt.routes || []).filter(({ url }) => url).map(({ url, path: page }) => [sourceKey(url), receiptRoute(page)]));
  const layouts = groups.map(({ representative, members = [] }) => {
    const pages = new Set([representative, ...members].filter(Boolean).map(sourceKey));
    return { size: pages.size, routes: [...pages].map((url) => byUrl.get(url)).filter((route) => measured.includes(route)) };
  }).sort((a, b) => b.size - a.size);
  for (const { routes } of layouts) {
    if (selected.size === DEFAULT_PAGE_LIMIT) break;
    if (routes.length && !routes.some((route) => selected.has(route))) selected.add(routes[0]);
  }
  return { routes: [...selected], uncovered: layouts.filter(({ routes }) => !routes.some((route) => selected.has(route))).length };
}

// Adds the site a finished pass (<runs>/<slug>-p<n>) worked on, with a copy of
// the frozen capture that pass measured: the kept capture expires, and a later
// pass may replace it. A site already there gets this capture and these routes,
// unless `ifMissing`. A baseline recorded from others is stale (corpus.mjs).
export function addCorpusSite({ corpus, pass, routes, ifMissing = false }) {
  if (!corpus || !pass) throw new Error('usage: corpus.mjs add --corpus <dir> --pass <runs dir>/<slug>-p<n> [--routes /,/about/]');
  const root = path.resolve(corpus), dir = path.resolve(pass), evaluated = `${dir}-eval/findings.json`;
  let findings;
  try { findings = json(evaluated); }
  catch { throw new Error('corpus_pass_not_evaluated: expected readable findings.json from a finished pass'); }
  const { url, site: wordpress, visual = [], capture_digest: digest } = findings;
  if (!privateSite(url)) {
    if (ifMissing) return { status: 'not_private' };
    throw new Error('corpus_site_not_private: keep public demo captures under their sites.json name');
  }
  let id;
  try { id = siteId(url, siteSecret(path.dirname(dir))); }
  catch { throw new Error('corpus_site_id_unavailable: check the runs directory and site-id-secret'); }
  const home = path.join(root, id);
  if (ifMissing && fs.existsSync(path.join(home, SITE_FILE))) return { site: id, status: 'present' };

  try { return copyPassCapture({ root, dir, home, url, id, wordpress, visual, digest, routes }); }
  catch (error) {
    // Filesystem and parser errors can quote a path or the capture itself.
    if (/^corpus_(?:routes_unmeasured|capture_replaced):/.test(error.message)) throw error;
    throw new Error(`corpus_add_failed: ${id} could not copy the pass capture (${error.code ?? error.name})`);
  }
}

function copyPassCapture({ root, dir, home, url, id, wordpress, visual, digest, routes }) {
  const capture = fs.realpathSync(captureDir(path.join(dir, 'source'), url));
  captureProvenance(capture);
  if (uploadId(url) && (!isUploadCapture(capture) || !fs.statSync(path.join(capture, UPLOAD_FILES), { throwIfNoEntry: false })?.isDirectory())) {
    throw new Error('missing original upload files');
  }
  json(path.join(capture, 'fidelity-reference.json'));
  // A baseline needs every cell of a compared page measured (corpus.mjs record).
  const measured = [...Map.groupBy(visual, (cell) => cell.route)]
    .filter(([, cells]) => WIDTHS.every((width) => cells.some((cell) => cell.width === width && cell.verified))).map(([route]) => route);
  const chosen = routes ? { routes: [...new Set(routes.split(','))], uncovered: 0 } : layoutRoutes(capture, measured);
  const unknown = chosen.routes.filter((route) => !measured.includes(route));
  if (unknown.length || !chosen.routes.length) throw new Error(`corpus_routes_unmeasured: ${id} needs selected routes measured at every width; see the pass findings`);

  fs.mkdirSync(root, { recursive: true });
  const staged = fs.mkdtempSync(path.join(root, `.add-${id}-`));
  try {
    const next = path.join(staged, 'next');
    fs.mkdirSync(next, { mode: 0o700 });
    fs.cpSync(capture, path.join(next, 'capture'), { recursive: true, dereference: true, preserveTimestamps: true });
    if (fileDigest(path.join(next, 'capture', 'capture-receipt.json')) !== digest) throw new Error(`corpus_capture_replaced: ${id} was captured again since this pass; add it from a later pass`);
    fs.writeFileSync(path.join(next, SITE_FILE), `${JSON.stringify({ url, names: importedNames({ capture: path.join(next, 'capture'), site: wordpress }), routes: chosen.routes }, null, 2)}\n`, { mode: 0o600 });
    const replaced = fs.existsSync(home);
    if (replaced) fs.renameSync(home, path.join(staged, 'previous'));
    try { fs.renameSync(next, home); }
    catch (error) {
      if (replaced) fs.renameSync(path.join(staged, 'previous'), home);
      throw error;
    }
    return { site: id, status: replaced ? 'replaced' : 'added', pages: chosen.routes.length, layouts_uncovered: chosen.uncovered };
  } finally { fs.rmSync(staged, { recursive: true, force: true }); }
}
