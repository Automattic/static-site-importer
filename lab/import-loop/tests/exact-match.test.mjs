import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import test, { describe } from 'node:test';
import { PNG } from 'pngjs';
import { showsAsLive } from '../exact-look.mjs';
import { liveSource } from '../live-source.mjs';
import { editorBreakageFindings, editorVisual, exactVisual, openStateVisual } from '../exact-match.mjs';

const root = fs.mkdtempSync(path.join(os.tmpdir(), 'exact-match-'));
test.after(() => fs.rmSync(root, { recursive: true, force: true }));

const icon = (open) => `<svg width="20" height="20"><path d="${open ? 'M2 9h16v2H2z' : 'M2 9h16v2H2zM9 2h2v16H9z'}"/></svg>`;
const page = ({ shift = 0, color = '#224466', openIcon = true, extra = '' } = {}) => `<!doctype html><html><head><meta charset="utf-8"><style>
body{margin:0;font:16px/24px sans-serif;color:#222} main{padding:40px} h1{margin:0 0 20px;font-size:32px;line-height:40px;color:${color}}
p{margin:0 0 20px} .card{margin-top:${20 + shift}px;padding:20px;background:#eee} button{display:flex;gap:8px;font:inherit}
</style></head><body><main><h1>Garden notes</h1><p>Water the beds in the morning.</p><div class="card"><p>Prune in March.</p><p>Sow in April.</p></div>
<button id="more" aria-expanded="false"><span>Opening hours</span>${icon(false)}</button><div id="panel" hidden>Every day until six.</div><p>See you soon.</p>${extra}</main>
<script>document.getElementById('more').onclick=(event)=>{const b=event.currentTarget,open=b.getAttribute('aria-expanded')==='false';b.setAttribute('aria-expanded',open);document.getElementById('panel').hidden=!open;${openIcon ? `b.querySelector('path').setAttribute('d',open?'M2 9h16v2H2z':'M2 9h16v2H2zM9 2h2v16H9z')` : ''}};</script></body></html>`;

// These pages show all they have at once. The tests of slow ones keep the
// waits that live sites get, with `SLOW`.
const QUICK = { look: [0, 300], press: [300, 600], linger: 300 }, SLOW = { waits: undefined };

