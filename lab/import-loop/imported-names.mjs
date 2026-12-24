// The names a site's import uses, for public-text.mjs `declareSite`: the site
// title can differ completely from the host, and the theme slug and generated
// class names are built from it. Read where they are recorded, site title first:
// - the capture: the title its documents give the site (SSI's evidence order),
//   and the receipt's `title`, which reimport.sh passes as the theme's name;
// - the import: the theme name and slug in the receipt reimport.sh keeps in the site.
// What is absent (a pass that failed or was cleaned up) is left out.
import fs from 'node:fs';
import path from 'node:path';
import { importReceiptLog, receiptRun } from './performance.mjs';
import { expectedSiteTitle } from './site-metadata.mjs';

const read = (file) => (fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : null);

export function importedNames({ capture, site }) {
  const receipt = capture && JSON.parse(read(path.join(capture, 'capture-receipt.json')) ?? 'null');
  const log = site && read(importReceiptLog(site));
  const theme = (log && receiptRun(log)?.response?.result) || {};
  const names = [receipt && expectedSiteTitle(capture, receipt).title, receipt?.title, theme.theme_name,
    // A slug already taken got a counter (`example-bakery-2`).
    typeof theme.theme_slug === 'string' ? theme.theme_slug.replace(/-\d+$/, '') : null];
  return [...new Set(names.filter((name) => typeof name === 'string' && name.trim()).map((name) => name.trim()))];
}

// Those triage recorded for the pass, else read again from what it imported.
export const triageNames = (triage) => triage.site_names ?? importedNames({ capture: triage.reimport?.capture, site: triage.site });
