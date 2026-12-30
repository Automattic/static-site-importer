import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';

const TABS = [['Press', ['Quarterly results announced']], ['Events', ['Annual meeting in Oslo']], ['Awards', ['Best carrier of the year']]];
// An "all" tab repeats every other panel, so no text is only in one of them.
TABS.push(['Latest', TABS.flatMap(([, texts]) => texts)]);
const panel = (texts) => texts.map((text) => `<p>${text}</p>`).join('');
const footer = '<footer>Annual meeting in Oslo</footer>';
const source = `<!doctype html><main><div id="tabs" role="tablist">${TABS.map(([label], i) => `<button role="tab" id="t${i}" aria-controls="p${i}">${label}</button>`).join('')}</div>${TABS.map(([, texts], i) => `<div role="tabpanel" id="p${i}"${i ? ' hidden' : ''}>${panel(texts)}</div>`).join('')}</main>${footer}`;

// An imported page: `labels` have a control; `script` makes them work. No
// roles or source ids, so only labels and text can find the tabs. The controls
// are transparent until `entrance`, a script, shows them; those pages have no
// menu, whose link would stand in for a tab of the same name.
const imported = ({ labels = TABS.map(([label]) => label), works = true, stacked = false, entrance = null }) => `<!doctype html><body>${entrance === null ? '<nav><a href="/events/">Events</a></nav>' : ''}<div class="wp-block-group"><div class="wp-block-acme-switcher is-layout-flow">
<div${entrance === null ? '' : ' id="enter" style="opacity:0;transition:opacity .3s"'}>${labels.map((label) => `<button>${label}</button>`).join('')}</div>
${TABS.map(([label, texts], i) => `<section data-for="${label}"${i && !stacked ? ' style="display:none"' : ''}>${panel(texts)}</section>`).join('')}</div></div>${footer}
${works ? `<script>document.querySelectorAll('button').forEach((b) => b.onclick = () => setTimeout(() => document.querySelectorAll('section').forEach((s) => s.style.display = s.dataset.for === b.textContent ? '' : 'none'), 200));</script>` : ''}${entrance ? `<script>${entrance}</script>` : ''}`;

const component = {
  selector: '#tabs', kind: 'tabs', initial: 'tab-0', status: 'captured', viewport: { width: 768, height: 900 },
  states: TABS.map(([, texts], i) => ({ id: `tab-${i}`, html: `<div role="tabpanel" id="p${i}">${panel(texts)}</div>` })),
  transitions: [1, 2, 3].map((i) => ({ from: `tab-${i - 1}`, to: `tab-${i}`, trigger: { selector: `#t${i}`, action: 'click' } })),
};

