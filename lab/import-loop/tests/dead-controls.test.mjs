import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';

const at = 'data-blocks-engine-capture-';
const CLAMP = 'display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:1;overflow:hidden;width:200px';
const TEXT = 'A long description of the service that goes on for several lines and ends with the price.';
const more = (n = '') => `<p id="more${n}" style="${CLAMP}">${TEXT}</p><button aria-expanded="false" aria-controls="more${n}">Show more</button>`;
const NO_RECORD = 'data-liberation-agent', ENGINE = 'blocks-engine';

// The entrance first intersects when the check centers the button, not on its
// initial viewport-at-a-time scroll. Opacity stays above zero inside it.
const entrance = (placement, delay, end) => {
  const button = `<button>Read details (${placement}, ${end})</button>`;
  const reveal = placement === 'reveal';
  return `<style>body { min-height: 300vh } section { position: absolute; top: ${reveal ? '20' : '85'}vh }
  #entrance { opacity: .7; transition: opacity ${delay}ms linear } #entrance.running { opacity: 1 }</style>
  <section>${placement === 'inside' ? '' : button}<div id="entrance" ${at}viewport-entrance='{"attributes":{"data-motion-enter":{"before":null,"after":"done"}}}' ${reveal ? 'hidden' : ''}>${placement === 'inside' ? button : 'More details'}</div></section>
  <script>const el = document.querySelector('#entrance');
  const done = () => el.setAttribute('data-motion-enter', 'done');
  const observer = new IntersectionObserver(([entry]) => {
    if (!entry.isIntersecting) return;
    observer.disconnect();
    ${end === 'timer' ? `setTimeout(done, ${delay});` : "el.addEventListener('transitionend', done, { once: true }); el.classList.add('running');"}
  }, { rootMargin: '-140px 0px' });
  observer.observe(el);
  ${reveal ? "document.querySelector('button').onclick = () => { el.hidden = false; };" : ''}
  </script>`;
};

const stepper = (less, input, more, script) => `<div><button>${less}</button><input type="number" ${input}><button>${more}</button></div><output></output>
<script>const [minus, plus] = document.querySelectorAll('button'), input = document.querySelector('input'); ${script}</script>`;

