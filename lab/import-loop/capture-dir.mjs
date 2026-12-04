// Where a capture of a source URL lives under a --source directory: the
// directory Data Liberation Agent names it under its --output, the URL's host
// and path sanitized (DLA src/lib/paths.ts `siteOutputDir`). A free Wix site,
// https://user.wixsite.com/my-site/, is captured to <output>/user.wixsite.com-my-site/;
// https://example.com/ to <output>/example.com/. Every loop step that reads a
// capture from a source directory, or links one into it, uses this name.
// `node capture-dir.mjs <url>` prints it, for the shell steps.
import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

export function captureName(url) {
  let host;
  try {
    const parsed = new URL(url.includes('://') ? url : `https://${url}`);
    host = parsed.hostname + parsed.pathname;
  } catch {
    host = url;
  }
  return host.toLowerCase().replace(/\/$/, '').replace(/[^a-z0-9.-]/g, '-').replace(/-+/g, '-').replace(/^-|-$/g, '');
}

// The capture of `url` under `source`. A source laid out by an earlier pass
// holds it as <hostname>/ (how import-step.sh and the gates linked it before);
// that is read when the named directory is absent.
export function captureDir(source, url) {
  const named = path.join(source, captureName(url));
  const legacy = path.join(source, new URL(url).hostname);
  return !fs.existsSync(named) && fs.existsSync(legacy) ? legacy : named;
}

if (process.argv[1] && import.meta.url === pathToFileURL(fs.realpathSync(process.argv[1])).href) {
  if (!process.argv[2]) throw new Error('usage: capture-dir.mjs <url>');
  console.log(captureName(process.argv[2]));
}