// Serve `pages` (route to HTML) as the import of a capture with the same routes.
async function site(t, pages, { routes = Object.keys(pages), documents }) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'captured-tabs-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const loads = [];
  const server = http.createServer((request, response) => {
    if (request.headers['sec-fetch-dest'] === 'document') loads.push(request.url);
    response.writeHead(pages[request.url] ? 200 : 404, { 'content-type': 'text/html' });
    response.end(pages[request.url] ?? 'Not found');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const write = (file, content) => {
    const at = path.join(dir, 'source/example.test', file);
    fs.mkdirSync(path.dirname(at), { recursive: true });
    fs.writeFileSync(at, typeof content === 'string' ? content : JSON.stringify(content));
  };
  for (const route of routes) write(`website${route}index.html`, documents(route));
  write('capture-receipt.json', {
    producer: { name: 'data-liberation', version: '0.52.7' }, reports: ['interaction-states.json'],
    routes: routes.map((route) => ({ path: `website${route}index.html`, url: `https://example.test${route}` })),
  });
  const evaluate = async () => (await checkImport({
    url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'),
    out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': [{ check: 'tabs_do_not_switch', cells: [{ route: null }] }],
  }, { serve: false })).result;
  return { write, evaluate, loads };
}

test('captured tabs are clicked on the imported page', { timeout: 120_000 }, async (t) => {
  const pages = {
    '/working/': imported({}),
    '/dead/': imported({ works: false }),
    '/stacked/': imported({ works: false, stacked: true }),
    '/missing/': imported({ labels: ['Press', 'Awards', 'Latest'] }),
    '/entering/': imported({ entrance: "new IntersectionObserver(([{ isIntersecting, target }]) => isIntersecting && setTimeout(() => { target.style.opacity = 1; }, 700)).observe(document.querySelector('#enter'));" }),
    '/never-enters/': imported({ entrance: '' }),
  };
  const routes = [...Object.keys(pages), '/gone/'];
  const { write, evaluate, loads } = await site(t, pages, { routes, documents: () => source });

  write('interaction-states.json', { sharedComponents: { shared: component }, pages: routes.map((route) => ({ sourceUrl: `https://example.test${route}`, components: [{ ref: 'shared' }] })) });
  const result = await evaluate();
  const [finding, ...others] = result.findings.filter((f) => f.check === 'tabs_do_not_switch' && f.measured !== false);
  assert.ok(finding, 'dead tabs are a finding');
  assert.deepEqual(others, []);
  assert.deepEqual([finding.owner_repo, finding.severity], ['blocks-engine', 'blocker']);
  const block = '.wp-block-acme-switcher';
  const seen = Object.fromEntries(finding.occurrences.map(({ route, evidence }) => [route, evidence.tabs.map((tab) => [tab.label, tab.reason, tab.block, tab.width])]));
  assert.deepEqual(seen, {
    '/dead/': [['Events', 'does_not_switch', block, 768], ['Awards', 'does_not_switch', block, 768], ['Latest', 'does_not_switch', block, 768]],
    '/stacked/': ['Events', 'Awards', 'Latest'].map((label) => [label, 'does_not_switch', block, 768]),
    '/missing/': [['Events', 'trigger_missing', block, 768]],
    '/never-enters/': ['Events', 'Awards', 'Latest', 'Press'].map((label) => [label, 'trigger_missing', null, 768]),
  });
  // A page that is not served is unmeasured, for the tools lane.
  const [gap] = result.findings.filter((f) => f.check === 'tabs_do_not_switch' && f.measured === false);
  assert.deepEqual([gap.owner_repo, gap.occurrences.map((o) => o.route)], ['static-site-importer', ['/gone/']]);
  assert.deepEqual(loads.sort(), [...routes].sort(), 'one page load per route');

  // So is evidence that cannot be read.
  write('interaction-states.json', '{');
  const unread = (await evaluate()).findings.filter((f) => f.check === 'tabs_do_not_switch');
  assert.deepEqual(unread.map((f) => [f.measured, f.occurrences[0].route]), [[false, null]]);
});

// The capture recorded one state of each set here, or no set at all: the
// captured page's own ARIA tabs say what must be reachable.
test('tabs the capture could not drive are read from the captured page', { timeout: 120_000 }, async (t) => {
  const LABELS = TABS.map(([label]) => label);
  const ariaTabs = ({ attrs = '', tab = (label, i) => `<button role="tab" aria-controls="p${i}">${label}</button>`, texts = (i) => TABS[i][1] } = {}) => `<!doctype html><style>.panel{display:none}.panel.active{display:block}@media(min-width:600px){.phone{display:none}}</style>
<main ${attrs}><div role="tablist">${LABELS.map(tab).join('')}</div>${LABELS.map((_, i) => `<section class="panel${i ? '' : ' active'}" id="p${i}">${panel(texts(i))}</section>`).join('')}</main>${footer}`;
  const link = (label, i) => `<a role="tab" aria-controls="p${i}" href="https://elsewhere.test/${i}" target="_blank">${label}</a>`;
  const linked = ariaTabs({ tab: link });
  const script = (prevent) => `<script>document.querySelectorAll('[role=tab]').forEach((tab) => tab.addEventListener('click', (event) => { ${prevent ? 'event.preventDefault();' : ''} }));</script>`;
  // An import that made a button linking elsewhere of each tab.
  const buttons = `<!doctype html><body><div class="wp-block-buttons">${LABELS.map((label, i) => `<div class="wp-block-button"><a class="wp-block-button__link" href="https://elsewhere.test/${i}" target="_blank">${label}</a></div>`).join('')}</div>
${TABS.map(([, texts], i) => `<div class="wp-block-group"${i ? ' style="display:none"' : ''}>${panel(texts)}</div>`).join('')}`;
  // Core tabs: other ids and markup, here entering with the scroll.
  const coreTabs = `<!doctype html><style>.enter{opacity:0}</style><body><div style="height:3000px"></div><div class="wp-block-tabs"><div class="wp-block-tab-list enter" role="tablist">${LABELS.map((label, i) => `<button type="button" role="tab" id="tab__x${i}" aria-controls="x${i}"><span>${label}</span></button>`).join('')}</div>
<div class="wp-block-tab-panels">${TABS.map(([, texts], i) => `<section class="wp-block-tab-panel" role="tabpanel" id="x${i}"${i ? ' hidden' : ''}>${panel(texts)}</section>`).join('')}</div></div>
<script>document.querySelectorAll('button').forEach((b) => b.onclick = () => document.querySelectorAll('section').forEach((s) => s.hidden = s.id !== b.getAttribute('aria-controls')));
new IntersectionObserver(([{ isIntersecting, target }]) => isIntersecting && target.classList.remove('enter')).observe(document.querySelector('.enter'));</script>`;
  const dead = imported({ works: false });
  const cases = {
    // [captured page, import, the page with its scripts]
    '/links/': [linked, buttons, linked + script(true)],
    '/core/': [linked, coreTabs, linked + script(true)],
    '/unrecorded/': [ariaTabs(), dead],
    '/phone/': [ariaTabs({ attrs: 'class="phone"' }), dead],
    // Nothing to hold the import to.
    '/hidden/': [ariaTabs({ attrs: 'hidden' }), dead],
    '/navigates/': [linked, buttons, linked + script(false)],
    '/one-panel/': [ariaTabs({ tab: (label) => `<button role="tab" aria-controls="p0">${label}</button>` }), dead],
    '/filled-later/': [ariaTabs({ texts: (i) => (i ? [] : TABS[0][1]) }), dead],
    '/dots/': [ariaTabs({ tab: (label, i) => `<button role="tab" aria-controls="p${i}" aria-label="Slide ${i + 1}"></button>` }), dead],
  };
  const routes = Object.keys(cases);
  const { write, evaluate } = await site(t, Object.fromEntries(routes.map((route) => [route, cases[route][1]])), { documents: (route) => cases[route][0] });
  for (const route of routes) if (cases[route][2]) write(`html/${route.slice(1).replaceAll('/', '--')}.html`, cases[route][2]);
  const undriven = { selector: 'main > div:nth-of-type(1)', kind: 'tabs', initial: 'tab-0', status: 'unsupported', reason: 'activation did not reveal a classified state', states: [{ id: 'tab-0', html: `<section class="panel active" id="p0">${panel(TABS[0][1])}</section>` }], transitions: [] };
  write('interaction-states.json', { pages: routes.map((route) => ({ sourceUrl: `https://example.test${route}`, components: route === '/unrecorded/' ? [] : [undriven] })) });

  const result = await evaluate();
  const findings = result.findings.filter((f) => f.check === 'tabs_do_not_switch');
  const seen = Object.fromEntries(findings.map((f) => [f.owner_repo, Object.fromEntries(f.occurrences.map(({ route, evidence }) => [route, evidence.tabs.map((tab) => [tab.label, tab.reason, tab.navigates_to ?? null, tab.width])]))]));
  const failed = (width, to = () => null) => LABELS.slice(1).map((label, i) => [label, 'does_not_switch', to(i + 1), width]);
  assert.deepEqual(seen, {
    'data-liberation-agent': { '/links/': failed(1440, (i) => `https://elsewhere.test/${i}`), '/phone/': failed(390) },
    'blocks-engine': { '/unrecorded/': failed(1440) },
  });
  assert.ok(findings.every((f) => f.severity === 'blocker' && f.measured !== false));
  // What it could not judge is said, not passed over.
  const { status, not_judged: notJudged } = result.coverage.find(({ check }) => check === 'tabs_do_not_switch');
  assert.equal(status, 'measured');
  assert.deepEqual(Object.fromEntries(notJudged.map(({ route, reason }) => [route, reason])), {
    '/navigates/': 'source_tabs_are_links',
    ...Object.fromEntries(['/hidden/', '/one-panel/', '/filled-later/', '/dots/'].map((route) => [route, undriven.reason])),
  });
});
