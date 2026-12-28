// A busy machine makes an editor probe time out on a page that works, and each
// timeout was a blocker. A probe that timed out runs once more, alone on a
// freshly loaded editor page over the original content, and only that result
// counts. A defect fails again and says it was tried twice.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { editorPages } from '../editor.mjs';

const PAGES = ['busy', 'dead', 'covered'];
const content = (name) => `<!-- wp:group --><div class="wp-block-group"><p>Original text of ${name}</p><figure><img src="/uploads/own.png"></figure></div><!-- /wp:group -->`;

const STYLE = '<!doctype html><style>p,figure{margin:0;width:300px;height:40px}img{display:block;width:300px;height:40px}#text{position:relative}.cover{position:absolute;inset:0;background:#fff}</style>';

// The editor in miniature: one paragraph and one image, whose Media Library
// opens only when `dialog` is set. Saving posts the canvas to the site.
const editor = (id, name, saved, { dialog }) => `${STYLE}
<button id="overview">Document Overview</button><div class="block-editor-list-view-tree" id="tree">Tree</div>
<div class="block-editor-block-toolbar"><button id="replace">Replace</button><div role="menuitem" id="open">Media Library</div></div>
<main class="is-root-container"><div id="text">${saved.match(/<p>.*?<\/p>/)[0].replace('<p>', '<p data-type="core/paragraph" contenteditable="true">')}${name === 'covered' ? '<div class="cover"></div>' : ''}</div>
<figure data-type="core/image" data-block="${Math.random()}">${saved.match(/<img[^>]*>/)[0]}</figure></main>
<div role="dialog" id="dialog" hidden><button role="tab">Media Library</button><div class="attachment" id="other">other</div><button id="choose">Select</button></div>
<script>{
const at = (id) => document.getElementById(id);
const tree = at('tree'); tree.remove();
at('overview').onclick = () => tree.isConnected ? tree.remove() : document.body.append(tree);
at('open').onclick = () => { at('dialog').hidden = ${!dialog}; };
at('other').onclick = () => at('other').setAttribute('aria-checked', 'true');
at('choose').onclick = () => { document.querySelector('figure img').src = '/uploads/other.png'; at('dialog').hidden = true; };
const block = (name) => ({ name, isValid: true, attributes: {}, innerBlocks: [] });
const store = {
  __unstableIsEditorReady: () => true, getCurrentTemplateId: () => 'theme//page', getRenderingMode: () => 'post-only',
  getEditorBlocks: () => [block('core/paragraph'), block('core/image')],
  getBlockOrder: (root) => root ? [] : ['a'], getBlock: () => block('core/image'), getBlocksByName: () => [],
  isSavingPost: () => false, didPostSaveRequestFail: () => false, isEditedPostDirty: () => false, clearSelectedBlock() {}, removeAllNotices() {},
  savePost: () => fetch('/save/${id}', { method: 'POST', body: '<p>' + document.querySelector('p').textContent + '</p><figure><img src="' + document.querySelector('figure img').getAttribute('src') + '"></figure>' }),
};
window.wp = { blocks: { getBlockType: () => ({}) }, data: { select: () => store, dispatch: () => store, resolveSelect: () => ({ getCurrentTheme: async () => ({}), getEntityRecord: async () => null }) } };
}</script>`;

