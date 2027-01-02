// A folder launch snapshots the input before starting the workflow. The URL
// is only a site key; the capture client sees a short-lived loopback origin.
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { pipeline } from 'node:stream/promises';
import { isEntry } from './entry.mjs';

// Beside the client's evidence, never in its website or receipt. The marker
// lets reimport fail closed if a gate bundle is missing the original files.
export const UPLOAD_FILES = '.loop-upload';
export const UPLOAD_MARKER = '.loop-upload-input';
export const UPLOAD_DATE = '2027-01-15T12:00:00Z';
export const isUploadCapture = (capture) => fs.existsSync(path.join(capture, UPLOAD_MARKER));
export function hasUploadDate(capture) {
  const file = path.join(capture, '.loop-upload-date');
  return fs.existsSync(file) && fs.readFileSync(file, 'utf8').trim() === UPLOAD_DATE;
}
// A baseline made from raw files (or at another time) cannot judge this replay.
export const UPLOAD_REPLAY = `browser-upload-v1:${UPLOAD_DATE}`;
const hash = (value) => createHash('sha256').update(value).digest('hex');

// Hash the copied bytes, not the caller's timestamps, absolute path or mode.
function digestTree(root) {
  const digest = createHash('sha256');
  function visit(relative) {
    for (const entry of fs.readdirSync(path.join(root, relative), { withFileTypes: true }).sort((a, b) => a.name < b.name ? -1 : Number(a.name > b.name))) {
      const file = path.join(relative, entry.name);
      if (entry.isDirectory()) { digest.update(JSON.stringify(['dir', file])); visit(file); }
      else if (entry.isFile()) digest.update(JSON.stringify(['file', file, hash(fs.readFileSync(path.join(root, file)))]));
      else throw new Error('uploads must contain only regular files and directories');
    }
  }
  visit('');
  return digest.digest('hex');
}

function snapshot(folder, runs, slug) {
  const source = fs.realpathSync(folder), home = path.resolve(runs, 'uploads');
  // Do not recurse into the loop's own staging directory.
  if (home === source || home.startsWith(source + path.sep)) throw new Error('keep the runs directory outside the upload');
  fs.mkdirSync(home, { recursive: true, mode: 0o700 });
  const staged = fs.mkdtempSync(path.join(home, '.stage-'));
  try {
    const copy = path.join(staged, 'files');
    fs.cpSync(source, copy, { recursive: true, filter: (file) => {
      const stat = fs.lstatSync(file);
      if (!stat.isFile() && !stat.isDirectory()) throw new Error('uploads must contain only regular files and directories');
      return true;
    } });
    const digest = digestTree(copy);
    const upload = path.join(home, digest);
    try { fs.renameSync(copy, upload); }
    catch (error) { if (!['EEXIST', 'ENOTEMPTY'].includes(error.code)) throw error; }
    // An explicit key identifies revisions of the same upload across machines.
    // Otherwise remember the first revision's identity for this local folder.
    let id = `site-${hash(slug ? `slug:${slug}` : `upload:${digest}`).slice(0, 12)}`;
    if (!slug) {
      const key = path.join(home, `folder-${hash(source)}`);
      const record = path.join(staged, 'id');
      fs.writeFileSync(record, id);
      try { fs.linkSync(record, key); } catch (error) { if (error.code !== 'EEXIST') throw error; }
      id = fs.readFileSync(key, 'utf8');
    }
    return { url: `https://${id}.upload.invalid/`, id, upload };
  } finally { fs.rmSync(staged, { recursive: true, force: true }); }
}

const MIME = new Map(Object.entries({
  '.html': 'text/html; charset=utf-8', '.htm': 'text/html; charset=utf-8', '.css': 'text/css; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8', '.mjs': 'text/javascript; charset=utf-8', '.json': 'application/json',
  '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif',
  '.webp': 'image/webp', '.avif': 'image/avif', '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2',
  '.ttf': 'font/ttf', '.mp4': 'video/mp4', '.webm': 'video/webm', '.xml': 'application/xml', '.txt': 'text/plain',
}));

// Resolve a decoded URL path within a real upload root. Used by the score
// runner too, to match capture receipt URLs back to the supplied files.
export function resolveStaticPage(root, pathname) {
  const inside = (file) => file === root || file.startsWith(root + path.sep);
  const resolve = (file) => {
    if (!inside(file)) return;
    try {
      const real = fs.realpathSync(file);
      if (inside(real)) return real;
    } catch (error) {
      if (!['ENOENT', 'ENOTDIR'].includes(error.code)) throw error;
    }
  };
  const file = path.resolve(root, `.${pathname}`);
  if (!inside(file)) return;
  const exact = resolve(file);
  const regular = (candidate) => candidate && fs.statSync(candidate).isFile();
  if (exact && fs.statSync(exact).isDirectory()) {
    const index = ['index.html', 'index.htm'].map((name) => resolve(path.join(exact, name))).find(regular);
    if (index) return { file: index, redirect: !pathname.endsWith('/') };
  } else if (!pathname.endsWith('/') && regular(exact)) {
    return { file: exact };
  }
  if (!exact && !pathname.endsWith('/') && !path.extname(file)) {
    const html = resolve(`${file}.html`);
    if (regular(html)) return { file: html };
  }
}

const scriptType = /^(?:module|(?:application|text)\/(?:x-)?(?:java|ecma)script|text\/(?:javascript1\.[0-5]|jscript|livescript))$/i;
function runsScript(node) {
  if (node.tagName === 'script') {
    const type = node.attrs.find(({ name }) => name === 'type')?.value.trim();
    if ((!type || scriptType.test(type)) && (node.attrs.some(({ name, value }) => name === 'src' && value.trim()) || node.childNodes.some((child) => child.value?.trim()))) return true;
  }
  if (node.attrs?.some(({ name, value }) => (
    (/^on[a-z]+$/.test(name) && value.trim()) ||
    (/^(?:href|src|action|formaction)$/.test(name) && /^javascript:/i.test(value.replace(/[\t\r\n]/g, '').trimStart()))
  ))) return true;
  return node.childNodes?.some(runsScript);
}

