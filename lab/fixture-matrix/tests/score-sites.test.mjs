import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { chromium } from 'playwright';
import { collectVisualParityDiagnostics } from '../collectors/visual-parity.mjs';
import { unmeasuredEditing } from '../editing-results.mjs';
import { checkPublishedEdit, checkPublishedPicture, pictureOccurrence, publishedSnapshot } from '../published-edit.mjs';
import { clickFirstWord, selectPicture } from '../score-editing.mjs';
import { normalizeFixtureMatrixResult } from '../result.mjs';
import { combinedTable, compareScores, keepImages, latestRows, prepareScoreImport, scoreRow, scoreRows, table } from '../score-sites.mjs';
import { writeFixtureMatrixArtifacts } from '../result.mjs';

const summary = (...gate_failure_reasons) => ({ gate_failure_reasons, passed_fixture_count: gate_failure_reasons.length ? 0 : 1, not_run_fixture_count: 0 });
const visual = { category: 'visual_mismatch', reason: 'Aligned visual parity mismatch: 250/1000 pixels (25.00%) exceed the 0.00% threshold.' };

test('a run that broke has no score, and an exact match scores zero', () => {
  assert.equal(scoreRow('a', 390, summary(visual)).mismatch, 0.25);
  assert.deepEqual([scoreRow('a', 390, summary())].map(({ status, mismatch }) => [status, mismatch]), [['passed', 0]]);
  for (const broken of [undefined, { gate_failure_reasons: [], passed_fixture_count: 0, failed_fixture_count: 0 }, summary({ category: 'runtime_execution_failed', reason: 'exit 1' })]) {
    const row = scoreRow('a', 390, broken);
    assert.deepEqual([row.status, row.mismatch], ['error', null]);
  }
});

test('two versions are compared per site and width', () => {
  const row = (site, mismatch, status = 'failed', invalid_blocks = 0) => ({ site, width: 390, status, mismatch, invalid_blocks });
  const { compared, worse, better } = compareScores(
    [row('same', 0.2), row('worse', 0.1), row('better', 0.3), row('breaks', 0.1), row('invalid', 0.1), row('gone', 0.1)],
    [row('same', 0.2005), row('worse', 0.2), row('better', 0), row('breaks', null, 'error'), row('invalid', 0.1, 'failed', 2), row('new', 0.9)],
  );
  assert.equal(compared, 5);
  assert.deepEqual(worse.map((line) => line.split('@')[0]), ['worse', 'breaks', 'invalid']);
  assert.deepEqual(better, ['better@390: 30.00% -> 0.00%']);
});

test('a repeated site counts with its newest row', () => {
  const rows = latestRows('{"site":"a","width":390,"status":"error"}\n{"site":"a","width":1280,"mismatch":0.3}\n{"site":"a","width":390,"mismatch":0.1}\n');
  assert.deepEqual(rows.map(({ width, mismatch }) => [width, mismatch]), [[390, 0.1], [1280, 0.3]]);
});

test('one import gives a row per width, each with its own difference', () => {
  const phone = { ...visual, surface_id: 'front-page-w1280', reason: visual.reason.replace('250/1000', '10/1000') };
  assert.deepEqual(scoreRows('a', [390, 1280], summary(visual, phone)).map(({ width, mismatch }) => [width, mismatch]), [[390, 0.25], [1280, 0.01]]);
  assert.deepEqual(scoreRows('a', [390, 1280], summary(phone)).map(({ status, mismatch }) => [status, mismatch]), [['passed', 0], ['failed', 0.01]]);
  assert.deepEqual(scoreRows('a', [390, 1280], undefined).map(({ status }) => status), ['error', 'error']);
});

test('differences in one payload keep the width they were compared at', () => {
  const comparison = (folder, mismatchPixels) => ({ schema: 'wp-codebox/visual-compare/v1', comparison: { mismatchPixels, totalPixels: 1000, mismatchRatio: mismatchPixels / 1000 }, files: { sourceScreenshot: `files/browser/visual-compare/${folder}/source.png`, candidateScreenshot: `files/browser/visual-compare/${folder}/candidate.png` } });
  const found = collectVisualParityDiagnostics({ comparisons: [comparison('site', 250), comparison('site--front-page-w1280', 10)] }, { gate: true });
  assert.deepEqual(found.map(({ surface_id, mismatch_pixels }) => [surface_id, mismatch_pixels]), [[undefined, 250], ['front-page-w1280', 10]]);
});