// A capture whose pages are the reference and a server for the imported ones.
async function site(t, imported, components = []) {
  const captureRoot = fs.mkdtempSync(path.join(root, 'capture-')), routes = Object.keys(imported).filter((route) => route.endsWith('/'));
  for (const route of routes) {
    const directory = path.join(captureRoot, 'website', route);
    fs.mkdirSync(directory, { recursive: true });
    fs.writeFileSync(path.join(directory, 'index.html'), page());
  }
  fs.writeFileSync(path.join(captureRoot, 'interaction-states.json'), JSON.stringify({ sharedComponents: {}, pages: routes.map((route) => ({ sourceUrl: `https://example.com${route}`, components })) }));
  const server = http.createServer((request, response) => {
    const route = new URL(request.url, 'http://localhost').pathname, body = imported[route];
    response.writeHead(body ? 200 : 404, { 'content-type': route.endsWith('.svg') ? 'image/svg+xml' : 'text/html' }).end(body ?? '');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  return { captureRoot, routes, wpUrl: `http://127.0.0.1:${server.address().port}`, routeForUrl: (url) => new URL(url).pathname, waits: QUICK };
}

// These tests mostly wait for pages to come to rest, each with its own browser,
// server and capture, so several run at once.
describe('exact match', { concurrency: 6 }, () => {
test('the front end is compared exactly, one entry per cause', async (t) => {
  const options = await site(t, { '/same/': page(), '/shifted/': page({ shift: 2 }), '/recolored/': page({ color: '#aa2222' }) });
  const { remaining, unmeasured } = await exactVisual({ ...options, widths: [390, 1440] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.map(({ check, route, width, subject, evidence }) => [check, route, width, subject, evidence.kind]), [
    ['exact_visual', '/shifted/', 390, 'Prune in March.', 'position'],
    ['exact_visual', '/shifted/', 1440, 'Prune in March.', 'position'],
    ['exact_visual', '/recolored/', 390, 'Garden notes', 'text_style'],
    ['exact_visual', '/recolored/', 1440, 'Garden notes', 'text_style'],
  ]);
  assert.deepEqual(remaining[0].evidence.moved, { x: 0, y: 2 });
  assert.deepEqual([remaining[2].evidence.source, remaining[2].evidence.imported], [{ color: '34,68,102,255' }, { color: '170,34,34,255' }]);
});

// A row that scrolls sideways. On the live page a script opens it on the current
// item a while after the page loads, and shows a control over its end.
const strip = ({ left = 0, control = false, delay = 0, color = '#224466' } = {}) => `<!doctype html><html><head><meta charset="utf-8"><style>
body{margin:0;font:16px/24px sans-serif;color:#222} nav{position:relative;width:300px;margin:20px} ul{display:flex;gap:8px;margin:0;padding:0;list-style:none;overflow-x:auto;scrollbar-width:none}
li{flex:none;padding:9px 12px} li:nth-child(4){background:#e8dcc8} svg{position:absolute;right:4px;top:13px} h1{margin:20px;color:${color}}
</style></head><body><nav><ul>${['Home', 'Spring planting', 'Workshops', 'About the garden', 'Contact'].map((name) => `<li>${name}</li>`).join('')}</ul><svg width="16" height="16" hidden style="display:none"><path d="M4 2l8 6-8 6z"/></svg></nav><h1>Garden notes</h1>
<script>setTimeout(()=>{document.querySelector('ul').scrollLeft=${left};if(${control})document.querySelector('svg').style.display='block'},${delay});</script></body></html>`;

test('what the capture lost and the import shows as the live page does is no difference', async (t) => {
  const imported = strip({ left: 150, control: true });
  const options = await site(t, { '/kept/': imported, '/recolored/': strip({ left: 150, control: true, color: '#aa2222' }), '/moved/': strip({ left: 90, control: true }) });
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), strip());
  const live = http.createServer((request, response) => { response.writeHead(200, { 'content-type': 'text/html' }).end(strip({ left: 150, control: true, delay: 3_000 })); });
  await new Promise((resolve) => live.listen(0, '127.0.0.1', resolve));
  t.after(() => live.close());
  const against = await exactVisual({ ...options, ...SLOW, widths: [390] });
  assert.deepEqual([...new Set(against.remaining.map(({ route }) => route))], options.routes);
  const kinds = new Set(against.remaining.filter(({ route }) => route === '/kept/').map(({ evidence }) => evidence.kind));
  for (const kind of ['image_extra', 'text_out_of_view', 'box_extra']) assert.ok(kinds.has(kind), kind);
  const { remaining, unmeasured, captureLosses } = await exactVisual({ ...options, ...SLOW, widths: [390], liveUrl: `http://127.0.0.1:${live.address().port}` });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.filter(({ route }) => route === '/kept/'), []);
  assert.deepEqual(remaining.filter(({ route }) => route === '/recolored/').map(({ subject, evidence }) => [subject, evidence.kind]), [['Garden notes', 'text_style']]);
  // Scrolled, but not to where the live page is.
  assert.ok(remaining.some(({ route, evidence }) => route === '/moved/' && evidence.kind === 'text_out_of_view'));
  assert.deepEqual(new Set(captureLosses.filter(({ route }) => route === '/kept/').map(({ evidence }) => evidence.kind)), kinds);
});

test('an empty place is as on the live page only where its text went to one place on both', () => {
  // Where a row ends on the capture it cuts an item that a scrolled row shows whole.
  const look = (x) => ({ png: new PNG({ width: 80, height: 40 }), words: x === null ? [] : [{ text: 'Workshops', rect: { x, y: 10, w: 40, h: 16 } }] });
  const entry = { rects: [{ x: 64, y: 8, w: 8, h: 16 }], importedRects: [] };
  assert.equal(showsAsLive(look(56), look(4), look(4), entry), true);
  assert.equal(showsAsLive(look(56), look(4), look(20), entry), false);
  assert.equal(showsAsLive(look(56), look(4), look(null), entry), false);
  assert.equal(showsAsLive(look(56), look(null), look(null), entry), false);
});

test('what the import lacks stays a difference while the live page has not shown it', async (t) => {
  const options = await site(t, { '/icon/': strip() });
  fs.writeFileSync(path.join(options.captureRoot, 'website/icon/index.html'), strip({ control: true }));
  const live = http.createServer((request, response) => { response.writeHead(200, { 'content-type': 'text/html' }).end(strip()); });
  await new Promise((resolve) => live.listen(0, '127.0.0.1', resolve));
  t.after(() => live.close());
  const { remaining } = await exactVisual({ ...options, widths: [390], liveUrl: `http://127.0.0.1:${live.address().port}` });
  assert.deepEqual(remaining.map(({ evidence }) => evidence.kind), ['image_missing']);
});

// Its place can still differ for another reason: here, the heading under it.
test('a page that a phone scales is compared as it is drawn unscaled', async (t) => {
  // The same page, with the button on another layer.
  const page = (layer, color = '#08f') => `<!doctype html><html><head><meta name="viewport" content="width=320"><style>body{margin:0;background:#f6f0e5}main{height:2000px}
.bar{position:fixed;right:15.4px;bottom:14.7px}button{display:block;width:50px;height:50px;border:0;border-radius:50%;background:${color};box-shadow:0 2px 8px rgba(0,0,0,.3);${layer}}</style></head><body><main></main><div class="bar"><button aria-label="Menu"></button></div></body></html>`;
  const options = await site(t, { '/same/': page('will-change:transform'), '/recolored/': page('will-change:transform', '#07d') });
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), page(''));
  const { remaining, unmeasured } = await exactVisual({ ...options, widths: [390] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual([...new Set(remaining.map(({ route }) => route))], ['/recolored/']);
});

test('a masked edge that another layer draws differently is no difference, and another mask is', async (t) => {
  // Thin rings, whose drawing depends most on the fraction of a pixel they start at.
  const page = (layer, reach = 80) => `<!doctype html><html><head><style>body{margin:0;background:#f6f0e5}section{padding:71.42px 52px 900px;${layer}}.photo{width:212px;height:242px;background:#246;mask:url("data:image/svg+xml,${encodeURIComponent(`<svg xmlns='http://www.w3.org/2000/svg' viewBox='20 20 160 160' width='200' height='200' preserveAspectRatio='none'>${[0, 12, 24, 36].map((less) => `<circle cx='100' cy='100' r='${reach - less - 1}' fill='none' stroke='#000' stroke-width='.8'/>`).join('')}</svg>`)}") 0 0/100% 100% no-repeat}</style></head><body><section><div class="photo"></div></section></body></html>`;
  const options = await site(t, { '/same/': page('will-change:transform'), '/other/': page('will-change:transform', 77) });
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), page(''));
  const { remaining, unmeasured } = await exactVisual({ ...options, widths: [390] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual([...new Set(remaining.map(({ route }) => route))], ['/other/']);
});

test('a control that is clipped away is not a difference', async (t) => {
  const over = (style) => `<div style="position:absolute;left:40px;top:40px;${style}">${icon(true)}</div>`;
  const options = await site(t, { '/clipped/': page({ color: '#aa2222', extra: over('clip-path:inset(100%)') }), '/shown/': page({ color: '#aa2222', extra: over('clip-path:inset(10%)') }) });
  const { remaining } = await exactVisual({ ...options, widths: [1440] });
  assert.deepEqual(remaining.map(({ route, evidence }) => [route, evidence.kind]).sort(), [['/clipped/', 'text_style'], ['/shown/', 'image_extra'], ['/shown/', 'text_style']]);
});

// A picture of a page taller than the window makes images choose again.
test('a lazy image keeps the file it chose for its size', async (t) => {
  const file = (color, size) => `<svg xmlns="http://www.w3.org/2000/svg" width="${size}" height="${size}"><rect width="${size}" height="${size}" fill="${color}"/></svg>`;
  const image = (attributes) => page({ extra: `<img alt="Bed" width="100" height="100" ${attributes}><div style="height:1500px"></div>` });
  const options = await site(t, { '/lazy/': image('loading="lazy" sizes="auto, 900px" srcset="/small.svg 100w, /large.svg 900w"'), '/small.svg': file('green', 100), '/large.svg': file('red', 900) });
  fs.writeFileSync(path.join(options.captureRoot, 'website/lazy/index.html'), image(`src="data:image/svg+xml,${encodeURIComponent(file('green', 100))}"`));
  assert.deepEqual(await exactVisual({ ...options, widths: [1440] }), { remaining: [], unmeasured: [] });
});

test('an icon that differs only when open is an open state difference', async (t) => {
  const disclosure = { kind: 'disclosure', status: 'captured', selector: '#panel', states: [{ id: 'closed', html: '' }, { id: 'open', html: '' }], transitions: [{ from: 'closed', to: 'open', trigger: { selector: '#more', action: 'click' } }] };
  const unsupported = { kind: 'unsupported', status: 'unsupported', selector: '#absent', states: [], transitions: [] };
  const options = await site(t, { '/same/': page(), '/icon/': page({ openIcon: false }) }, [disclosure, unsupported]);
  const closed = await exactVisual({ ...options, widths: [1440] });
  assert.deepEqual(closed, { remaining: [], unmeasured: [] });
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440] });
  assert.deepEqual(remaining.map(({ check, route, width, evidence }) => [check, route, width, evidence.control]), [['open_state_visual', '/icon/', 1440, 'Opening hours']]);
  assert.deepEqual(unmeasured.map(({ route, subject, reason }) => [route, subject, reason]), [['/same/', '#absent', 'control_not_shown_on_the_source'], ['/icon/', '#absent', 'control_not_shown_on_the_source']]);
});