// Shared with the generated-site score job. Only the import input changes;
// callers keep comparing against the original design with scripts running.
export async function prepareUploadImport(source, capture) {
  const { parse } = await import('parse5');
  const root = fs.realpathSync(source);
  const pages = fs.readdirSync(root, { recursive: true, withFileTypes: true })
    .filter((entry) => entry.isFile() && /\.html?$/i.test(entry.name))
    .map((entry) => path.join(entry.parentPath, entry.name));
  const raw = (opened) => ({ input: root, opened });
  if (!pages.some((file) => runsScript(parse(fs.readFileSync(file, 'utf8'))))) return raw('no_scripts');
  try {
    const dir = fs.realpathSync(typeof capture === 'function' ? await capture(root, parse) : capture);
    if (fs.existsSync(path.join(dir, '.loop-upload-capture-failed'))) return raw('failed');
    const { source: capturedSource, routes, summary } = JSON.parse(fs.readFileSync(path.join(dir, 'capture-receipt.json'), 'utf8'));
    if (!Array.isArray(routes)) return raw('failed');
    if (summary?.complete !== true) return raw('incomplete');
    const website = path.join(dir, 'website');
    const exportedPage = (file) => {
      if (!file.startsWith(website + path.sep) || !fs.statSync(file, { throwIfNoEntry: false })?.isFile()) return false;
      return fs.realpathSync(file).startsWith(website + path.sep);
    };
    const origin = new URL(capturedSource.url).origin;
    const covered = new Set();
    for (const route of routes) {
      const url = new URL(route.url);
      if (url.origin !== origin || !exportedPage(path.resolve(dir, route.path))) continue;
      // The export may change /about to about/index.html. Match the URL to
      // the supplied file the loopback server would have served instead.
      const supplied = resolveStaticPage(root, decodeURIComponent(url.pathname));
      if (supplied) covered.add(supplied.file);
    }
    if (!pages.every((file) => covered.has(file)) || !exportedPage(path.join(website, 'index.html'))) return raw('incomplete');
    return { input: website, opened: 'captured' };
  } catch {
    return raw('failed');
  }
}

export function importedUploadMode(site) {
  const file = path.join(site, '.studio-import', 'upload-opened');
  return fs.existsSync(file) ? fs.readFileSync(file, 'utf8').trim() : null;
}

export function uploadImport(capture) {
  const source = path.join(capture, UPLOAD_FILES);
  if (!fs.statSync(source, { throwIfNoEntry: false })?.isDirectory()) throw new Error('upload snapshot missing');
  return prepareUploadImport(source, capture);
}

export async function withStaticServer(folder, run, transformHtml) {
  const root = fs.realpathSync(folder);
  let origin;
  const server = http.createServer(async (req, res) => {
    try {
      if (req.headers.host !== new URL(origin).host || !['GET', 'HEAD'].includes(req.method)) { res.writeHead(403).end(); return; }
      const url = new URL(req.url, origin);
      const page = resolveStaticPage(root, decodeURIComponent(url.pathname));
      if (!page) { res.writeHead(404).end(); return; }
      if (page.redirect) { res.writeHead(302, { Location: `${origin}${url.pathname}/${url.search}` }).end(); return; }
      const resolved = page.file;
      res.writeHead(200, { 'Content-Type': MIME.get(path.extname(resolved).toLowerCase()) || 'application/octet-stream' });
      if (req.method === 'HEAD') res.end();
      else if (transformHtml && /\.html?$/i.test(resolved)) res.end(transformHtml(await fs.promises.readFile(resolved, 'utf8')));
      else await pipeline(fs.createReadStream(resolved), res);
    } catch { if (!res.headersSent) res.writeHead(404).end(); else res.destroy(); }
  });
  await new Promise((resolve, reject) => server.once('error', reject).listen(0, '127.0.0.1', resolve));
  origin = `http://127.0.0.1:${server.address().port}`;
  const close = () => { server.close(); server.closeAllConnections(); };
  try { return await run(origin, close); }
  finally { close(); }
}

function serve(folder, command, args) {
  return withStaticServer(folder, async (origin, close) => {
    const child = spawn(command, args.map((arg) => arg === '{origin}' ? origin : arg), { stdio: 'inherit' });
    const stop = () => { close(); child.kill(); };
    process.once('SIGINT', stop);
    process.once('SIGTERM', stop);
    try {
      return await new Promise((resolve, reject) => { child.once('error', reject); child.once('exit', (status) => resolve(status ?? 1)); });
    } finally { process.removeListener('SIGINT', stop); process.removeListener('SIGTERM', stop); }
  });
}

if (isEntry(import.meta.url)) {
  const [, , mode, ...args] = process.argv;
  try {
    if (mode === 'snapshot') console.log(JSON.stringify(snapshot(...args)));
    else if (mode === 'serve') process.exitCode = await serve(args[0], args[1], args.slice(2));
    else if (mode === 'import') console.log(JSON.stringify(await uploadImport(args[0])));
    else if (mode === 'date') console.log(UPLOAD_DATE);
    else throw new Error('expected snapshot, serve, import or date');
  } catch (error) {
    // Filesystem errors can include the caller's folder name.
    console.error(`upload ${mode} failed: ${error.code || error.message}`);
    process.exitCode = 1;
  }
}