test('a page the editor shows wrong is not exact, and getting there is worse', () => {
  const site = (name, editor) => scoreRows(name, [390, 1280], summary(), {}, editor);
  const good = site('a', { status: 'passed', problems: [] });
  const bad = site('b', { status: 'failed', problems: ['other height'] });
  const text = table([...good, ...bad]);
  assert.match(text, /editor shows it right: \*\*1\*\*/);
  assert.match(text, /\| b \| 0\.00% \| 0\.00% \| \*\*other height\*\* \|/);
  assert.equal(compareScores(good, bad.map((row) => ({ ...row, site: 'a' }))).worse.length, 2);
});

test('buttons count at the widths they were pressed at', () => {
  const [pressed, other] = scoreRows('a', [390, 768], summary(), {}, { status: 'passed', problems: [] });
  const text = table([{ ...pressed, controls: { works: 2, reacts: 2, broken: [] } }, { ...other, controls: null }]);
  assert.match(text, /works in the import: 1/);
  assert.match(text, /\| ok \| 2\/2 \|/);
});

test('edit scores count once per site, excluding none and unmeasured cases from attempts', () => {
  const editing = { heading: { status: 'passed' }, paragraph: { status: 'none' }, link: { status: 'not measured', reason: 'Browser closed.' }, pictures: [{ status: 'none' }], unchanged_save: { status: 'passed' } };
  const rows = scoreRows('a', [390, 1280], summary(), {}, null, editing);
  assert.deepEqual(rows[1].editing, editing);
  const text = table([...rows, scoreRow('b', 390, summary(), {}, null, { ...editing, link: { status: 'none' } })]);
  assert.match(text, /\| Editing \|/);
  assert.match(text, /2 of 2 \(1 not measured\)/);
  assert.match(text, /Designs where every edit works: 1/);
  assert.match(text, /Edits that work of all tried: 4 of 4/);
});

test('the report accepts legacy picture objects as well as picture arrays', () => {
  const passed = { status: 'passed' };
  const row = (site, pictures) => scoreRow(site, 1280, summary(), {}, null, { heading: passed, pictures });
  const absent = row('absent', { status: 'none' });
  assert.deepEqual(absent.editing.pictures, [{ status: 'none' }]);
  const report = table([absent, { ...row('broken', []), editing: { heading: passed, pictures: { status: 'failed' } } }, row('skipped', [{ status: 'not measured' }])]);
  assert.match(report, /\| absent .*\| 1 of 1 \|/);
  assert.match(report, /\| broken .*\| 1 of 2 \|/);
  assert.match(report, /\| skipped .*\| 1 of 1 \(1 not measured\) \|/);
});

test('a published redirect loop reports the first four document hops and only cookie names', async () => {
  const url = 'http://preview.example:3000/';
  let closed = false;
  const page = {
    on(_event, listener) { this.response = listener; },
    mainFrame() { return this; },
    async goto() {
      for (let hop = 1; hop <= 5; hop++) {
        const request = {
          isNavigationRequest: () => true, frame: () => this,
          allHeaders: async () => ({ cookie: `visitor=not-for-the-report${hop > 1 ? '; other=secret' : ''}` }),
        };
        this.response({ request: () => request, status: () => 302, url: () => url,
          headers: () => ({ location: `http://upstream.example:8000/hop${hop}?redirect_to=http%3A%2F%2Fpreview.example%3A3000%2F` }) });
      }
      throw new Error(`page.goto: net::ERR_TOO_MANY_REDIRECTS at ${url}`);
    },
  };
  const browser = { newContext: async () => ({ addCookies: async () => {}, newPage: async () => page, close: async () => { closed = true; } }) };
  await assert.rejects(publishedSnapshot(browser, url), (error) => {
    assert.equal(error.unmeasured, true);
    assert.match(error.message, /302 Location \/hop1.*302 Location \/hop2.*302 Location \/hop3.*302 Location \/hop4/);
    assert.match(error.message, /Cookies sent: .*visitor.*other/);
    assert.doesNotMatch(error.message, /\.example|hop5|not-for-the-report|secret/);
    return true;
  });
  assert.equal(closed, true);
});