test('a live page that is not ready yet is not taken for one that opened', async (t) => {
  // The live page shows a late notice by itself, and answers a press only after that.
  const late = page().replace('<script>document', '<script>setTimeout(()=>document.querySelector("h1").insertAdjacentHTML("afterend","<p>Open today.</p>"),2500);setTimeout(()=>{document').replace('};</script>', '}},4500);</script>');
  const opened = page().replace('<p>Water', '<p>Open today.</p><p>Water');
  const components = [{ kind: 'disclosure', status: 'captured', selector: '#more', initial: 'closed', states: [], transitions: [{ trigger: { selector: '#more' } }] }];
  const options = await site(t, { '/late/': opened }, components), live = await site(t, { '/late/': late });
  // The captured page does not answer the press, so the live page is asked.
  fs.writeFileSync(path.join(options.captureRoot, 'website/late/index.html'), page().replace(/<script>[^]*?<\/script>/, ''));
  const { remaining, unmeasured } = await openStateVisual({ ...options, ...SLOW, widths: [1440], liveUrl: live.wpUrl });
  assert.deepEqual(remaining, []);
  assert.deepEqual(unmeasured, []);
});

const trigger = (selector) => [{ kind: 'disclosure', status: 'captured', selector, initial: 'closed', states: [], transitions: [{ trigger: { selector } }] }];
const shell = (style, body, script = '') => `<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;font:16px/24px sans-serif}main{padding:40px 40px 1500px}button,select{font:inherit}${style}</style></head><body>${body}<script>${script}</script></body></html>`;

