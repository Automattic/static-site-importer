import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';

const CHECK = 'content_on_source_platform';

// Evaluate one imported page per entry of `pages` ({ route: body }) for a
// source at www.example.test on `platform`. `derived` routes were built from a
// template group and `assets` are the import's other files.
async function evaluate(t, pages, { platform = 'wix', requested, assets = {}, derived = [], missing = [] } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'source-platform-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const served = { ...pages, ...assets };
  const server = http.createServer((request, response) => {
    const found = Object.hasOwn(served, request.url) && !missing.includes(request.url);
    response.writeHead(found ? 200 : 404, { 'content-type': 'text/html' });
    response.end(found ? served[request.url] : 'Not found');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());

  const capture = path.join(dir, 'source/www.example.test');
  const write = (file, value) => {
    fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    fs.writeFileSync(path.join(dir, file), JSON.stringify(value));
  };
  const routes = Object.keys(pages), document = (route) => `website${route}index.html`;
  for (const route of routes) {
    fs.mkdirSync(path.dirname(path.join(capture, document(route))), { recursive: true });
    fs.writeFileSync(path.join(capture, document(route)), '<p>Captured</p>');
  }
  const url = (route) => `https://www.example.test${route}`;
  write('source/www.example.test/capture-receipt.json', {
    producer: { name: 'data-liberation', version: '0.62.28' }, source: { url: url('/'), platform }, reports: [],
    routes: routes.map((route) => ({ path: document(route), url: url(route) })),
    discoveryDiagnostics: derived.map((route) => ({ code: 'route_template_derived', url: url(route) })),
  });
  if (requested) write('source/www.example.test/source-request-attribution.json', { origins: requested.map((origin) => ({ origin, totals: {} })) });
  write('site/wp-content/static-site-importer/run/import-report.json', { materialization_receipt: {} });
  write('site/wp-content/static-site-importer/run/materialization-receipt.json', {
    skipped_targets: routes.map((route) => ({ source_path: document(route), wordpress_route: route })),
  });
  const { result } = await checkImport({
    url: url('/'), 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'),
    out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': [{ check: CHECK, cells: [{ route: null }] }],
  }, { serve: false });
  return { result, findings: result.findings.filter((f) => f.check === CHECK) };
}
const found = (findings) => findings.map((f) => [f.subject, f.occurrences.map((o) => [o.route, o.evidence.count])]);

const cases = [
  ['a frame on the platform', '<iframe src="https://www-example-test.filesusr.com/html/a.html"></iframe>', ['frame on filesusr.com']],
  ['an image left in srcset only', '<img src="/a.jpg" srcset="/a.jpg 1x, https://static.wixstatic.com/media/a.jpg/v1/fill/w_9,h_9/a.jpg 2x, https://static.wixstatic.com/media/a.jpg 3x">', ['image on wixstatic.com']],
  ["the source's own host", '<img src="https://example.test/a.jpg">', ['image on example.test']],
  ['a third-party map', '<iframe src="https://www.google.com/maps/embed?pb=1"></iframe>', []],
  ['a third-party video', '<iframe src="https://www.youtube.com/embed/abc"></iframe>', []],
  ['a plain link to the platform', '<a href="https://www-example-test.filesusr.com/ugd/a.pdf">Menu</a><a href="https://example.test/">Old site</a>', []],
  ['a third-party font service', '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=A:wght@400;700">', []],
  ['a host that only contains the name', '<img src="https://notwixstatic.com/a.jpg"><img src="https://wixstatic.com.example.org/a.jpg">', []],
  ['a hint, an inert script and markup that never loads', '<link rel="preconnect" href="https://static.wixstatic.com"><script type="text/plain" src="https://static.parastorage.com/a.js"></script><noscript><img src="https://static.wixstatic.com/a.jpg"></noscript><template><img src="https://static.wixstatic.com/a.jpg"></template>', []],
  ['media, scripts and stylesheets', '<video poster="https://static.wixstatic.com/p.jpg"><source src="//video.wixstatic.com/a.mp4"></video><audio src="https://static.wixstatic.com/a.mp3"></audio><script src="https://static.parastorage.com/a.js"></script><link rel="stylesheet" href="https://static.parastorage.com/a.css">',
    ['audio on wixstatic.com', 'image on wixstatic.com', 'script on parastorage.com', 'stylesheet on parastorage.com', 'video on wixstatic.com']],
  ['CSS in the page and in a stylesheet it imports', `<style>@import "/theme.css"; /* url(https://static.parastorage.com/off.png) */</style><p style="background: url('https://static.wixstatic.com/b.jpg')">Text</p>`,
    ['font on parastorage.com', 'image on wixstatic.com', 'stylesheet on parastorage.com']],
];

test('content an imported page loads from the source or its platform is reported', async (t) => {
  const route = (i) => `/case-${i}/`;
  const { result, findings } = await evaluate(t, Object.fromEntries(cases.map(([, body], i) => [route(i), `<!doctype html><body>${body}`])), {
    assets: { '/theme.css': '@import url(https://static.parastorage.com/more.css); @font-face { font-family: A; src: url(https://static.parastorage.com/a.woff2), url(https://static.parastorage.com/a.woff) } .a { background: url(/b.png) }' },
  });
  for (const [i, [name, , expected]] of cases.entries()) {
    assert.deepEqual(findings.filter((f) => f.occurrences.some((o) => o.route === route(i))).map((f) => f.subject).sort(), expected, name);
  }
  for (const f of findings) {
    assert.deepEqual([f.stage, f.owner_repo, f.severity], ['materialization', 'data-liberation-agent', f.subject.startsWith('font') ? 'advisory' : 'blocker'], f.subject);
    // Several candidates of one image, or formats of one font, are one resource.
    assert.ok(f.occurrences.every((o) => o.evidence.count === 1), f.subject);
  }
  assert.equal(findings.find((f) => f.subject === 'image on wixstatic.com').occurrences[0].evidence.urls.length, 2);
  assert.equal(result.coverage.find(({ check }) => check === CHECK).platform, 'wix');
  assert.equal(typeof result.timings_ms.source_platform, 'number');
});

test('a host named after the platform is known from the requests the capture recorded', async (t) => {
  const page = { '/': '<img src="https://media.tildacdn.com/a.png"><img src="https://cdn.other.com/a.png">' };
  assert.deepEqual(found((await evaluate(t, page, { platform: 'tilda' })).findings), []);
  const recorded = await evaluate(t, page, { platform: 'tilda', requested: ['https://thb.tildacdn.com', 'https://cdn.other.com'] });
  assert.deepEqual(found(recorded.findings), [['image on tildacdn.com', [['/', 1]]]]);
});

test('derived pages are read, and a page that is not served is unmeasured', async (t) => {
  const frame = '<iframe src="https://a.filesusr.com/html/a.html"></iframe>';
  const { result, findings } = await evaluate(t, { '/': frame + frame, '/product/': frame, '/gone/': frame }, { derived: ['/product/'], missing: ['/gone/'] });
  const [measured, gap] = ['frame on filesusr.com', 'source_platform'].map((subject) => findings.find((f) => f.subject === subject));
  assert.deepEqual(found([measured]), [['frame on filesusr.com', [['/', 2], ['/product/', 1]]]]);
  assert.ok(result.derived_routes.find(({ route }) => route === '/product/').checks.includes(CHECK));
  assert.deepEqual([gap.measured, gap.occurrences.map((o) => [o.route, o.evidence.error])], [false, [['/gone/', 'HTTP 404']]]);
  assert.equal(result.coverage.some(({ check }) => check === CHECK), false);
});
