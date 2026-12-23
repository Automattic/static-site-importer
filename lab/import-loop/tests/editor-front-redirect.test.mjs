// The editor checks save an edit and open the page's URL to see it. A URL can
// answer 200 with another document (a redirect rule to a product, an empty
// checkout): the edit cannot show there, so the check is unmeasured and names
// both URLs. A redirect that still serves the edited page is measured.
import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { loadFront } from '../editor.mjs';

const EDITED = 7;
const body = (classes) => `<body class="${classes}"><p>Text</p></body>`;
const shortlink = (id) => `<head><link rel="shortlink" href="/?p=${id}"></head>`;
const site = {
  '/': body(`home wp-singular page-template-default page page-id-${EDITED}`),
  '/about/': body(`page page-id-${EDITED}`),
  '/about': { to: '/about/' },
  '/home/': { to: '/' },
  '/shop/bass/': { to: '/product/bass/' },
  '/product/bass/': body('single-product postid-70'),
  '/checkout/': { to: '/cart/' },
  // A child of the edited page names it as its parent only.
  '/cart/': body(`page page-child parent-pageid-${EDITED} page-id-8`),
  '/linked/': { to: '/linked-page/' },
  '/linked-page/': shortlink(EDITED) + body(''),
  '/linked-away/': { to: '/linked-other/' },
  '/linked-other/': shortlink(8) + body(''),
  // Themes that print neither id.
  '/plain/': body(''),
  '/plain': { to: '/plain/' },
  '/Caf%c3%a9': { to: '/caf%C3%A9/' },
  '/caf%C3%A9/': body(''),
  '/plain-away/': { to: '/plain/' },
  '/?page_id=7': { to: '/plain/' },
};

const cases = [
  ['a page redirected to a product', '/shop/bass/', '/product/bass/'],
  ['a page redirected to another page', '/checkout/', '/cart/'],
  ['a shortlink that names another page', '/linked-away/', '/linked-other/'],
  ['another address, with no id printed', '/plain-away/', '/plain/'],
  ['a plain permalink that loses its page id', '/?page_id=7', '/plain/'],
  ['the page itself', '/about/'],
  ['a trailing-slash redirect to itself', '/about'],
  ['the front page', '/'],
  ['a redirect to the front page that serves it', '/home/'],
  ['a shortlink that names the page', '/linked/'],
  ['a trailing-slash redirect, with no id printed', '/plain'],
  ['a canonical spelling, with no id printed', '/Caf%c3%a9'],
];

test('a front end that is not the edited page is unmeasured', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const server = http.createServer((request, response) => {
    const page = site[request.url];
    if (page?.to) response.writeHead(301, { location: page.to }).end();
    else response.writeHead(page ? 200 : 404, { 'content-type': 'text/html; charset=utf-8' }).end(page && `<!doctype html>${page}`);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  try {
    const base = `http://127.0.0.1:${server.address().port}`;
    const tab = await browser.newPage();
    for (const [name, route, other] of cases) await t.test(name, async () => {
      const error = await loadFront(tab, base + route, EDITED).then(() => null, (thrown) => thrown);
      if (!other) { assert.equal(error, null); return; }
      assert.equal(error?.unmeasured, true, 'reported as unmeasured');
      assert.ok(error.message.includes(`requested ${base}${route}, served ${base}${other}`), error.message);
    });
    await t.test('a URL opened for no page only has to answer', () => loadFront(tab, `${base}/shop/bass/`));
  } finally {
    await browser.close();
    server.closeAllConnections();
    await new Promise((resolve) => server.close(resolve));
  }
});