test('a popup that arrives in parts is looked at when all of them are there', async (t) => {
  const parts = ['<h2>Book a visit</h2>', '<label>Name <input></label>', '<p>We answer by mail.</p>'];
  const popup = (script) => shell('.popup{position:fixed;inset:40px;padding:20px;background:#eee}.popup[hidden]{display:none}', '<main><button id="book" aria-haspopup="dialog">Book</button></main><div class="popup" role="dialog" hidden><p>Visits</p><div id="content"></div></div>', script);
  const open = 'document.getElementById("book").onclick=async()=>{document.querySelector(".popup").hidden=false;', put = 'document.getElementById("content").innerHTML';
  const options = await site(t, { '/visit/': popup(`${open}${put}=${JSON.stringify(parts.join(''))}};`) }, trigger('#book'));
  const live = http.createServer((request, response) => {
    const part = /^\/part-(\d)$/.exec(request.url)?.[1];
    if (part) setTimeout(() => response.end(parts[part]), 1_500);
    else response.writeHead(200, { 'content-type': 'text/html' }).end(popup(`${open}for(const i of [0,1,2]){const part=await (await fetch('/part-'+i)).text();await new Promise((done)=>setTimeout(done,500));${put}+=part;}};`));
  });
  await new Promise((resolve) => live.listen(0, '127.0.0.1', resolve));
  t.after(() => live.close());
  assert.deepEqual(await openStateVisual({ ...options, widths: [1440], liveUrl: `http://127.0.0.1:${live.address().port}` }), { remaining: [], unmeasured: [] });
});

