import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { editorVisual, exactVisual, openStateVisual } from '../exact-match.mjs';

const root = fs.mkdtempSync(path.join(os.tmpdir(), 'exact-match-'));
test.after(() => fs.rmSync(root, { recursive: true, force: true }));

const icon = (open) => `<svg width="20" height="20"><path d="${open ? 'M2 9h16v2H2z' : 'M2 9h16v2H2zM9 2h2v16H9z'}"/></svg>`;
const page = ({ shift = 0, color = '#224466', openIcon = true, extra = '' } = {}) => `<!doctype html><html><head><meta charset="utf-8"><style>
body{margin:0;font:16px/24px sans-serif;color:#222} main{padding:40px} h1{margin:0 0 20px;font-size:32px;line-height:40px;color:${color}}
p{margin:0 0 20px} .card{margin-top:${20 + shift}px;padding:20px;background:#eee} button{display:flex;gap:8px;font:inherit}
</style></head><body><main><h1>Garden notes</h1><p>Water the beds in the morning.</p><div class="card"><p>Prune in March.</p><p>Sow in April.</p></div>
<button id="more" aria-expanded="false"><span>Opening hours</span>${icon(false)}</button><div id="panel" hidden>Every day until six.</div><p>See you soon.</p>${extra}</main>
<script>document.getElementById('more').onclick=(event)=>{const b=event.currentTarget,open=b.getAttribute('aria-expanded')==='false';b.setAttribute('aria-expanded',open);document.getElementById('panel').hidden=!open;${openIcon ? `b.querySelector('path').setAttribute('d',open?'M2 9h16v2H2z':'M2 9h16v2H2zM9 2h2v16H9z')` : ''}};</script></body></html>`;

// A capture whose pages are the reference and a server for the imported ones.
async function site(t, imported, components = []) {
  const captureRoot = fs.mkdtempSync(path.join(root, 'capture-')), routes = Object.keys(imported);
  for (const route of routes) {
    const directory = path.join(captureRoot, 'website', route);
    fs.mkdirSync(directory, { recursive: true });
    fs.writeFileSync(path.join(directory, 'index.html'), page());
  }
  fs.writeFileSync(path.join(captureRoot, 'interaction-states.json'), JSON.stringify({ sharedComponents: {}, pages: routes.map((route) => ({ sourceUrl: `https://example.com${route}`, components })) }));
  const server = http.createServer((request, response) => {
    const body = imported[new URL(request.url, 'http://localhost').pathname];
    response.writeHead(body ? 200 : 404, { 'content-type': 'text/html' }).end(body ?? '');
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  return { captureRoot, routes, wpUrl: `http://127.0.0.1:${server.address().port}`, routeForUrl: (url) => new URL(url).pathname };
}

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

test('the editor canvas is compared with the front end', async (t) => {
  // A stand-in for the editor: a canvas frame that is narrower than the window.
  const editor = (canvas) => `<!doctype html><body style="margin:0"><script>window.wp={data:{select:()=>({__unstableIsEditorReady:()=>true,getRenderingMode:()=>'post-only',getCurrentPostType:()=>'page',getEditorSettings:()=>({}),getBlocks:()=>[],getPostType:()=>({}),getDefaultRenderingMode:()=>'post-only'})}};</script>
<div style="height:60px"></div><iframe name="editor-canvas" style="display:block;border:0;width:calc(100% - 80px);height:calc(100vh - 60px)" srcdoc="${canvas.replace(/&/g, '&amp;').replace(/"/g, '&quot;')}"></iframe></body>`;
  const options = await site(t, { '/same/': page(), '/wider/': page() });
  const bodies = { 1: editor(page()), 2: editor(page({ extra: '<p>Only in the editor.</p>' })) };
  const admin = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://localhost');
    response.writeHead(200, { 'content-type': 'text/html' }).end(bodies[url.searchParams.get('post')] ?? page());
  });
  await new Promise((resolve) => admin.listen(0, '127.0.0.1', resolve));
  t.after(() => admin.close());
  const wpUrl = `http://127.0.0.1:${admin.address().port}`;
  const wp = path.join(root, 'wp.mjs');
  fs.writeFileSync(wp, `const [, , , command, action] = process.argv;
if (command === 'post') console.log(JSON.stringify([{ ID: 1, url: '${wpUrl}/same/' }, { ID: 2, url: '${wpUrl}/wider/' }]));
else if (command === 'eval') console.log(JSON.stringify({ user: 1, token: 'token', cookies: [{ name: 'session', value: 'value' }] }));`);
  const { remaining, unmeasured } = await editorVisual({ ...options, wpUrl, site: root, wpCli: `node ${wp}` });
  assert.deepEqual(unmeasured, []);
  assert.deepEqual(remaining.map(({ check, route, width, subject, evidence }) => [check, route, width, subject, evidence.kind]), [['editor_visual', '/wider/', 1440, 'Only in the editor.', 'text_extra']]);
});
