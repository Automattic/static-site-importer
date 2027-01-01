import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { isDeepStrictEqual } from 'node:util';
import { parse, serializeOuter } from 'parse5';
import { routeDocument } from './lib.mjs';
import { launchChromium } from './playwright.mjs';
import { UPLOAD_FILES, UPLOAD_MARKER } from './upload.mjs';

const imageGeometry = /^image geometry differs for \d+ matched image\(s\): /;
const buttons = (node) => [
  ...(node.tagName === 'button' ? [node] : []),
  ...(node.childNodes || []).flatMap(buttons),
];
const isHidden = (button) => button.attrs.some(({ name }) => name === 'hidden');
const signature = (button) => serializeOuter({ ...button, attrs: button.attrs.filter(({ name }) => name !== 'hidden') });

// Neither paths from the reference nor browser subresources may escape their
// respective snapshots. No site scripts or network requests run in the probe.
function localFile(root, file) {
  const real = fs.realpathSync(file);
  if (real.startsWith(root + path.sep) && fs.statSync(real).isFile()) return real;
  return null;
}

function resourceFile(root, origin, address) {
  if (address.origin !== origin) return null;
  try { return localFile(root, path.resolve(root, `.${decodeURIComponent(address.pathname)}`)); }
  catch { return null; }
}

const rectangle = ({ x, y, width, height }) => [x, y, width, height];
function placement(images, assets) {
  return images.filter((image) => assets.has(image.assetHash))
    .map((image) => JSON.stringify([image.assetHash, ...rectangle(image)])).sort();
}

async function renders(browser, root, uploadFile, buttonIndex, entry, assets) {
  const origin = 'https://upload-probe.invalid';
  const url = new URL(origin);
  url.pathname = path.relative(root, uploadFile).split(path.sep).map(encodeURIComponent).join('/');
  const context = await browser.newContext({
    viewport: { width: entry.viewport, height: entry.viewportHeight ?? 900 },
    isMobile: entry.browserProfile?.isMobile === true,
    hasTouch: entry.browserProfile?.hasTouch === true,
    javaScriptEnabled: false, serviceWorkers: 'block',
  });
  try {
    const page = await context.newPage();
    // Playwright can evaluate measurements even though document scripts are disabled.
    await page.route('**/*', async (request) => {
      const address = new URL(request.request().url());
      const type = request.request().resourceType();
      if (address.origin !== origin || request.request().method() !== 'GET') return request.abort();
      if (type === 'document') {
        if (address.href !== url.href || request.request().frame() !== page.mainFrame()) return request.abort();
        return request.fulfill({ contentType: 'text/html', path: uploadFile, headers: {
          'content-security-policy': "default-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; base-uri 'self'; form-action 'none'",
        } });
      }
      if (!['stylesheet', 'image', 'font'].includes(type)) return request.abort();
      const file = resourceFile(root, origin, address);
      return file ? request.fulfill({ path: file }) : request.abort();
    });
    await page.goto(url.href, { waitUntil: 'load', timeout: 10_000 });
    const measure = (reveal) => page.evaluate(async ({ buttonIndex, reveal }) => {
      const control = document.querySelectorAll('button')[buttonIndex];
      if (!control?.hidden || control.getClientRects().length) return null;
      if (reveal) {
        control.removeAttribute('hidden');
        if (control.getBoundingClientRect().height <= 0) return null;
      }
      await document.fonts.ready;
      const images = [...document.images].map((image) => {
        const rect = image.getBoundingClientRect();
        const [x, y, width, height] = [rect.x, rect.y, rect.width, rect.height].map(Math.round);
        return { url: image.currentSrc || image.src, x, y, width, height };
      }).filter(({ width, height }) => width && height);
      return { images, docWidth: document.documentElement.scrollWidth, docHeight: document.documentElement.scrollHeight };
    }, { buttonIndex, reveal });
    const hashes = new Map();
    const observe = async (reveal) => {
      const observation = await measure(reveal);
      if (!observation) return null;
      const images = observation.images.map((image) => {
        if (!hashes.has(image.url)) {
          let hash;
          try {
            const file = resourceFile(root, origin, new URL(image.url));
            if (file) hash = createHash('sha256').update(fs.readFileSync(file)).digest('hex');
          } catch { /* Missing or invalid resource. */ }
          hashes.set(image.url, hash);
        }
        return { ...image, assetHash: hashes.get(image.url) };
      });
      return { ...observation, images: placement(images, assets) };
    };
    const inert = await observe(false);
    return { inert, revealed: await observe(true) };
  } finally { await context.close(); }
}

// Only discard image placement failures independently reproduced by revealing a
// button the upload originally hides. Require the same image bytes and all
// measured rectangles in both states; a coincidental translation or a genuine
// size/position difference from the inert upload is not enough.
export async function checkUploadImageGeometry(capture, reference, cells, url) {
  if (!reference?.entries?.length || !fs.existsSync(path.join(capture, UPLOAD_MARKER))) return;
  if (!cells.some(({ scores }) => scores.some((score) => score.failures?.some((f) => imageGeometry.test(f))))) return;
  const captureRoot = fs.realpathSync(capture);
  const root = path.join(captureRoot, UPLOAD_FILES);
  if (!fs.existsSync(root) || fs.realpathSync(root) !== root) return;
  let browser;
  try {
    for (const cell of cells) for (const score of cell.scores) {
      const { source, liberated, failures } = score;
      if (score.state !== 'baseline' || !failures?.some((f) => imageGeometry.test(f))) continue;
      if (!source?.images?.length || source.images.length !== liberated?.images?.length || [...source.images, ...liberated.images].some((image) => !image.assetHash || !rectangle(image).every(Number.isFinite))) continue;
      const entries = reference.entries.filter((entry) => entry.route === score.route && entry.viewport === score.viewport && entry.profile === score.profile && entry.state === score.state);
      if (entries.length !== 1 || typeof entries[0].document?.path !== 'string') continue;
      const entry = entries[0];
      try {
        const upload = routeDocument(root, new URL(score.route, url).pathname);
        const uploadFile = upload && localFile(root, upload);
        const referenceFile = localFile(captureRoot, path.resolve(captureRoot, entry.document.path));
        if (!uploadFile || !referenceFile) continue;
        const original = buttons(parse(fs.readFileSync(uploadFile, 'utf8')));
        const frozen = buttons(parse(fs.readFileSync(referenceFile, 'utf8')));
        const changed = original.map((button, index) => ({ button, index })).filter(({ button }) => {
          if (!isHidden(button)) return false;
          const key = signature(button);
          const matches = frozen.filter((other) => signature(other) === key);
          return matches.length === 1 && !isHidden(matches[0]) && original.filter((other) => signature(other) === key).length === 1;
        });
        if (changed.length !== 1) continue;
        const assets = new Set([...source.images, ...liberated.images].map((image) => image.assetHash));
        const expected = (side) => ({ docWidth: side.docWidth, docHeight: side.docHeight, images: placement(side.images, assets) });
        const before = expected(source), after = expected(liberated);
        if (isDeepStrictEqual(before.images, after.images)) continue;
        browser ??= await launchChromium();
        const { inert, revealed } = await renders(browser, root, uploadFile, changed[0].index, entry, assets);
        if (!isDeepStrictEqual(inert, after) || !isDeepStrictEqual(revealed, before)) continue;
        score.failures = failures.filter((failure) => !imageGeometry.test(failure));
        score.pass = score.failures.length === 0;
      } catch { /* Incomplete evidence: keep the original finding. */ }
    }
  } finally { await browser?.close(); }
}
