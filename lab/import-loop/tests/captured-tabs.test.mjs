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
// roles or source ids, so only labels and text can find the tabs.
const imported = ({ labels = TABS.map(([label]) => label), works = true, stacked = false }) => `<!doctype html><body><nav><a href="/events/">Events</a></nav><div class="wp-block-group"><div class="wp-block-acme-switcher is-layout-flow">
<div>${labels.map((label) => `<button>${label}</button>`).join('')}</div>
${TABS.map(([label, texts], i) => `<section data-for="${label}"${i && !stacked ? ' style="display:none"' : ''}>${panel(texts)}</section>`).join('')}</div></div>${footer}
${works ? `<script>document.querySelectorAll('button').forEach((b) => b.onclick = () => setTimeout(() => document.querySelectorAll('section').forEach((s) => s.style.display = s.dataset.for === b.textContent ? '' : 'none'), 200));</script>` : ''}`;

const component = {
  selector: '#tabs', kind: 'tabs', initial: 'tab-0', status: 'captured', viewport: { width: 768, height: 900 },
  states: TABS.map(([, texts], i) => ({ id: `tab-${i}`, html: `<div role="tabpanel" id="p${i}">${panel(texts)}</div>` })),
  transitions: [1, 2, 3].map((i) => ({ from: `tab-${i - 1}`, to: `tab-${i}`, trigger: { selector: `#t${i}`, action: 'click' } })),
};

test('captured tabs are clicked on the imported page', { timeout: 120_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'captured-tabs-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (file, content) => {
    fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true });
    fs.writeFileSync(path.join(dir, file), typeof content === 'string' ? content : JSON.stringify(content));
  };
  const pages = {
    '/working/': imported({}),
    '/dead/': imported({ works: false }),
    '/stacked/': imported({ works: false, stacked: true }),
    '/missing/': imported({ labels: ['Press', 'Awards', 'Latest'] }),
  };
  const loads = [];
  const server = http.createServer((request, response) => {
    if (request.headers['sec-fetch-dest'] === 'document') loads.push(request.url);
    response.writeHead(pages[request.url] ? 200 : 404, { 'content-type': 'text/html' });
    response.end(pages[request.url] ?? 'Not found');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());

  const routes = [...Object.keys(pages), '/gone/'];
  const capture = 'source/example.test';
  for (const route of routes) write(`${capture}/website${route}index.html`, source);
  write(`${capture}/capture-receipt.json`, {
    producer: { name: 'data-liberation', version: '0.52.7' }, reports: ['interaction-states.json'],
    routes: routes.map((route) => ({ path: `website${route}index.html`, url: `https://example.test${route}` })),
  });
  const evaluate = async () => (await checkImport({
    url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'),
    out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': [{ check: 'tabs_do_not_switch', cells: [{ route: null }] }],
  }, { serve: false })).result;

  write(`${capture}/interaction-states.json`, { sharedComponents: { shared: component }, pages: routes.map((route) => ({ sourceUrl: `https://example.test${route}`, components: [{ ref: 'shared' }] })) });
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
  });
  // A page that is not served is unmeasured, for the tools lane.
  const [gap] = result.findings.filter((f) => f.check === 'tabs_do_not_switch' && f.measured === false);
  assert.deepEqual([gap.owner_repo, gap.occurrences.map((o) => o.route)], ['static-site-importer', ['/gone/']]);
  assert.deepEqual(loads.sort(), [...routes].sort(), 'one page load per route');

  // So is evidence that cannot be read.
  write(`${capture}/interaction-states.json`, '{');
  const unread = (await evaluate()).findings.filter((f) => f.check === 'tabs_do_not_switch');
  assert.deepEqual(unread.map((f) => [f.measured, f.occurrences[0].route]), [[false, null]]);
});
