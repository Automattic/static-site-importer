import fs from 'node:fs';
import path from 'node:path';

const ORIGIN = 'https://capture.invalid';
const MAX_DEPTH = 8;

// Read a capture document as the importer sees it, with shared parts expanded.
// Relative includes are based on the file that contains the marker, even in a part.
export function readCaptureHtml(website, file) {
  const root = path.resolve(website);
  const realRoot = fs.realpathSync(root);
  const read = (source, depth) => {
    const html = fs.readFileSync(source, 'utf8');
    if (depth >= MAX_DEPTH) return html;
    const base = `${ORIGIN}/${path.relative(root, source).split(path.sep).map(encodeURIComponent).join('/')}`;
    return html.replace(/<!--#include\s+virtual=["']([^"']+)["']\s*-->/gi, (marker, href) => {
      try {
        const url = new URL(href, base);
        if (url.origin !== ORIGIN) return marker;
        const target = path.resolve(root, '.' + decodeURIComponent(url.pathname));
        if (!target.startsWith(root + path.sep)) return marker;
        const realTarget = fs.realpathSync(target);
        if (!realTarget.startsWith(realRoot + path.sep) || !fs.statSync(realTarget).isFile()) return marker;
        return read(target, depth + 1);
      } catch {
        // A missing, invalid or unreadable part should not hide the rest of the page.
        return marker;
      }
    });
  };
  return read(path.resolve(file), 0);
}