test('a probe that timed out is repeated alone, and only a second failure is reported', { timeout: 120_000 }, async (t) => {
  try { await (await (await import('playwright')).chromium.launch()).close(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'editor-probe-retry-'));
  const post = (id) => path.join(root, `post-${id}`);
  PAGES.forEach((name, id) => fs.writeFileSync(post(id), content(name)));
  // What happened, in order: each editor load, whether it opened the original content, and each save.
  const events = [];
  const loads = PAGES.map(() => 0);
  const server = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://site.test');
    const html = (body) => { response.setHeader('content-type', 'text/html'); response.end(body); };
    if (url.pathname === '/wp-login.php') return html('<form action="/wp-admin/"><input id="user_login"><input id="user_pass"><button id="wp-submit">Log in</button></form>');
    if (url.pathname === '/wp-admin/') return html('Dashboard');
    if (url.pathname === '/wp-admin/post.php') {
      const id = Number(url.searchParams.get('post'));
      const saved = fs.readFileSync(post(id), 'utf8');
      loads[id]++;
      events.push({ load: PAGES[id], original: saved === content(PAGES[id]) });
      return html(editor(id, PAGES[id], saved, { dialog: PAGES[id] === 'covered' || (PAGES[id] === 'busy' && loads[id] > 1) }));
    }
    if (url.pathname.startsWith('/save/')) {
      let body = '';
      request.on('data', (chunk) => { body += chunk; }).on('end', () => { fs.writeFileSync(post(url.pathname.slice(6)), body); events.push({ save: PAGES[url.pathname.slice(6)] }); response.end(); });
      return undefined;
    }
    const id = PAGES.indexOf(url.pathname.replaceAll('/', ''));
    if (id >= 0) return html(`${STYLE}<main>${fs.readFileSync(post(id), 'utf8')}</main>`);
    response.statusCode = 404;
    return response.end();
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => { server.closeAllConnections(); server.close(); fs.rmSync(root, { recursive: true, force: true }); });
  const base = `http://127.0.0.1:${server.address().port}`;
  const cli = path.join(root, 'wp.mjs');
  fs.writeFileSync(cli, `import fs from 'node:fs';
const [, a, b, id, file] = process.argv.slice(2);
if (a === 'user' && b === 'list') process.stdout.write('admin');
if (a === 'post' && b === 'list') process.stdout.write(${JSON.stringify(JSON.stringify(PAGES.map((name, ID) => ({ ID, url: `${base}/${name}/` }))))});
if (a === 'post' && b === 'get') process.stdout.write(fs.readFileSync(${JSON.stringify(path.join(root, 'post-'))} + id, 'utf8'));
if (a === 'post' && b === 'update') fs.copyFileSync(file, ${JSON.stringify(path.join(root, 'post-'))} + id);
`);

  const findings = [];
  const pages = await editorPages(base, root, `node ${cli}`, (finding) => findings.push(finding), undefined, [1440], undefined, [], new Map(), { theme: false, needsWrapperMeasurement: () => true });

  const of = (name) => findings.filter((finding) => finding.route === `/${name}/`);
  await t.test('a timeout followed by a pass is no finding', () => assert.deepEqual(of('busy'), []));
  await t.test('a probe that times out twice is one finding that says so', () => {
    assert.equal(of('dead').length, 1);
    const [{ check, measured, evidence }] = of('dead');
    assert.deepEqual([check, measured, evidence.image], ['editor_saved_image', true, 'img:/uploads/own.png']);
    assert.match(evidence.error, /^Tried twice, .*first attempt timed out\. locator\.waitFor: Timeout 10000ms exceeded[^]*getByRole\('dialog'\)/);
  });
  await t.test('covered text is a wrong result, not a timeout: reported without a retry', () => {
    assert.deepEqual(of('covered').map((finding) => finding.check).sort(), ['editor_real_controls', 'editor_saved_text']);
    for (const { evidence } of of('covered')) assert.match(evidence, /^No editable text .*1 covered/);
  });
  await t.test('retries run after every first attempt, one at a time, over the original content', () => {
    assert.deepEqual(loads, [2, 2, 1]);
    const repeated = events.slice(events.findIndex((event, at) => event.load && events.slice(0, at).some((earlier) => earlier.load === event.load)));
    assert.deepEqual(repeated.map((event) => event.load).filter(Boolean).sort(), ['busy', 'dead']);
    assert.ok(repeated.every((event, at) => (event.load ? event.original : repeated[at - 1].load === event.save)), JSON.stringify(events));
    assert.deepEqual(pages.map((page) => page.route), ['/busy/', '/dead/', '/covered/'], 'a repeated page is listed once');
    assert.deepEqual(pages.map((page) => page.wrapperRedundancy?.redundant_groups), [1, 1, 1], 'probe retries keep the original page measurements');
    PAGES.forEach((name, id) => assert.equal(fs.readFileSync(post(id), 'utf8'), content(name)));
  });
});