test('a design-wide editing error is reported once and does not count as a tried edit', () => {
  const reason = 'The editor did not open.';
  const row = scoreRow('a', 1280, summary(), {}, null, unmeasuredEditing(reason));
  assert.deepEqual(row.editing.heading, { status: 'not measured' });
  assert.equal(row.editing.reason, reason);
  assert.equal(JSON.stringify(row).split(reason).length, 2);
  const report = table([row]);
  assert.match(report, /0 of 0 \(6 not measured\)/);
  assert.equal(report.split(reason).length, 2);
});

test('published edits match the visitor layout and require the word in every intended copy', () => {
  const heading = { key: 'h', tag: 'h1', text: 'Hello probeword', box: [50, 0, 160, 40] };
  const copy = { ...heading, key: 'copy', box: [150, 0, 160, 40] };
  const paragraph = { key: 'p', tag: 'p', text: 'Other text', box: [0, 45, 100, 20] };
  const expected = [heading, copy, paragraph];
  const edit = { marker: 'probeword' };
  assert.doesNotThrow(() => checkPublishedEdit(expected, [{ ...heading, id: 'wordpress' }, copy, { ...paragraph, box: [1, 45, 100, 20] }], edit));
  assert.throws(() => checkPublishedEdit(expected, [heading, { ...copy, text: 'Hello' }, paragraph], edit), /1 time at h; expected 2 at h, copy/);
  assert.throws(() => checkPublishedEdit(expected, [heading, copy, { ...paragraph, box: [2, 45, 100, 20] }], edit), /moved or resized/);
  assert.throws(() => checkPublishedEdit(expected, [heading, copy, { ...paragraph, text: 'Lost' }], edit), /changed on the published page/);
});

test('the visitor browser lays out the same inline edit in both visible copies', async (t) => {
  if (!existsSync(chromium.executablePath())) return t.skip('Chromium is not installed');
  const browser = await chromium.launch();
  t.after(() => browser.close());
  const label = '<span>Read <strong>more about tea</strong> <em>now</em></span>';
  const editor = await browser.newPage();
  await editor.setContent(`<p contenteditable>${label}</p>`);
  const text = editor.locator('p');
  const caret = await clickFirstWord(editor, text);
  assert.deepEqual([caret.text, caret.tag, caret.offset], ['more about tea', 'strong', 4]);
  await editor.keyboard.insertText(' probeword');
  assert.equal(await text.locator('strong').textContent(), 'more probeword about tea');
  await editor.close();
  const markup = (label, href, attrs = '') => `<style>
    section { display: flex; justify-content: center; gap: 12px }
  </style><header><a href="/old">Read more about tea now</a></header>
    <main><section><a href="${href}" ${attrs}>${label}</a><b>Neighbor</b></section>
    <section><a href="${href}">${label}</a><b>Neighbor</b></section></main>
    <section style="display:none"><a href="/old">${label}</a></section>
    <details><summary><span>Visible summary</span></summary><p>Hidden answer</p></details>
    <div style="opacity:0"><p>Transparent text</p></div>`;
  let html = markup(label, '/old');
  const server = createServer((_request, response) => response.end(html));
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const url = `http://127.0.0.1:${server.address().port}`;
  const before = await publishedSnapshot(browser, url);
  assert.equal(before.filter(({ tag, postContent }) => tag === 'a' && postContent).length, 2);
  assert.equal(before.some(({ text }) => text === 'Hidden answer' || text === 'Transparent text'), false);
  assert.equal(before.some(({ text }) => text === 'Visible summary'), true);
  const target = before.find(({ tag, postContent }) => tag === 'a' && postContent);
  const edit = { key: target.key, marker: 'probeword', href: `${url}/new`, caret, postContentOnly: true };
  const expected = await publishedSnapshot(browser, url, edit);
  assert.notDeepEqual(expected.find(({ tag }) => tag === 'b').box, before.find(({ tag }) => tag === 'b').box);
  html = markup(label.replace('more', 'more probeword'), '/new', 'id="wordpress" class="wp-added"');
  const after = await publishedSnapshot(browser, url);
  checkPublishedEdit(expected, after, edit);
});

