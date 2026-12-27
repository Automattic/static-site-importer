import fs from 'node:fs';
import path from 'node:path';

export const CAPTURE_ORIGIN = 'http://capture.invalid';

// Serve captured `documents` (pathname to HTML) and the captured website's
// files to a context, so a check can render the source. Nothing else is fetched.
export async function serveCapture(context, website, documents) {
  await context.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    if (url.origin !== CAPTURE_ORIGIN) return route.abort();
    if (documents.has(url.pathname)) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: documents.get(url.pathname) });
    for (const pathname of [url.pathname, (() => { try { return decodeURIComponent(url.pathname); } catch { return null; } })()]) {
      const file = pathname && path.join(website, pathname);
      if (file && file.startsWith(website + path.sep) && fs.statSync(file, { throwIfNoEntry: false })?.isFile()) return route.fulfill({ path: file });
    }
    return route.fulfill({ status: 404 });
  });
}