test('a control that a header covers is pressed where it can be reached', async (t) => {
  const covered = shell('header{position:sticky;top:0;height:180px;background:#ddd}#more{margin-top:900px}', '<header>Garden</header><main><button id="more" aria-expanded="false">More</button><p id="text" hidden>Closed in winter.</p></main>', 'document.getElementById("more").onclick=(event)=>{event.currentTarget.setAttribute("aria-expanded","true");document.getElementById("text").hidden=false};');
  const options = await site(t, { '/same/': covered, '/differs/': covered.replace('Closed in winter.', 'Closed in May.') }, trigger('#more'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), covered);
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual([...new Set(remaining.map(({ route }) => route))], ['/differs/']);
});

test('a control that holds its space inside its box is compared by what it draws', async (t) => {
  const section = (style) => shell(`p{margin:0}#more{display:block;border:0;background:none;${style}}`, '<main><p>Garden</p><div id="text" hidden><p style="margin-bottom:900px">Every day.</p><p>Closed in winter.</p></div><button id="more" aria-expanded="false">More</button><p>See you soon.</p></main>', 'document.getElementById("more").onclick=(event)=>{event.currentTarget.setAttribute("aria-expanded","true");document.getElementById("text").hidden=false};').replace('1500px}', '1500px;margin-top:900px}');
  const options = await site(t, { '/same/': section('margin:0;padding:12px 0 4px').replace('>More<', '><span style="position:absolute;width:1px;height:1px;overflow:hidden;margin-top:-9px">Show</span>More<') }, trigger('#more'));
  fs.writeFileSync(path.join(options.captureRoot, 'website/same/index.html'), section('margin:12px 0 4px;padding:0'));
  assert.deepEqual(await openStateVisual({ ...options, widths: [1440] }), { remaining: [], unmeasured: [] });
});

test('what differed before the press and shows through what opened is no open state difference', async (t) => {
  const page = (color, dot = '#246') => shell('.photo{width:300px;height:200px}.veil{position:fixed;inset:0;background:rgba(255,255,255,.8)}.veil i{position:absolute;left:150px;top:150px;width:40px;height:40px;background:var(--dot)}.veil[hidden]{display:none}', `<main><button id="open" aria-haspopup="dialog">Open</button><img class="photo" alt="" src="data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="300" height="200"><rect width="300" height="200" fill="${color}"/></svg>`)}"></main><div class="veil" style="--dot:${dot}" hidden><i></i></div>`, 'document.getElementById("open").onclick=()=>{document.querySelector(".veil").hidden=false};');
  const options = await site(t, { '/behind/': page('#a63'), '/above/': page('#a63', '#642') }, trigger('#open'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), page('#36a'));
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual([...new Set(remaining.map(({ route }) => route))], ['/above/']);
});

test('what a page shows for a moment after it scrolled is no open state difference, and what stays is', async (t) => {
  // What opens moves the control down, and the page is scrolled after it.
  const page = (moment) => shell('main{padding-top:900px}#panel{height:400px;display:flex;align-items:end}#panel[hidden]{display:none}#up{position:fixed;right:20px;bottom:20px;width:44px;height:44px;background:#246;display:none}#up.on{display:block}', '<main><div id="panel" hidden>Every day until six.</div><button id="more" aria-haspopup="true">More</button></main><div id="up"></div>', `document.getElementById("more").onclick=()=>{document.getElementById("panel").hidden=false};addEventListener("scroll",()=>{const up=document.getElementById("up");if(${moment}&&!document.getElementById("panel").hidden&&!up.className){up.className="on";setTimeout(()=>{up.className=""},${moment})}});`);
  const options = await site(t, { '/moment/': page(4_000), '/stays/': page(600_000) }, trigger('#more'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), page(0));
  const { remaining, unmeasured } = await openStateVisual({ ...options, ...SLOW, widths: [1440] });
  assert.deepEqual(unmeasured.filter(({ reason }) => reason !== 'difference_not_repeated'), []);
  assert.deepEqual([...new Set(remaining.map(({ route }) => route))], ['/stays/']);
});

