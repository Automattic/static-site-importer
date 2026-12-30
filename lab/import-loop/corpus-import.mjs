// Project a replay's import input, not its frozen evidence. The capture client
// still reads the original receipt, template groups, export and reference.
import fs from 'node:fs';
import path from 'node:path';
import { receiptRoute } from './site-metadata.mjs';

const RECEIPT = 'capture-receipt.json';
const portable = 'https://capture.invalid';
const websiteRoute = (root, file) => receiptRoute('website/' + path.posix.relative(root, file));
const routeKey = url => url.origin + url.pathname.replace(/\/(?:index\.html?)?$/i, '').replace(/\/$/, '') + url.search;

// Leave links between selected pages alone. A link to an omitted page can
// still go to its original source, rather than becoming a local 404. Menus and
// banners can contain hrefs as JSON fields or as escaped markup inside HTML
// attributes. Match the serialized href and retain its original delimiters.
const QUOTE = String.raw`(?:\\|&(?:amp;)*(?:quot|apos|#0*34|#0*39|#x0*22|#x0*27);|["'])`;
const HREF = new RegExp(String.raw`(?<![\w:-])(href${QUOTE}*\s*[=:]\s*)(?:(${QUOTE}+)([^"'<>\\]*?)\2|(?!${QUOTE})([^\s"'\x60<>\\]+))`, 'gi');
function restoreLinks(text, file, website, held, omitted) {
  const base = new URL(path.relative(website, file).split(path.sep).map(encodeURIComponent).join('/'), portable);
  return text.replace(HREF, (whole, name, quote = '', quoted, unquoted) => {
    const value = (quoted ?? unquoted).trim();
    if (!value || /^[?#]/.test(value) || !URL.canParse(value, base)) return whole;
    const link = new URL(value, base);
    if (!['http:', 'https:'].includes(link.protocol)) return whole;
    const key = routeKey(link), unqualified = routeKey(new URL(link.pathname, link.origin));
    const source = held.has(key) ? null : omitted.get(key) ?? (!held.has(unqualified) && omitted.get(unqualified));
    if (!source) return whole;
    // Keep the query and fragment in the same encoding as the surrounding text.
    const suffix = value.match(/[?#].*$/)?.[0] ?? '';
    const search = suffix.startsWith('?') ? '' : source.search;
    return `${name}${quote}${source.origin}${source.pathname}${search}${suffix}${quote}`;
  });
}

// The importer derives routes relative to its entry document. A replacement
// nested entrypoint can rebase those routes or refuse a multi-directory site.
export function corpusImportReceipt(capture, selection) {
  const receipt = JSON.parse(fs.readFileSync(path.join(capture, RECEIPT), 'utf8'));
  const root = receipt.websiteRoot ?? 'website';
  if (path.isAbsolute(root) || root.split('/').some(part => !part || part === '.' || part === '..')) throw new Error('invalid corpus capture website root');
  return selection.includes(websiteRoute(root, receipt.entrypoint ?? `${root}/index.html`)) ? receipt : null;
}

export function copyCorpusImport(capture, input, receipt, selection, { withoutTrees = false } = {}) {
  const root = receipt.websiteRoot ?? 'website';
  const website = path.join(input, root);
  const routeOf = file => websiteRoute(root, file);
  const routes = new Set(selection);
  const kept = receipt.routes.filter(({ path: file }) => routes.has(routeOf(file)));
  const keptPaths = new Set(kept.map(route => route.path));
  const omittedPaths = new Set(receipt.routes.map(route => route.path).filter(file => !keptPaths.has(file)));
  if (new Set(kept.map(route => routeOf(route.path))).size !== routes.size || !routes.size) throw new Error('corpus import selection is not in the capture');
  fs.cpSync(capture, input, { recursive: true, filter: file => {
    const relative = path.relative(capture, file);
    return !omittedPaths.has(relative) && !(withoutTrees && path.basename(file) === 'box-tree' && fs.statSync(file).isDirectory());
  } });
  if (!omittedPaths.size) return;

  // The importer walks website/, and consumes the receipt as a report. Keep
  // non-route files (including CSS, assets and HTML includes) in their original
  // paths. Do not pass the omitted documents off as failed captures.
  const held = new Set(), omitted = new Map();
  const aliases = Map.groupBy(receipt.duplicateRoutes ?? [], route => route.path);
  for (const route of receipt.routes) {
    const original = new URL(route.url ?? routeOf(route.path), receipt.source?.url ?? portable);
    if (!['http:', 'https:'].includes(original.protocol) || original.origin === portable) continue;
    const keys = [routeKey(original), routeKey(new URL(routeOf(route.path), portable))];
    for (const alias of aliases.get(route.path) ?? []) {
      if (!alias.url) continue;
      const url = new URL(alias.url, original);
      keys.push(routeKey(url), routeKey(new URL(url.pathname + url.search, portable)));
    }
    for (const key of keys) {
      if (keptPaths.has(route.path)) held.add(key);
      else omitted.set(key, original);
    }
  }
  for (const file of fs.readdirSync(website, { recursive: true, withFileTypes: true })) {
    if (!file.isFile() || !/\.(?:html?|json)$/i.test(file.name)) continue;
    const filename = path.join(file.parentPath, file.name);
    const text = fs.readFileSync(filename, 'utf8'), restored = restoreLinks(text, filename, website, held, omitted);
    if (restored !== text) fs.writeFileSync(filename, restored);
  }
  receipt.routes = kept;
  if (receipt.duplicateRoutes) receipt.duplicateRoutes = receipt.duplicateRoutes.filter(({ path: file }) => keptPaths.has(file));
  fs.writeFileSync(path.join(input, RECEIPT), `${JSON.stringify(receipt, null, 2)}\n`);
}
