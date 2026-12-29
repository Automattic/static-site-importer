import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { chromium } from 'playwright';
import { withAuthoringProbe } from '../../../lib/authoring-parity.mjs';
import { listingNewPost } from '../listing-new-post.mjs';
import { compareImports } from '../progress.mjs';

let browser;
before(async () => {
  browser = await chromium.launch(process.env.LISTING_TEST_CHROMIUM ? { executablePath: process.env.LISTING_TEST_CHROMIUM } : {});
});
after(async () => { await browser?.close(); });

const title = 'Listing probe fixture';
const links = '<main><a href="/entry-a/">First</a><a href="/entry-b/">Second</a></main>';

// The older entry's text box lies over the new title in each of these. A
// collapsed box paints none of it, unless the text is positioned outside it.
const older = {
  piled: '<h2 style="position:absolute;top:20px;margin:0">Older entry</h2>',
  collapsed: '<div style="position:absolute;top:0;height:10px;overflow:hidden"><h2 style="margin:20px 0 0">Older entry</h2></div>',
  escaped: '<div style="height:10px;overflow:hidden"><h2 style="position:absolute;top:20px;margin:0">Older entry</h2></div>',
};

async function fixture(t, mode, run) {
  const captureRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'listing-probe-'));
  t.after(() => fs.rmSync(captureRoot, { recursive: true, force: true }));
  const files = mode === 'related' ? { 'entry-a': links.replace('/entry-a/', '/entry-c/') } : mode === 'teaser' ? { '': links } : mode === 'filtered' ? { journal: links.replace('/entry-a/', '/entry-c/') } : { journal: links };
  if (mode === 'member') {
    const articles = ['a', 'b'].map(key => ({ '@type': 'Article', url: `https://capture.invalid/entry-${key}/` }));
    const profile = { '@context': 'https://schema.org', '@type': 'ProfilePage', mainEntity: { '@type': 'Person', name: 'Mira Baker' }, hasPart: articles };
    files.journal = `<head><script type="application/ld+json">${JSON.stringify(profile)}</script></head><body>${links}</body>`;
  }
  if (mode === 'archives') Object.assign(files, { 'topics/one': '', 'labels/one': '', 'writers/one': '' });
  const routes = Object.entries(files).map(([route, html]) => {
    const file = `website/${route ? `${route}/` : ''}index.html`;
    fs.mkdirSync(path.dirname(path.join(captureRoot, file)), { recursive: true });
    fs.writeFileSync(path.join(captureRoot, file), html);
    return { path: file, url: `https://capture.invalid/${route ? `${route}/` : ''}` };
  });
  let publications = 0, published = false, cleanups = 0;
  const inventory = {
    posts: ['a', 'b', 'c'].map((key, id) => ({ id: id + 1, url: `https://wp.invalid/entry-${key}/` })),
    archives: mode === 'archives' ? {
      category: [{ id: 11, url: 'https://wp.invalid/category/default/' }, { id: 12, url: 'https://wp.invalid/category/one/' }],
      post_tag: [{ id: 13, url: 'https://wp.invalid/labels/one/' }],
      author: [{ id: 14, url: 'https://wp.invalid/writers/one/' }],
    } : {},
    past_dates: mode === 'past-month' ? ['https://wp.invalid/journal/'] : [],
  };
  const server = http.createServer(async (req, res) => {
    if (req.method === 'POST') {
      const body = JSON.parse(await Array.fromAsync(req).then(chunks => Buffer.concat(chunks).toString()));
      res.setHeader('Content-Type', 'application/json');
      if (body.operation === 'listing_inventory') return res.end(JSON.stringify(inventory));
      publications++;
      published = true;
      if (mode === 'archives') assert.deepEqual(body.listing, { category: 12, post_tag: 13, author: 14 });
      if (mode === 'publish-error') res.statusCode = 500;
      return res.end(JSON.stringify({ id: 4, title }));
    }
    if (req.url === '/journal/' && mode === 'unreachable') res.statusCode = 503;
    const show = published && ['live', 'archives', 'phone-fixed', 'error'].includes(mode) || mode in older;
    const hide = mode === 'phone-fixed' && /iPhone/.test(req.headers['user-agent']);
    res.setHeader('Content-Type', 'text/html');
    res.end(`<!doctype html><meta name="viewport" content="width=device-width"><style>@media (hover: none) and (pointer: coarse) { .phone-copy { display: none; } }</style>${show ? `<main class="${hide ? 'phone-copy' : ''}"><h2>${title}</h2>${older[mode] ?? '<h2>Older entry</h2>'}</main>` : links}`);
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  t.after(() => new Promise(resolve => server.close(resolve)));
  const wpUrl = `http://127.0.0.1:${server.address().port}`;
  const wp = (command, code) => {
    assert.equal(command, 'eval');
    if (code.includes('wp_mkdir_p')) return JSON.stringify({ url: `${wpUrl}/probe` });
    assert.match(code, /ssi_authoring_cleanup\(\)/);
    cleanups++;
    published = false;
    return '{}';
  };
  const measure = () => withAuthoringProbe({ wp, browser }, async (page, endpoint) => {
    const result = await listingNewPost({ browser, page, endpoint, inScope: () => true, wpUrl, captureRoot, receipt: { routes }, sourceUrl: 'https://capture.invalid/',
      importedRoutes: new Map([['/topics/one/', '/category/one/']]), importReport: { diagnostics: [{ type: 'wordpress_site_plan_listing_query_declined', source_path: 'journal/index.html', context: { reason_code: 'query_not_supported' } }] } });
    if (mode === 'error') throw new Error('after observation');
    return result;
  });
  await run(measure);
  assert.equal(publications, ['related', 'teaser', 'filtered', 'member', 'past-month'].includes(mode) ? 0 : 1);
  assert.equal(cleanups, 1);
  assert.equal(published, false);
}

for (const [mode, widths] of [['fixed', [1440, 390]], ['live', []], ['phone-fixed', [390]], ['piled', [1440, 390]], ['collapsed', []], ['escaped', [1440, 390]], ['archives', []]]) {
  test(`${mode} listing reports only missing visible titles`, async (t) => fixture(t, mode, async (measure) => {
    const { result } = await measure();
    assert.equal(result.measured, true);
    assert.equal(result.findings.length, widths.length ? 1 : 0);
    if (widths.length) {
      const [finding] = result.findings;
      assert.equal(finding.check, 'listing_new_post');
      assert.equal(finding.owner_repo, 'blocks-engine');
      assert.equal(finding.route, '/journal/');
      assert.deepEqual(finding.evidence.widths, widths);
      assert.equal(finding.evidence.reason_code, 'query_not_supported');
    }
  }));
}

for (const mode of ['related', 'teaser', 'filtered', 'member', 'past-month']) {
  test(`${mode} selection is not probed`, async (t) => fixture(t, mode, async (measure) => {
    assert.deepEqual((await measure()).result, { findings: [], measured: true, listings: 0 });
  }));
}

test('unreachable listing is unmeasured', async (t) => fixture(t, 'unreachable', async (measure) => {
  const { result } = await measure();
  assert.equal(result.findings.length, 1);
  assert.equal(result.findings[0].measured, false);
  assert.equal(result.measured, false);
}));

for (const [mode, error] of [['error', /after observation/], ['publish-error', /create failed/]]) {
  test(`shared cleanup runs after ${mode}`, async (t) => fixture(t, mode, async (measure) => {
    await assert.rejects(measure, error);
  }));
}

test('a legacy evaluation is not a measured baseline for the listing check', () => {
  const before = { routes: ['/journal/'], findings: [], visual: [] };
  const after = { ...before, coverage: [{ check: 'listing_new_post', status: 'measured' }], findings: [{ signature: 'listing', severity: 'blocker', check: 'listing_new_post', occurrences: [{ route: '/journal/' }] }] };
  assert.deepEqual(compareImports(before, after).blockers.newly_measured, [{ signature: 'listing', count: 1 }]);
});