test('a native select stands for a sort menu when it offers the same choices', async (t) => {
  const choices = ['Newest', 'Price', 'Name'];
  const menu = shell('[role="listbox"][hidden]{display:none}', `<main><div><button id="sort" aria-haspopup="listbox"><span>Sort by: </span><span>Newest</span></button><div role="listbox" hidden>${choices.map((choice) => `<div role="option">${choice}</div>`).join('')}</div></div></main>`, 'document.getElementById("sort").onclick=()=>{document.querySelector("[role=listbox]").hidden=false};');
  const select = (options) => shell('', `<main><div style="margin-left:300px"><span>Sort by: </span><select aria-label="Sort">${options.map((option) => `<option>${option}</option>`).join('')}</select></div></main>`);
  const options = await site(t, { '/same/': select(choices), '/fewer/': select(choices.slice(0, 2)) }, trigger('#sort'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), menu);
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.map(({ route, evidence }) => [route, evidence.kind, evidence.source, evidence.imported]), [['/fewer/', 'choices_differ', choices, choices.slice(0, 2)]]);
});

test('a photo that opens its own viewer stands for the magnifier on it', async (t) => {
  const file = (color) => `data:image/svg+xml,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="400" height="300"><rect width="400" height="300" fill="${color}"/><circle cx="120" cy="150" r="90" fill="#fff"/></svg>`)}`;
  const viewer = (color, background, control) => shell(`.photo{position:relative;width:400px}.photo img{display:block}#zoom{position:absolute;right:8px;bottom:8px;width:24px;height:24px}.viewer{position:fixed;inset:0;background:${background}}.viewer img{position:absolute;left:240px;top:50px;width:960px;height:720px}.viewer[hidden]{display:none}`, `<main><div class="photo">${control(`<img alt="Bed" src="${file(color)}">`)}</div></main><div class="viewer" hidden><img alt="" src="${file(color)}"></div>`, 'document.querySelector("#zoom,.photo a").onclick=(event)=>{event.preventDefault();document.querySelector(".viewer").hidden=false};');
  const linked = (image) => `<a href="#">${image}</a>`;
  // One viewer shows the whole photo and another fills the window with it.
  const filling = viewer('#3a7', '#000', linked).replace('left:240px;top:50px;width:960px;height:720px', 'inset:0;width:100%;height:100%;object-fit:cover');
  const options = await site(t, { '/same/': viewer('#3a7', '#000', linked), '/filling/': filling, '/another/': viewer('#a37', '#000', linked) }, trigger('#zoom'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), viewer('#3a7', '#fff', (image) => `${image}<div id="zoom" role="button" tabindex="0" aria-haspopup="dialog" aria-label="Enlarge"></div>`));
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440] });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.map(({ route, evidence }) => [route, evidence.kind]), [['/another/', 'picture_differs']]);
});

const recordedAs = (kind, ...selectors) => selectors.map((selector) => ({ kind, status: 'unsupported', selector, states: [], transitions: [] }));
// A live site that serves one page at every route.
async function liveSite(t, body) {
  const server = http.createServer((request, response) => { response.writeHead(200, { 'content-type': 'text/html' }).end(body); });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  return `http://127.0.0.1:${server.address().port}`;
}

test('what has nothing to open by its nature is not unmeasured, and an unknown button is', async (t) => {
  const shop = (cart) => shell('', `<main><ul id="plans"><li>Basic <a href="/buy/">Choose</a></li></ul><form><input id="name" type="text"><button id="send">Send</button></form><a id="more" href="/more/">Read more</a><button id="cart" type="button" class="${cart}">Add to cart</button><button id="odd" type="button">Compare</button></main>`);
  const options = await site(t, { '/item/': shop('single_add_to_cart_button') }, [...recordedAs('unsupported', '#plans', '#send', '#more', '#cart', '#odd'), ...recordedAs('filter', '#name')]);
  fs.writeFileSync(path.join(options.captureRoot, 'website/item/index.html'), shop(''));
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440] });
  assert.deepEqual(remaining, []);
  assert.deepEqual(unmeasured.map(({ subject, reason }) => [subject, reason]), [['Compare', 'not_known_to_open_anything']]);
});

test('a menu link that a tap follows on the live page has to be followed on the import', async (t) => {
  const menu = (script = '') => shell('ul ul{display:none}ul ul.open{display:block}', '<nav><ul><li><a id="topic" href="/topic/" aria-haspopup="true">Topics</a><ul><li>Trees</li></ul></li></ul></nav>', script);
  const options = await site(t, { '/same/': menu(), '/again/': menu(), '/opens/': menu('document.getElementById("topic").onclick=(event)=>{event.preventDefault();document.querySelector("ul ul").classList.add("open")};') }, recordedAs('unsupported', '#topic'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), menu());
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [390], liveUrl: await liveSite(t, menu()) });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.map(({ route, subject, evidence }) => [route, subject, evidence.kind]), [['/opens/', 'Topics', 'does_not_lead_away']]);
  assert.deepEqual([...new Set((await openStateVisual({ ...options, widths: [390] })).unmeasured.map(({ reason }) => reason))], ['leads_to_another_page'], 'the capture alone does not tell');
});