test('picture selection clicks past a heading covering the center of the canvas image', async (t) => {
  if (!existsSync(chromium.executablePath())) return t.skip('Chromium is not installed');
  const browser = await chromium.launch();
  t.after(() => browser.close());
  const page = await browser.newPage();
  await page.setContent(`<iframe style="margin: 40px" srcdoc='
    <div data-block="photo"><img style="width:200px;height:120px"></div>
    <h2 data-block="title" data-type="core/heading" style="position:absolute;top:40px;left:70px;margin:0">Heading</h2>'></iframe>`);
  await page.evaluate(() => {
    let block;
    window.wp = { data: { select: () => ({ getSelectedBlock: () => block }), dispatch: () => ({ clearSelectedBlock: () => { block = null; } }) } };
    const canvas = document.querySelector('iframe').contentDocument;
    canvas.addEventListener('click', (event) => {
      if (event.isTrusted) block = { clientId: event.target.closest('[data-block]').dataset.block };
    });
  });
  const image = page.frameLocator('iframe').locator('img');
  await selectPicture(page, image, 'photo');
  await image.evaluate((el) => { el.ownerDocument.querySelector('h2').style.inset = '0'; });
  await assert.rejects(selectPicture(page, image, 'photo'), /core\/heading took the click/);
});

test('the expected picture uses the replacement instead of the original responsive sources', async (t) => {
  if (!existsSync(chromium.executablePath())) return t.skip('Chromium is not installed');
  const browser = await chromium.launch();
  t.after(() => browser.close());
  const server = createServer((request, response) => {
    if (request.url.endsWith('.svg')) {
      response.setHeader('Content-Type', 'image/svg+xml');
      response.end('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="90"/>');
    } else {
      response.end('<picture><source srcset="/source.svg"><img srcset="/responsive.svg" src="/original.svg"></picture>');
    }
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const url = `http://127.0.0.1:${server.address().port}`;
  const before = await publishedSnapshot(browser, url);
  const target = before.find(({ tag }) => tag === 'img');
  assert.equal(target.src, '/source.svg');
  const expected = await publishedSnapshot(browser, url, { picture: true, key: target.key, url: `${url}/new.svg` });
  const photo = expected.find(({ tag }) => tag === 'img');
  assert.deepEqual([photo.src, photo.loaded, photo.box], ['/new.svg', true, target.box]);
});

test('a published picture replacement must preserve its box', () => {
  const photo = { key: 'img', tag: 'img', src: '/original.jpg', loaded: true, box: [0, 0, 100, 80] };
  const replaced = { ...photo, src: '/replacement.jpg' };
  const edit = { key: photo.key, original: photo.src, path: '/replacement-1024x768.jpg', picture: true };
  assert.doesNotThrow(() => checkPublishedPicture([photo], [replaced], edit));
  assert.doesNotThrow(() => checkPublishedEdit([replaced], [{ ...replaced, src: edit.path }], edit));
  assert.throws(() => checkPublishedEdit([replaced], [{ ...replaced, box: [0, 0, 24, 24] }], edit), /24, 24/);
  const elsewhere = Object.assign([photo], { servedImages: [edit.path] });
  assert.throws(() => checkPublishedPicture([photo], elsewhere, edit), /contained the replacement address but it was not drawn/);
  const stale = Object.assign([photo], { images: [{ key: photo.key, src: edit.path }] });
  assert.throws(() => checkPublishedPicture([photo], stale, edit), /still drew original.jpg/);
});

test('picture matching counts a hidden slide before the visible copy of the same file', () => {
  const slide = { key: 'slide', src: '/tasting.webp', alt: '' };
  const article = { ...slide, key: 'article' };
  const blocks = [{ ...slide, id: 'image-1' }, { ...article, id: 'image-2' }];
  assert.equal(pictureOccurrence(article, [slide, article], blocks)?.id, 'image-2');
  assert.equal(pictureOccurrence(article, [slide, article], blocks.slice(0, 1)), undefined);
});

test('the combined table shows both worst scores, browser widths and counts for both modes', () => {
  const widths = [390, 768, 1024, 1280, 1920];
  const row = (site, width, mismatch, opened) => ({ site, width, mismatch, opened, status: mismatch === null ? 'error' : 'passed' });
  const allWidths = (site, scores, opened) => widths.map((width, i) => row(site, width, scores[i] ?? 0, opened));
  const raw = [...allWidths('a', [0.8]), ...allWidths('b', [0.001, 0.002]), ...allWidths('d', [])];
  const browser = [...allWidths('a', [], 'captured'), ...allWidths('b', [0.01, 0.4], 'incomplete'), row('c', 390, null, 'failed'), row('d', 390, 0, 'no_scripts')];
  const text = combinedTable(raw, browser);
  assert.match(text, /Front page within 1% at every width: 2 removed, 1 browser/);
  assert.match(text, /Front page exact at every width: 1 removed, 1 browser/);
  assert.match(text, /\| Site \| Removed worst \| Browser worst \| 390 px \| 768 px \| 1024 px \| 1280 px \| 1920 px \| Opened \|/);
  const lines = text.split('\n').filter((line) => /^\| [abcd] \|/.test(line));
  assert.deepEqual(lines, [
    '| c |  | did not run | did not run |  |  |  |  | failed |',
    '| b | 0.20% | 40.00% | 1.00% | 40.00% | 0.00% | 0.00% | 0.00% | incomplete |',
    '| a | 80.00% | 0.00% | 0.00% | 0.00% | 0.00% | 0.00% | 0.00% | captured |',
    '| d | 0.00% | 0.00% | 0.00% |  |  |  |  | no_scripts |',
  ]);
  assert.match(table(browser), /\| captured \|/);
  assert.equal(compareScores(raw, browser.map((score) => ({ ...score, scripts: 'browser' }))).compared, 0);
});

test('the report CLI renders single and combined tables without installed packages', (t) => {
  const work = mkdtempSync(path.join(tmpdir(), 'score-report-'));
  t.after(() => rmSync(work, { recursive: true, force: true }));
  for (const file of ['fixture-matrix/score-sites.mjs', 'fixture-matrix/editing-results.mjs', 'import-loop/upload.mjs', 'import-loop/entry.mjs']) {
    const copy = path.join(work, file);
    mkdirSync(path.dirname(copy), { recursive: true });
    cpSync(new URL(`../../${file}`, import.meta.url), copy);
  }
  const cli = path.join(work, 'fixture-matrix', 'score-sites.mjs');
  const row = { site: 'a', width: 390, status: 'passed', mismatch: 0 };
  writeFileSync(path.join(work, 'removed.jsonl'), JSON.stringify(row));
  writeFileSync(path.join(work, 'browser.jsonl'), JSON.stringify({ ...row, opened: 'captured' }));
  const report = (...files) => execFileSync(process.execPath, [cli, '--table', ...files], { cwd: work, encoding: 'utf8' });
  assert.match(report('browser.jsonl'), /\| a \| 0\.00% \| \? \| \? \| captured \|/);
  assert.match(report('removed.jsonl', 'browser.jsonl'), /\| a \| 0\.00% \| 0\.00% \| 0\.00% \| captured \|/);
});

function scoreFixture(t, html, { wallTime, staticFiles = false } = {}) {
  const work = mkdtempSync(path.join(tmpdir(), 'score-import-'));
  t.after(() => rmSync(work, { recursive: true, force: true }));
  const directory = path.join(work, 'sites', 'design');
  mkdirSync(directory, { recursive: true });
  writeFileSync(path.join(directory, 'index.html'), html);
  const client = path.join(work, 'client.mjs');
  // Stand in for DLA's browser/export boundary. The loopback fetch, script,
  // receipt and the matrix artifact consumed by the import are exercised.
  writeFileSync(client, `
import assert from 'node:assert/strict';
import { existsSync, mkdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { createContext, runInContext } from 'node:vm';
const staticFiles = ${JSON.stringify(staticFiles)};
if (process.argv[2] === '--help') {
  if (staticFiles) console.log('    --static-files' + (staticFiles === 'directory' ? ' <directory>' : '') + '  Capture supplied HTML files');
  process.exit(0);
}
const [origin, outputFlag, output, ...args] = process.argv.slice(2);
assert.equal(outputFlag, '--output');
assert.deepEqual(args, ['--trusted-origin', origin, '--time-budget', '120000', '--route-reserve', '0', '--json', ...(staticFiles ? ['--static-files'] : []), ...(staticFiles === 'directory' ? [path.resolve(output, '../sites/design')] : [])]);
const html = await (await fetch(origin)).text();
const heading = { textContent: html.match(/<h1>([^<]*)<\\/h1>/)[1] };
const scripts = [...html.matchAll(/<script([^>]*)>([^<]*)<\\/script>/g)];
const context = createContext({ document: { querySelector: () => heading } });
const wallTime = ${JSON.stringify(wallTime ?? null)};
if (wallTime) runInContext('Date = new Proxy(Date, { construct: (target, args) => new target(...(args.length ? args : [' + JSON.stringify(wallTime) + '])) })', context);
for (const [, , script] of scripts) runInContext(script, context);
const websiteDir = path.join(output, 'export', 'website');
mkdirSync(websiteDir, { recursive: true });
// Echo the injected clock as an exporter might; it must not reach the import.
const injected = scripts.filter(([, attrs]) => attrs).map(([tag]) => tag).join('');
const exportedClock = staticFiles === 'flag' ? injected.replace(/<script[^>]*>/, '<script>') : injected;
writeFileSync(path.join(websiteDir, 'index.html'), exportedClock + '<h1>' + heading.textContent + '</h1>');
const routes = [{ url: origin + '/', path: 'website/index.html' }];
for (const route of ['/about', '/nested']) {
  const page = await fetch(origin + route);
  const supplied = route === '/about' ? 'about.html' : 'nested/index.htm';
  assert.equal(page.ok, existsSync(path.join(output, '../sites/design', supplied)));
  if (!page.ok) continue;
  const body = await page.text();
  const expected = route === '/about' ? '<h1>About</h1>' : '<h1>Nested</h1>';
  assert.equal(body, injected + expected);
  if (route === '/about') continue; // Deliberately omitted from the export.
  mkdirSync(path.join(websiteDir, 'nested'));
  writeFileSync(path.join(websiteDir, 'nested/index.html'), body);
  routes.push({ url: page.url, path: 'website/nested/index.html' });
}
const receipt = path.join(output, 'export', 'capture-receipt.json');
writeFileSync(receipt, JSON.stringify({ source: { url: origin }, routes, summary: { complete: true } }));
console.log(JSON.stringify({ websiteDir, receipt }));
`);
  async function run(scripts, entry = client, date) {
    const selection = await prepareScoreImport(directory, work, scripts, entry, date);
    const outputDirectory = path.join(work, `artifacts-${scripts}`);
    writeFixtureMatrixArtifacts({ fixture_root: path.dirname(directory), outputDirectory, ...selection });
    const artifact = JSON.parse(readFileSync(path.join(outputDirectory, 'design', 'artifact.json'), 'utf8'));
    const imported = Object.fromEntries(artifact.files.map((file) => [file.path, Buffer.from(file.content_base64, 'base64').toString()]));
    const source = readFileSync(path.join(outputDirectory, 'design', 'source', 'index.html'), 'utf8');
    return { opened: selection.opened, imported, source };
  }
  return { directory, run };
}

const scriptedDesign = '<!doctype html><h1>Original</h1><script>document.querySelector("h1").textContent = "Changed";</script>';
test('browser imports the changed page, removed imports raw, and both compare to the original', async (t) => {
  const { directory, run } = scoreFixture(t, scriptedDesign);
  mkdirSync(path.join(directory, 'nested'));
  writeFileSync(path.join(directory, 'nested', 'index.htm'), '<h1>Nested</h1>');
  const browser = await run('browser', undefined, '2027-01-15T12:00:00Z');
  const removed = await run('removed');
  assert.equal(browser.opened, 'captured');
  assert.equal(browser.imported['website/index.html'], '<h1>Changed</h1>');
  assert.equal(browser.imported['website/nested/index.html'], '<h1>Nested</h1>');
  assert.equal(removed.imported['website/index.html'], scriptedDesign);
  assert.equal(browser.source, removed.source);
  assert.match(browser.source, /<h1>Original<\/h1><script>/);
});

test('capture runs the page at the comparison time regardless of the wall clock', async (t) => {
  const raw = '<!doctype html><html><head><script>var hour = new Date().getUTCHours();</script></head><body><h1>Raw</h1><script>document.querySelector("h1").textContent = "Opening hours: " + hour;</script></body></html>';
  for (const [wallTime, staticFiles] of [['2027-01-15T05:00:00Z', 'directory'], ['2027-01-15T22:00:00Z', 'flag']]) {
    const { run } = scoreFixture(t, raw, { wallTime, staticFiles });
    const result = await run('browser', undefined, '2027-01-15T14:00:00Z');
    assert.equal(result.opened, 'captured');
    assert.equal(result.imported['website/index.html'], '<h1>Opening hours: 14</h1>');
    assert.equal(result.source, (await run('removed')).source);
  }
});

test('browser skips capture when there are no executable scripts', async (t) => {
  const raw = '<h1>Static</h1><!-- <script>ignored()</script> --><script type="application/ld+json">{}</script>';
  const { run } = scoreFixture(t, raw);
  const result = await run('browser', '/not/a/client');
  assert.equal(result.opened, 'no_scripts');
  assert.equal(result.imported['website/index.html'], raw);
});

test('browser imports all raw files when a supplied page is missing from the capture', async (t) => {
  const { directory, run } = scoreFixture(t, scriptedDesign);
  writeFileSync(path.join(directory, 'about.html'), '<h1>About</h1>');
  const result = await run('browser');
  assert.equal(result.opened, 'incomplete');
  assert.equal(result.imported['website/index.html'], scriptedDesign);
  assert.equal(result.imported['website/about.html'], '<h1>About</h1>');
});

test('a capture-client failure falls back to the raw files', async (t) => {
  const { run } = scoreFixture(t, scriptedDesign);
  const result = await run('browser', '/not/a/client');
  assert.equal(result.opened, 'failed');
  assert.equal(result.imported['website/index.html'], scriptedDesign);
});

test('inline handlers and javascript addresses on secondary pages trigger capture', async (t) => {
  for (const html of ['<button onclick="void 0">Click</button>', '<a href="&#x09;JaVaScRiPt:void 0">Click</a>']) {
    const { directory, run } = scoreFixture(t, '<h1>Static home</h1>');
    writeFileSync(path.join(directory, 'about.html'), html);
    // Reaching the missing client proves the capture was attempted.
    assert.equal((await run('browser', '/not/a/client')).opened, 'failed');
  }
});

test('an editor that could not be compared says why', () => {
  const results = [{ fixture_id: 'a', status: 'passed', editor_presentation: { matched_rendering: { status: 'unavailable', equivalent_canvas_widths: false, diagnostic: 'it crashed' } } }];
  const { summary } = normalizeFixtureMatrixResult({ matrix: { fixtures: [{ id: 'a' }] }, results });
  assert.deepEqual(summary.editor_rendering, [{ fixture_id: 'a', status: 'unavailable', problems: ['not compared: it crashed'] }]);
});

test('the pictures of a run are kept by site and width', () => {
  const dir = mkdtempSync(path.join(tmpdir(), 'score-images-'));
  try {
    const png = (width) => { const bytes = Buffer.alloc(24); bytes.writeUInt32BE(width, 16); return bytes; };
    mkdirSync(path.join(dir, 'run'), { recursive: true });
    for (const [name, width] of [['1-source', 390], ['2-source', 1280], ['3-diff', 390], ['4-presentation-editor', 1280], ['5-presentation-diff', 1280], ['6-presentation-frontend', 1000]]) writeFileSync(path.join(dir, 'run', `${name}.png`), png(width));
    keepImages('a', path.join(dir, 'run'), path.join(dir, 'kept'));
    assert.deepEqual(readdirSync(path.join(dir, 'kept')).sort(), ['a-1280-source.png', 'a-390-diff.png', 'a-390-source.png', 'a-editor-page.png', 'a-editor.png']);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
