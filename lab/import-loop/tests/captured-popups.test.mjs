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

// Serve the imported pages; returns a function that evaluates routes whose
// captured page is `captured`.
async function serve(t, pages, captured) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'captured-popups-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const server = http.createServer(async (request, response) => {
    // A page given as a function answers for itself.
    if (typeof pages[request.url] === 'function') return pages[request.url](request, response);
    response.writeHead(pages[request.url] ? 200 : 404, { 'content-type': 'text/html' });
    response.end(pages[request.url] ?? 'Not found');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());

  const capture = path.join(dir, 'source/example.test');
  return async (routes) => {
    fs.rmSync(capture, { recursive: true, force: true });
    for (const route of routes) {
      fs.mkdirSync(path.join(capture, 'website', route), { recursive: true });
      fs.writeFileSync(path.join(capture, 'website', route, 'index.html'), captured);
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
}

test('captured popups are opened on the imported page', { timeout: 180_000 }, async (t) => {
  const pages = { '/lost/': imported({ lost: true }), '/unseen/': imported({ unseen: true }), '/working/': imported() };
  const evaluate = await serve(t, pages, source);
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

test('a control the pointer passes through is judged by what a click there opens', { timeout: 180_000 }, async (t) => {
  const captured = `<!doctype html><meta name="viewport" content="width=device-width"><button ${at}dialog-trigger="join">Join</button><div hidden ${at}dialog-panel="join">Morning class form</div>`;
  // The button lets the pointer through to the block that holds it.
  const page = ({ style = '.wp-block-acme-popup button { pointer-events: none }', opener = 'button' } = {}) => `<!doctype html><meta name="viewport" content="width=device-width"><style>${style}</style>
<div class="wp-block-acme-popup"><button><span>Join</span></button></div><dialog>Morning class form</dialog>
<script>document.querySelector('${opener}').onclick = () => document.querySelector('dialog').showModal();</script>`;
  const evaluate = await serve(t, {
    '/dead/': page(),
    '/holder/': page({ opener: '.wp-block-acme-popup' }),
    '/covered/': page({ style: 'body::after { content: ""; position: fixed; inset: 0 }' }),
  }, captured);

  const [dead, ...others] = await evaluate(['/dead/', '/holder/']);
  assert.deepEqual(others, []);
  assert.deepEqual([dead.subject, dead.owner_repo, dead.measured], ['popup_opens_nothing', 'blocks-engine', undefined]);
  const control = { label: 'Join', block: '.wp-block-acme-popup', reason: 'opens_nothing', pointer_events: 'none' };
  assert.deepEqual(dead.occurrences.map(({ route, width, evidence }) => [route, width, evidence.controls]), [['/dead/', 390, [control]], ['/dead/', 1440, [control]]]);

  // Something else on top of the control is not the control's own state: unmeasured.
  const covered = await evaluate(['/covered/']);
  assert.deepEqual(covered.map((f) => [f.subject, f.measured, f.evidence.unjudged.map((c) => c.reason)]), [['captured_popups', false, ['click_failed']]]);
});

test('a popup is opened on a phone page wider than the screen', { timeout: 180_000 }, async (t) => {
  // The phone shows part of the page's viewport, so the button it scrolls to
  // is not where the page's own coordinates put it.
  const body = (attributes = '') => `<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><h2 style="width: 900px; height: 3000px">Story</h2><button${attributes}>Share</button><div style="height: 900px"></div>`;
  const captured = `${body(` ${at}dialog-trigger="share"`)}<div hidden ${at}dialog-panel="share">Copy the link</div>`;
  const page = (style = '') => `${body()}<dialog>Copy the link</dialog><style>${style}</style><script>document.querySelector('button').onclick = () => document.querySelector('dialog').showModal();</script>`;
  const evaluate = await serve(t, { '/wide/': page(), '/covered/': page('body::after { content: ""; position: fixed; inset: 0 }') }, captured);
  const findings = await evaluate(['/wide/', '/covered/']);
  const cells = findings.flatMap((f) => f.occurrences.map(({ route, width, evidence }) => [route, width, evidence.unjudged?.map((c) => c.reason)]));
  assert.deepEqual(cells, [['/covered/', 390, ['click_failed']], ['/covered/', 1440, ['click_failed']]]);
});

test('buttons that share one captured key are each opened', { timeout: 180_000 }, async (t) => {
  // A source that repeats an id captures both of its buttons under one key.
  // A phone shows only the second.
  const button = (id) => `<button class="${id}" ${at}dialog-trigger="share">Share</button>`;
  const style = '<meta name="viewport" content="width=device-width"><style>@media (max-width: 600px) { .above { display: none } }</style>';
  const captured = `<!doctype html>${style}${button('above')}<p>Story</p>${button('below')}<div hidden ${at}dialog-panel="share">Copy the link</div>`;
  const page = (dead = 'none') => `<!doctype html>${style}${button('above')}<p>Story</p>${button('below')}<dialog>Copy the link</dialog>
<script>document.querySelectorAll('button:not(.${dead})').forEach((b) => b.onclick = () => document.querySelector('dialog').showModal());</script>`;
  const evaluate = await serve(t, { '/working/': page(), '/above/': page('above'), '/below/': page('below') }, captured);
  const findings = await evaluate(['/working/', '/above/', '/below/']);
  const cells = findings.flatMap((f) => f.occurrences.map(({ route, width, evidence }) => [f.subject, route, width, evidence.controls?.length]));
  assert.deepEqual(cells, [['popup_opens_nothing', '/below/', 390, 1], ['popup_opens_nothing', '/above/', 1440, 1], ['popup_opens_nothing', '/below/', 1440, 1]]);
});

test('a store button that submits a form is judged by the page the form returns', { timeout: 240_000 }, async (t) => {
  // The source opened a cart panel. A store adds the product by sending a form,
  // and answers on the same address, here later than the check's own patience.
  const captured = `<!doctype html><meta name="viewport" content="width=device-width"><button ${at}dialog-trigger="cart">Add to cart</button><div hidden ${at}dialog-panel="cart">Your basket holds</div>`;
  const store = (answer) => (request, response) => {
    const page = (message = '') => {
      response.writeHead(200, { 'content-type': 'text/html' });
      response.end(`<!doctype html><meta name="viewport" content="width=device-width">${message}<form method="post"><button class="wp-block-acme-buy">Add to cart</button></form>`);
    };
    request.resume();
    if (request.method === 'POST') setTimeout(() => page(answer), 3_000); else page();
  };
  const evaluate = await serve(t, {
    '/told/': store('<div role="alert">Mug was added to your cart.</div>'),
    '/silent/': store(''),
    '/hidden/': store('<div role="alert" style="display:none">Mug was added to your cart.</div>'),
  }, captured);
  const findings = await evaluate(['/told/', '/silent/', '/hidden/']);
  const cells = findings.flatMap((f) => f.occurrences.map(({ route, width, evidence }) => [f.subject, route, width, evidence.controls?.map((c) => [c.reason, c.submitted]) ?? evidence.unjudged]));
  const nothing = (route, width) => ['popup_opens_nothing', route, width, [['opens_nothing', true]]];
  assert.deepEqual(cells, [nothing('/hidden/', 390), nothing('/silent/', 390), nothing('/hidden/', 1440), nothing('/silent/', 1440)]);
});