test('what a toggle only the keyboard reaches opens has to open with it on the import', async (t) => {
  const menu = (css, script = '') => shell(`ul ul{visibility:hidden}li:hover>ul{visibility:visible}button{position:absolute;width:0;height:0;padding:0;border:0;overflow:hidden}${css}`, '<nav><ul><li><a href="/topic/">Topics</a><button id="toggle" aria-label="Toggle topics"></button><ul><li><a href="/trees/">Trees</a></li></ul></li></ul></nav><button style="display:none" id="never">Never</button>', script);
  const options = await site(t, { '/focus/': menu('li:focus-within>ul{visibility:visible}'), '/hover/': menu('') }, recordedAs('unsupported', '#toggle', '#never'));
  for (const route of options.routes) fs.writeFileSync(path.join(options.captureRoot, 'website', route, 'index.html'), menu(''));
  const live = await liveSite(t, menu('', 'document.getElementById("toggle").onclick=()=>{document.querySelector("ul ul").style.visibility="visible"};'));
  const { remaining, unmeasured } = await openStateVisual({ ...options, widths: [1440], liveUrl: live });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.map(({ route, subject, evidence }) => [route, subject, evidence.kind, evidence.texts]), [['/hover/', '#toggle', 'keyboard_does_not_open', ['Trees']]]);
});

test('the editor canvas is compared with the front end', async (t) => {
  // A stand-in for the editor: a canvas frame that is narrower than the window,
  // under a header whose shadow falls on it.
  const editor = (canvas) => `<!doctype html><body style="margin:0"><script>window.wp={data:{select:()=>({__unstableIsEditorReady:()=>true,getRenderingMode:()=>'post-only',getCurrentPostType:()=>'page',getEditorSettings:()=>({}),getBlocks:()=>[],getPostType:()=>({}),getDefaultRenderingMode:()=>'post-only'})}};</script>
<div style="height:60px;position:relative;z-index:1;box-shadow:0 1px 0 rgba(0,0,0,.133)"></div><iframe name="editor-canvas" style="display:block;border:0;width:calc(100% - 80px);height:calc(100vh - 60px)" srcdoc="${canvas.replace(/&/g, '&amp;').replace(/"/g, '&quot;')}"></iframe></body>`;
  const long = { extra: '<div style="height:1400px"></div><p>At the end.</p>' };
  const options = await site(t, { '/same/': page(), '/wider/': page(), '/long/': page(long), '/shifted/': page(), '/recolored/': page() });
  const bodies = { 1: editor(page()), 2: editor(page({ extra: '<p>Only in the editor.</p>' })), 3: editor(page(long)), 4: editor(page({ shift: 2 })), 5: editor(page({ color: '#aa2222' })) };
  const preferences = path.join(root, 'preferences.json');
  const admin = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://localhost');
    const post = url.searchParams.get('post'), shown = fs.existsSync(preferences) ? fs.readFileSync(preferences, 'utf8') : '{}';
    // The editor shows a blog post without its template unless the user asked for it.
    if (post === '5' && JSON.parse(shown).core?.renderingModes?.garden?.post !== 'template-locked') { response.writeHead(200, { 'content-type': 'text/html' }).end(editor('<p></p>')); return; }
    response.writeHead(200, { 'content-type': 'text/html' }).end(bodies[post] ?? page(url.pathname === '/long/' ? long : {}));
  });
  await new Promise((resolve) => admin.listen(0, '127.0.0.1', resolve));
  t.after(() => admin.close());
  const wpUrl = `http://127.0.0.1:${admin.address().port}`;
  const wp = path.join(root, 'wp.mjs');
  fs.writeFileSync(wp, `import fs from 'node:fs';
const [, , , command, action] = process.argv;
if (command === 'user') fs.writeFileSync('${preferences}', process.argv[process.argv.indexOf('wp_persisted_preferences') + 1]);
// The recolored one is a blog post.
if (command === 'post') console.log(JSON.stringify(${JSON.stringify(options.routes)}.map((route, i) => ({ ID: i + 1, url: '${wpUrl}' + route })).filter(({ url }) => !url.endsWith('/recolored/') || process.argv.some((arg) => /^--post_type=.*\\bpost\\b/.test(arg)))));
else if (command === 'eval' && action.includes('use_block_editor_for_post')) console.log(JSON.stringify([['/product/', 9, false], ['/recipe/', 6, true]]));
else if (command === 'eval') console.log(JSON.stringify({ user: 1, theme: 'garden', token: 'token', cookies: [{ name: 'session', value: 'value' }] }));`);
  const { remaining, unmeasured } = await editorVisual({ ...options, routes: [...options.routes, '/product/', '/lost/'], wpUrl, site: root, wpCli: `node ${wp}` });
  // A product is edited without blocks; a route with no post is not known to be.
  assert.deepEqual(unmeasured.map(({ route, reason }) => [route, reason]), [['/lost/', 'not_a_page_with_a_block_editor']]);
  assert.deepEqual(remaining.map(({ check, route, width, subject, evidence }) => [check, route, width, subject, evidence.kind]), [
    ['editor_visual', '/wider/', 1440, 'Only in the editor.', 'text_extra'],
    ['editor_visual', '/shifted/', 1440, 'Prune in March.', 'position'],
    ['editor_visual', '/recolored/', 1440, 'Garden notes', 'text_style'],
  ]);

  // A post type of its own is opened too, and what was not checked is named.
  bodies[6] = editor(page({ extra: '<div style="height:900px"></div>' }));
  const { findings, notJudged, withoutEditor } = await editorBreakageFindings({ routes: ['/shifted/', '/recipe/', '/product/', '/lost/'], wpUrl, site: root, wpCli: `node ${wp}` });
  assert.deepEqual(findings.map(({ check, route }) => [check, route]), [['editor_height', '/recipe/']]);
  assert.deepEqual(notJudged.map(({ route, reason }) => [route, reason]), [['/lost/', 'not_a_page_with_a_block_editor']]);
  assert.deepEqual(withoutEditor.map(({ route }) => route), ['/product/']);
});

