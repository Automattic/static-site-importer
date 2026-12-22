// Compare visits the imported site at the capture's own route. WordPress can
// serve that page only at its permalink (a tag archive at /tag/<slug>/), so
// the capture route answers 404 while the page is there. The client has no
// option for this: `servedCandidates` finds those routes, and as a `--import`
// preload (playwright.mjs) this module sends the client's navigations to the
// permalink. The reported route stays the capture's.
import fs from 'node:fs';
import { createRequire } from 'node:module';

const status = async (url) => {
  try {
    const response = await fetch(url, { redirect: 'follow', signal: AbortSignal.timeout(30_000) });
    await response.body?.cancel();
    return response.status;
  } catch { return null; }
};

// Capture-route URL → permalink URL, only where the first answers 404 and the
// second serves. Every other route is compared exactly where compare looks: a
// page that is missing at both stays a 404.
export async function servedCandidates(wpUrl, routes, importedRoutes) {
  const served = {};
  for (const route of routes) {
    const permalink = importedRoutes.get(route);
    if (permalink == null || permalink === route) continue;
    const from = new URL(route, wpUrl).href, to = new URL(permalink, wpUrl).href;
    if (await status(from) !== 404) continue;
    const answer = await status(to);
    if (answer >= 200 && answer < 300) served[from] = to;
  }
  return served;
}

// A client command (playwright.mjs clientCommand) that visits the pages `file`
// maps at their permalinks.
export const withCandidateRoutes = ([program, wrapper, entry, ...args], file) => [program, wrapper, entry, '--candidate-routes', file, ...args];

// Patch the Playwright the client itself resolves, before the client loads it.
const { IMPORT_LOOP_CANDIDATE_ROUTES: file, IMPORT_LOOP_CLIENT_ENTRY: entry } = process.env;
if (file && entry) {
  const served = new Map(Object.entries(JSON.parse(fs.readFileSync(file, 'utf8'))));
  const { chromium } = createRequire(entry)('playwright');
  const launch = chromium.launch.bind(chromium);
  chromium.launch = async (...args) => {
    const browser = await launch(...args);
    const newPage = browser.newPage.bind(browser);
    browser.newPage = async (...options) => {
      const page = await newPage(...options);
      const goto = page.goto.bind(page);
      page.goto = (url, ...rest) => goto(served.get(URL.parse(url)?.href) ?? url, ...rest);
      return page;
    };
    return browser;
  };
}