// Each case: the imported page, the captured page when it differs, and the
// dead controls as [label, count, owner]. One control is pressed on three pages,
// so a name repeats on no more.
const cases = {
  dead: { page: '<button>Comment</button><span id="label">Add to list</span><span role="button" tabindex="0" aria-labelledby="label">+</span>', dead: [['Comment', 1, NO_RECORD], ['Add to list', 1, NO_RECORD]] },
  copies: { page: '<div class="wp-block-acme-card"><button>Like 3</button></div>'.repeat(3), dead: [['Like 3', 3, NO_RECORD]] },
  toggle: { page: `${more()}<script>document.querySelector('button').onclick = (e) => e.target.previousElementSibling.removeAttribute('style')</script>`, dead: [] },
  late_toggle: { page: '<button onclick="setTimeout(() => document.querySelector(\'p\').hidden = false, 400)">Open</button><p hidden>Text</p>', dead: [] },
  navigates: { page: '<a onclick="location.href = \'/elsewhere/\'">Details</a><button onclick="history.back()">Back</button>', dead: [] },
  opens_window: { page: '<button onclick="window.open(\'https://share.example/\')">Share</button>', dead: [] },
  inert_in_source: { page: '<button>Badge</button><button>Follow</button>', captured: `<button ${at}inert-control="true">Badge</button><button>Follow</button>`, dead: [['Follow', 1, NO_RECORD]] },
  // Timers, animation frames, a CSS animation and a video-like event all run.
  animated: { page: `<style>@keyframes spin { to { transform: rotate(1turn) } } i { display: block; width: 9px; height: 9px; animation: spin 1s infinite }</style>
<i></i><b></b><em></em><div class="slides" style="overflow:auto;width:50px"><p style="width:900px">Slides</p></div><button>Like</button>
<script>let n = 0; const next = () => { document.querySelector('b').textContent = n++; document.querySelector('.slides').scrollLeft = n % 2 * 50; fetch('/poll/' + n); setTimeout(next, 170); }; next();
setInterval(() => document.body.append(document.createElement('hr')), 700);
const spin = () => { document.querySelector('em').style.marginLeft = n + performance.now() % 50 + 'px'; requestAnimationFrame(spin); }; spin();</script>`, dead: [['Like', 1, NO_RECORD]] },
  ...Object.fromEntries(['timer', 'transition'].flatMap((end) => ['inside', 'beside'].map((placement, i) => [`entrance_${end}_${placement}`, {
    page: entrance(placement, i ? 1450 : 850, end), dead: [[`Read details (${placement}, ${end})`, 1, NO_RECORD]],
  }]))),
  reveal_with_entrance: { page: entrance('reveal', 850, 'transition'), dead: [] },
  // The arrow of a slideshow that also runs by itself does its work.
  slideshow_arrow: { page: `<p>0</p><button>Next</button><script>let n = 0; const next = () => { document.querySelector('p').textContent = ++n; }; setInterval(next, 250); document.querySelector('button').onclick = next;</script>`, dead: [] },
  // "Previous" does nothing on the first slide.
  first_slide: { page: `<div><button>Previous</button><button>Next</button></div><p>0</p><script>let n = 0; const go = (d) => { n = Math.max(0, n + d); const p = document.querySelector('p'); if (p.textContent != n) p.textContent = n; };
const [a, b] = document.querySelectorAll('button'); a.onclick = () => go(-1); b.onclick = () => go(1);</script>`, dead: [] },
  // A stepper has nothing to do at its limit. The page answers a changed value
  // late, which is not the work of a dead button.
  stepper_at_min: { page: stepper('Fewer', 'value="1" min="1" max=""', 'More', `const step = (d) => { const next = Math.max(1, +input.value + d); if (next === +input.value) return; input.value = next; input.dispatchEvent(new Event('change', { bubbles: true })); };
minus.onclick = () => step(-1); plus.onclick = () => step(1);`), dead: [] },
  dead_stepper_at_min: { page: stepper('Remove one', 'value="1" min="1"', 'Add one', `plus.onclick = () => { input.stepUp(); input.dispatchEvent(new Event('change', { bubbles: true })); };
input.addEventListener('change', () => setTimeout(() => { document.querySelector('output').textContent = input.value; }, 300));`), dead: [['Remove one', 1, NO_RECORD]] },
  // stepUp() and stepDown() change the value without an event.
  silent_stepper_at_max: { page: stepper('Down', 'value="1.5" min="0" max="1.5" step="0.5"', 'Up', 'minus.onclick = () => input.stepDown(); plus.onclick = () => input.stepUp();'), dead: [] },
  // One possible value: nothing tells a working stepper from a dead one.
  stepper_without_room: { page: stepper('Lower', 'value="1" min="1" max="1"', 'Higher', ''), dead: [] },
  // A menu that opens on hover is open before the press.
  hover_menu: { page: `<div><button aria-expanded="false">Menu</button><ul hidden><li>One</li></ul></div><script>const b = document.querySelector('button');
const open = () => { b.setAttribute('aria-expanded', true); b.nextElementSibling.hidden = false; }; b.onmouseenter = open; b.onclick = open;</script>`, dead: [] },
  // Its label may link nowhere and leave the state to the toggle beside it.
  hover_menu_label: { page: `<ul><li><a>Services</a><button aria-expanded="false" aria-label="Services submenu">+</button><ul hidden><li><a>Sizes</a></li></ul></li></ul><script>const li = document.querySelector('li'), b = document.querySelector('button');
const open = () => { b.setAttribute('aria-expanded', true); b.nextElementSibling.hidden = false; }; li.onmouseenter = open; b.onclick = open;</script>`, dead: [] },
  hover_menu_unseen_toggle: { page: `<ul><li><a>Services</a><button aria-expanded="false" aria-label="Services submenu" style="position:absolute;width:1px;height:1px;padding:0;border:0;clip-path:inset(50%)"></button><ul hidden><li><a>Sizes</a></li></ul></li></ul><script>const li = document.querySelector('li'), b = document.querySelector('button');
const open = () => { b.setAttribute('aria-expanded', true); b.nextElementSibling.hidden = false; }; li.onmouseenter = open; b.onclick = open;</script>`, dead: [] },
  hover_menu_without_toggle: { page: '<style>li ul { display: none } li:hover ul { display: block }</style><ul><li><a>Services</a><ul><li>One</li></ul></li></ul>', dead: [['Services', 1, NO_RECORD]] },
  other_effects: { page: `<button onclick="navigator.clipboard.writeText('x')">Copy link</button><button onclick="document.querySelector('input').focus()">Search</button><input>
<button onclick="fetch('/like/', { method: 'POST' })">Send</button><button onclick="const a = document.createElement('a'); a.href = window.URL.createObjectURL(new Blob(['x'])); a.download = 'x.txt'; a.click()">Save</button>
<button onclick="window.scrollTo(0, 0)" style="margin-top:3000px">Top</button><details><summary>Question</summary>Answer</details>`, dead: [] },
  // What marks a mouse user anywhere on the page is not the button's work.
  body_class: { page: '<button>Like</button><script>addEventListener("mousedown", () => document.body.classList.add("using-mouse"))</script>', dead: [['Like', 1, NO_RECORD]] },
  // Popups, tabs and form submits belong to other checks; the rest cannot act.
  not_judged: { page: '<button>Join</button><button role="tab">Prices</button><form onsubmit="return false"><button>Send</button></form><button disabled>Off</button><a aria-current="page">Here</a>',
    captured: `<button ${at}dialog-trigger="join">Join</button>`, dead: [] },
  covered: { page: '<button>Like</button><div style="position:fixed;inset:0">Notice</div>', dead: [] },
  recorded: { page: '<button>Filter</button><button>Archive</button>', captured: `<button ${at}component-disclosure="0">Filter</button><a href="/archive/">Archive</a>`, dead: [['Filter', 1, ENGINE], ['Archive', 1, ENGINE]] },
  // interaction-states.json: the tabs check presses the tabs, nothing presses the filter.
  recorded_states: { page: '<button id="a">First tab</button><button id="b">Second tab</button><button id="c">Sort</button>', dead: [['Sort', 1, ENGINE]],
    components: [['tabs', '#a', '#b'], ['filter', '#c', '#c']].map(([kind, ...ids]) => ({ kind, selector: 'body', states: ids.map((selector, n) => ({ id: `s${n}`, evidence: { trigger: { selector } } })) })) },
  show_more: { page: more(1) + more(2), dead: [['Show more', 2, NO_RECORD]] },
};
const document = (body) => `<!doctype html><meta name="viewport" content="width=device-width">${body}`;

