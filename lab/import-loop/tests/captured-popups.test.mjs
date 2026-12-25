import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';

const at = 'data-blocks-engine-capture-';
// The captured page: a menu button only phones show, and two popups whose
// buttons share a label.
const source = `<!doctype html><meta name="viewport" content="width=device-width"><style>@media (min-width: 600px) { .phone { display: none } }</style><main>
<div class="phone"><button ${at}dialog-trigger="menu" ${at}disclosure-label="Open menu"></button></div>
<button ${at}dialog-trigger="join">Join</button><button ${at}dialog-trigger="join-2">Join</button></main>
<div hidden ${at}dialog-panel="menu"><a href="/">Our story</a></div>
<div hidden ${at}dialog-panel="join">Morning class form</div><div hidden ${at}dialog-panel="join-2">Evening class form</div>`;

// The imported page, without the captured keys. The menu shows only to a
// phone's user agent. `lost` popups have no panel; `unseen` ones open at 0x0.
const imported = ({ lost = false, unseen = false } = {}) => `<!doctype html><body><p>Morning class</p>
<div class="wp-block-acme-popup"><button data-for="menu" aria-label="Open menu" hidden>=</button><button data-for="a">Join</button><button data-for="b">Join</button></div>
${lost ? '' : [['menu', 'Our story'], ['a', 'Morning class form'], ['b', 'Evening class form']].map(([id, text]) => `<dialog id="${id}"${unseen ? ' style="display:none"' : ''}>${text}</dialog>`).join('')}
<script>if (/iPhone/.test(navigator.userAgent) && navigator.maxTouchPoints) document.querySelector('[data-for=menu]').hidden = false;
document.querySelectorAll('button').forEach((b) => b.onclick = () => document.getElementById(b.dataset.for)?.showModal());</script>`;

test('captured popups are opened on the imported page', { timeout: 180_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'captured-popups-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const pages = { '/lost/': imported({ lost: true }), '/unseen/': imported({ unseen: true }), '/working/': imported() };
  const server = http.createServer((request, response) => {
    response.writeHead(pages[request.url] ? 200 : 404, { 'content-type': 'text/html' });
    response.end(pages[request.url] ?? 'Not found');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());

  const capture = path.join(dir, 'source/example.test');
  const evaluate = async (routes) => {
    fs.rmSync(capture, { recursive: true, force: true });
    for (const route of routes) {
      fs.mkdirSync(path.join(capture, 'website', route), { recursive: true });
      fs.writeFileSync(path.join(capture, 'website', route, 'index.html'), source);
    }
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({
      producer: { name: 'data-liberation', version: '0.52.7' }, reports: [],
      routes: routes.map((route) => ({ path: `website${route}index.html`, url: `https://example.test${route}` })),
    }));
    const { result } = await checkImport({
      url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'),
      out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': [{ check: 'popup_does_not_open', cells: [{ route: null }] }],
    }, { serve: false });
    return result.findings.filter((f) => f.check === 'popup_does_not_open');
  };

  const findings = await evaluate(Object.keys(pages));
  const seen = Object.fromEntries(findings.map((f) => [f.subject, f.occurrences.map(({ route, width, evidence }) => [route, width, evidence.controls.map((c) => c.label)])]));
  const failing = (route) => [[route, 390, ['Open menu', 'Join', 'Join']], [route, 1440, ['Join', 'Join']]];
  assert.deepEqual(seen, { popup_opens_nothing: failing('/lost/'), popup_opens_invisibly: failing('/unseen/') });
  for (const finding of findings) assert.deepEqual([finding.owner_repo, finding.severity, finding.measured], ['blocks-engine', 'blocker', undefined]);
  assert.equal(findings[0].occurrences[0].evidence.controls[0].block, '.wp-block-acme-popup');

  // A page that is not served is unmeasured, for the tools lane.
  const gone = await evaluate(['/gone/']);
  assert.deepEqual(gone.map((f) => [f.measured, f.owner_repo, f.occurrences.map((o) => o.width)]), [[false, 'static-site-importer', [390, 1440]]]);
});
