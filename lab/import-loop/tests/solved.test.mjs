import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { inheritRoutes } from '../changed-routes.mjs';
import { checkImport } from '../checks.mjs';
import { SOLVED_CHECKS, solvedResult } from '../solved.mjs';

const finding = (check, severity, extra = {}) => ({ signature: check, check, severity, subject: 'page', occurrences: [{ route: '/', width: 1440, evidence: { count: 2 } }], ...extra });
const measured = SOLVED_CHECKS;

test('solved needs nothing remaining and nothing unmeasured; owner setup does not count', () => {
  const setup = finding('commerce_scorecard_operator_readiness', 'advisory');
  const clean = solvedResult([setup], { measured });
  assert.equal(clean.pass, true);
  assert.deepEqual([clean.remaining, clean.unmeasured, clean.owner_setup.length], [[], [], 1]);

  const advisory = solvedResult([finding('block_nesting_deep', 'advisory')], { measured });
  assert.equal(advisory.pass, false);
  assert.deepEqual(advisory.remaining, [{ check: 'block_nesting_deep', route: '/', width: 1440, subject: 'page', evidence: { count: 2 } }]);

  assert.deepEqual(solvedResult([]).unmeasured.map(({ check }) => check), SOLVED_CHECKS, 'a measurement nobody made is listed');
  for (const left of [
    solvedResult([finding('editor', 'blocker', { measured: false })], { measured }),
    solvedResult([], { measured, unmeasured: [{ check: 'exact_visual', route: '/' }] }),
    solvedResult([], { measured, coverage: [{ check: 'popup_does_not_open', status: 'measured', not_shown: [{ route: '/', width: 390, label: 'Menu' }] }] }),
  ]) assert.deepEqual([left.pass, left.remaining.length, left.unmeasured.length], [false, 0, 1]);
});

test('an evaluation of changed routes keeps the other routes\' solved entries and never passes a check it did not run', () => {
  const copy = (route) => ({ check: 'content_stored_per_device', route, evidence: {} });
  const evaluation = (routes, remaining, coverage) => ({ routes, findings: [], visual: [], coverage, solved: solvedResult([], { measured, remaining }) });
  const base = evaluation(['/', '/a/'], [copy('/'), copy('/a/')], [{ check: 'editor', status: 'measured' }, { check: 'theme_checks', status: 'measured' }]);
  const now = evaluation(['/'], [], [{ check: 'editor', status: 'measured' }]);
  const merge = (before) => inheritRoutes(before, now, ['/', '/a/'], (route) => route === '/', () => true).solved;
  assert.deepEqual(merge(base).remaining.map(({ route }) => route), ['/a/'], 'fixed on /, still there on /a/');
  assert.deepEqual(merge(base).unmeasured.map(({ check }) => check), ['theme_checks']);
  const { solved: _, ...older } = base;
  assert.deepEqual(merge(older).unmeasured.map(({ check }) => check), [...SOLVED_CHECKS, 'theme_checks']);
});

// One page whose list is stored for phones and again for wider screens, whose
// template part holds two headings, and whose cards repeat a line on purpose.
const block = (name, inner, className) => `<!-- wp:${name}${className ? ` ${JSON.stringify({ className })}` : ''} -->\n<${name === 'group' ? 'div' : 'p'} class="${className || ''}">${inner}</${name === 'group' ? 'div' : 'p'}>\n<!-- /wp:${name} -->`;
const p = (text) => block('paragraph', text), group = (inner, className) => block('group', inner, className);
const picture = '<!-- wp:image --><figure><img src="/brush.svg" width="9" height="9"></figure><!-- /wp:image -->';
const services = [p('A workshop about soap'), p('Bring your own towel'), p('Bring your own towel'), '<!-- wp:image --><figure><img src="/towel.svg" width="9" height="9"></figure><!-- /wp:image -->'].join('');
const documents = {
  'templates/page': '<!-- wp:template-part {"slug":"header"} /--><!-- wp:post-content /-->',
  'parts/header': group(p('Open every day of the week'), 'phone') + group(p('Open every day of the week'), 'wide'),
  'post/7': group(group(services, 'phone') + group(services, 'wide')) + group(group(picture, 'phone') + group(picture, 'wide')) + ['a', 'b', 'c'].map((name) => group(p('Read more about this'), name)).join(''),
};