test('buttons that do nothing after import are reported, and only those', { timeout: 600_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dead-controls-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const writes = [];
  const server = http.createServer((request, response) => {
    if (request.method !== 'GET') writes.push(request.url);
    const found = cases[request.url.split('/')[1]];
    response.writeHead(found ? 200 : 404, { 'content-type': 'text/html' });
    response.end(found ? document(found.page) : 'Not found');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());

  const capture = path.join(dir, 'source/example.test'), routes = [...Object.keys(cases), 'gone'].map((name) => `/${name}/`);
  for (const route of routes) {
    const { page, captured = page } = cases[route.split('/')[1]] ?? { page: '' };
    fs.mkdirSync(path.join(capture, 'website', route), { recursive: true });
    fs.writeFileSync(path.join(capture, 'website', route, 'index.html'), document(captured.replace(/<script>.*?<\/script>/gs, '')));
  }
  fs.writeFileSync(path.join(capture, 'interaction-states.json'), JSON.stringify({ pages: Object.entries(cases).map(([name, { components = [] }]) => ({ sourceUrl: `https://example.test/${name}/`, components })) }));
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({
    producer: { name: 'data-liberation', version: '0.52.7' }, reports: [],
    routes: routes.map((route) => ({ path: `website${route}index.html`, url: `https://example.test${route}` })),
  }));
  const { result } = await checkImport({
    url: 'https://example.test/', 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'),
    out: path.join(dir, 'checks'), 'wp-cli': 'false', 'check-scope': [{ check: 'control_does_nothing', cells: routes.map((route) => ({ route })) }],
  }, { serve: false });
  const all = result.findings.filter((f) => f.check === 'control_does_nothing'), findings = all.filter((f) => f.measured !== false);
  t.diagnostic(`${result.timings_ms.dead_controls} ms for ${routes.length} pages at 2 widths`);

  const seen = findings.flatMap((f) => f.occurrences.flatMap(({ route, width, evidence }) => evidence.controls.map((c) => ({ route, width, dead: [c.label, c.count, f.owner_repo], evidence: c }))));
  for (const [name, { dead }] of Object.entries(cases)) for (const width of [390, 1440]) await t.test(`${name} at ${width}`, () => {
    assert.deepEqual(seen.filter((s) => s.route === `/${name}/` && s.width === width).map((s) => s.dead).sort(), [...dead].sort());
  });
  for (const finding of findings) assert.deepEqual([finding.stage, finding.severity], ['materialization', 'blocker']);
  // Copies are one finding; a subject never carries the page's text.
  assert.deepEqual(findings.filter((f) => f.subject.includes('acme')).map((f) => [f.subject, f.occurrences.map((o) => o.evidence.count)]), [['.wp-block-acme-card button', [3, 3]]]);
  assert.ok(findings.every((f) => !/like|show more|filter/i.test(f.subject)));
  assert.deepEqual(seen.find((s) => s.route === '/show_more/').evidence, {
    label: 'Show more', selector: 'button[aria-expanded]', role: 'button', count: 2, pressed: 2, captured: 'no_record',
    source: { 'aria-expanded': 'false', 'aria-controls': 'more1' }, text: 'out_of_reach', target: 'shortened',
  });
  assert.deepEqual(writes, [], 'a press never writes to the imported site');
  // A page that is not served is unmeasured, for the tools lane.
  assert.deepEqual(all.filter((f) => f.measured === false).map((f) => [f.owner_repo, f.occurrences.map((o) => [o.route, o.width])]), [['static-site-importer', [['/gone/', 390], ['/gone/', 1440]]]]);
});