test('the live source is visited one page at a time, for differences only, and never again once it refuses', async (t) => {
  const components = [{ kind: 'disclosure', status: 'captured', selector: '#more', initial: 'closed', states: [], transitions: [{ trigger: { selector: '#more' } }] }];
  const routes = { '/same/': page(), '/a/': page({ color: '#aa2222', openIcon: false }), '/b/': page({ color: '#aa2222' }), '/c/': page({ color: '#aa2222' }) };
  const options = await site(t, routes, components);
  let status = 200, now = 0, most = 0, asked = [];
  const source = http.createServer((request, response) => {
    if (request.url === '/favicon.ico') { response.writeHead(204).end(); return; }
    asked.push(request.url); most = Math.max(most, ++now);
    setTimeout(() => { now--; response.writeHead(status, { 'content-type': 'text/html' }).end(page()); }, 150);
  });
  await new Promise((resolve) => source.listen(0, '127.0.0.1', resolve));
  t.after(() => source.close());
  const address = `http://127.0.0.1:${source.address().port}`;
  const exact = await exactVisual({ ...options, widths: [1440], live: liveSource(address) });
  assert.deepEqual([...new Set(exact.remaining.map(({ route }) => route))], ['/a/', '/b/', '/c/']);
  assert.equal(most, 1);
  assert.ok(!asked.includes('/same/'));

  status = 429; asked = [];
  const live = liveSource(address), refused = await exactVisual({ ...options, widths: [1440], live });
  assert.equal(asked.length, 1);
  assert.deepEqual(refused.remaining, []);
  assert.deepEqual([...new Set(refused.unmeasured.map(({ reason }) => reason))], ['live_source_refused']);
  const pressed = await openStateVisual({ ...options, widths: [1440], live });
  assert.equal(asked.length, 1);
  assert.deepEqual(pressed.remaining, []);
  assert.ok(pressed.unmeasured.some(({ route, reason }) => route === '/a/' && reason === 'live_source_refused'));
  assert.ok(!pressed.unmeasured.some(({ route }) => route === '/same/'));
});
});