test('evaluation lists content stored once per device, one entry per region, and blocks on text', async (t) => {
  try { await (await (await import('playwright')).chromium.launch()).close(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'solved-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  // The phone layout is chosen by user agent: a narrow desktop window never shows it.
  const server = http.createServer((request, response) => {
    if (request.url.endsWith('.svg')) return response.writeHead(200, { 'content-type': 'image/svg+xml' }).end('<svg xmlns="http://www.w3.org/2000/svg"/>');
    const phone = /iPhone/.test(request.headers['user-agent']);
    response.writeHead(200, { 'content-type': 'text/html' }).end(`<!doctype html><style>.${phone ? 'wide' : 'phone'} { display: none }</style><body>${documents['parts/header']}<main>${documents['post/7']}</main>`);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  const write = (file, value) => { fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true }); fs.writeFileSync(path.join(dir, file), value); };
  const url = 'https://www.example.test/', source_path = 'website/index.html';
  write(`source/www.example.test/${source_path}`, '<p>Captured</p>');
  write('source/www.example.test/capture-receipt.json', JSON.stringify({ producer: { name: 'data-liberation', version: '0.62.28' }, source: { url }, reports: [], routes: [{ path: source_path, url }] }));
  write('site/wp-content/static-site-importer/run/import-report.json', JSON.stringify({ materialization_receipt: {} }));
  write('site/wp-content/static-site-importer/run/materialization-receipt.json', JSON.stringify({ skipped_targets: [{ source_path, wordpress_route: '/' }] }));
  write('wp.mjs', `console.log('\\nstored-documents:' + ${JSON.stringify(JSON.stringify({ pages: { '/': { template: 'templates/page', post: 'post/7' } }, documents }))})`);
  const { result, output } = await checkImport({
    url, 'wp-url': `http://127.0.0.1:${server.address().port}`, site: path.join(dir, 'site'), source: path.join(dir, 'source'), out: path.join(dir, 'checks'),
    'wp-cli': `${process.execPath} ${path.join(dir, 'wp.mjs')}`, 'check-scope': [{ check: 'content_stored_per_device', cells: [{ route: null }] }],
  }, { serve: false, measureSolved: true });

  const found = result.solved.remaining.filter(({ check }) => check === 'content_stored_per_device');
  assert.deepEqual(found.map(({ route, evidence: { copies, text, texts, images } }) => ({ route, copies, text, texts, images })), [
    { route: '/', text: 'open every day of the week', texts: 1, images: [], copies: [
      { block_path: 'parts/header > core/group[1] > core/paragraph[1]', widths: [390] }, { block_path: 'parts/header > core/group[2] > core/paragraph[1]', widths: [768, 1440] }] },
    { route: '/', text: 'a workshop about soap', texts: 2, images: ['/towel.svg'], copies: [
      { block_path: 'post/7 > core/group[1] > core/group[1]', widths: [390] }, { block_path: 'post/7 > core/group[1] > core/group[2]', widths: [768, 1440] }] },
    { route: '/', text: '', texts: 0, images: ['/brush.svg'], copies: [
      { block_path: 'post/7 > core/group[2] > core/group[1] > core/image[1]', widths: [390] }, { block_path: 'post/7 > core/group[2] > core/group[2] > core/image[1]', widths: [768, 1440] }] },
  ]);
  // Text blocks; pictures alone count for solved only.
  const [blocking, ...others] = result.findings.filter(({ check }) => check === 'content_stored_per_device');
  assert.deepEqual([others.length, blocking.severity, blocking.owner_repo, blocking.occurrences.map(({ evidence }) => evidence.text)], [0, 'blocker', 'data-liberation-agent', ['open every day of the week', 'a workshop about soap']]);
  assert.deepEqual(output.solved, { pass: false, remaining: result.solved.remaining.length, unmeasured: result.solved.unmeasured.length });
  assert.deepEqual(result.solved.unmeasured.filter(({ check }) => SOLVED_CHECKS.includes(check)).map(({ check }) => check), SOLVED_CHECKS.slice(0, 3));
});

test('a gate, and an evaluation with a blocker, never ask the live source for solved', async (t) => {
  try { await (await (await import('playwright')).chromium.launch()).close(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'solved-live-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const serve = async (body) => {
    const asked = [], server = http.createServer((request, response) => { asked.push(request.url); response.writeHead(200, { 'content-type': 'text/html' }).end(body); });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    t.after(() => server.close());
    return { asked, url: `http://127.0.0.1:${server.address().port}/` };
  };
  const html = (text) => `<!doctype html><html><body><h1>${text}</h1></body></html>`;
  const live = await serve(html('Garden')), site = await serve(html('Imported garden')), source_path = 'website/index.html';
  const write = (file, value) => { fs.mkdirSync(path.dirname(path.join(dir, file)), { recursive: true }); fs.writeFileSync(path.join(dir, file), value); };
  write(`source/127.0.0.1/${source_path}`, html('Garden'));
  write('source/127.0.0.1/capture-receipt.json', JSON.stringify({ producer: { name: 'data-liberation', version: '0.62.28' }, source: { url: live.url }, reports: [], routes: [{ path: source_path, url: live.url }] }));
  write('site/wp-content/static-site-importer/run/materialization-receipt.json', JSON.stringify({ skipped_targets: [{ source_path, wordpress_route: '/' }] }));
  write('wp.mjs', 'console.log("{}")');
  const evaluate = async (diagnostics, options, extra = {}) => {
    write('site/wp-content/static-site-importer/run/import-report.json', JSON.stringify({ materialization_receipt: {}, diagnostics }));
    live.asked.length = 0;
    const { result } = await checkImport({ url: live.url, 'wp-url': site.url, site: path.join(dir, 'site'), source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': `${process.execPath} ${path.join(dir, 'wp.mjs')}`,
      'check-scope': ['exact_visual', 'import_report'].map((check) => ({ check, cells: [{ route: null }] })), ...extra }, { serve: false, ...options });
    return { asked: live.asked.length, reason: result.solved.unmeasured.find(({ check }) => check === 'exact_visual')?.reason };
  };
  const blocker = [{ type: 'raw_html_companion_block', source_path, selector: 'main', context: { block_name: 'example/raw' } }];
  assert.deepEqual(await evaluate([], {}), { asked: 0, reason: 'measured by evaluate.mjs only' });
  assert.deepEqual(await evaluate(blocker, { measureSolved: true }), { asked: 0, reason: 'not measured while blockers remain' });
  assert.ok((await evaluate([], { measureSolved: true })).asked > 0);
  assert.ok((await evaluate(blocker, { measureSolved: true }, { 'measure-solved': 'always' })).asked > 0);
});

test('a page whose type has no block editor does not keep a site from being solved', () => {
  const solved = (coverage) => solvedResult([], { measured: SOLVED_CHECKS, coverage: [{ check: 'editor_breakage', status: 'measured', ...coverage }] });
  const product = { route: '/product/cup/', width: 1440, reason: 'post_type_without_a_block_editor' }, lost = { route: '/lost/', width: 1440, reason: 'not_a_page_with_a_block_editor' };
  assert.equal(solved({ without_block_editor: [product] }).pass, true);
  assert.deepEqual(solved({ not_judged: [lost] }).unmeasured.map(({ check, route }) => [check, route]), [['editor_breakage', '/lost/']]);
});
