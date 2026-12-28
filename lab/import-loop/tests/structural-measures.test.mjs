import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright';
import * as checks from '../checks.mjs';
import { measureWrappers } from '../wrapper-census.mjs';
import { listViewFailure } from '../list-view.mjs';
import { excess, occurrences } from '../progress.mjs';

const { blockStructureFindings } = checks;

// Blocks as editor.mjs's walk records them: document order, depth from 1 and a
// `parent` index. `page(n, p, g)` nests n groups ending in a paragraph (depth
// n + 1), then g top-level groups of one paragraph and p top-level paragraphs.
const chain = (groups, start = 0) => [
  ...Array.from({ length: groups }, (_, i) => ({ name: 'core/group', depth: i + 1, parent: i ? start + i - 1 : -1, valid: true })),
  { name: 'core/paragraph', depth: groups + 1, parent: start + groups - 1, valid: true },
];
const page = (groups, paragraphs, extraGroups = 0) => {
  const blocks = chain(groups);
  for (let i = 0; i < extraGroups; i++) {
    const at = blocks.length;
    blocks.push({ name: 'core/group', depth: 1, parent: -1, valid: true }, { name: 'core/paragraph', depth: 2, parent: at, valid: true });
  }
  for (let i = 0; i < paragraphs; i++) blocks.push({ name: 'core/paragraph', depth: 1, parent: -1, valid: true });
  return blocks;
};
const finding = (check, blocks) => blockStructureFindings(blocks).find((f) => f.check === check) ?? null;
const listView = (blocks) => { const failure = listViewFailure(blocks); return failure && { check: 'editor_list_view', evidence: failure.evidence }; };
const asFinding = (found) => ({ occurrences: [{ route: '/', width: 1440, evidence: found.evidence }] });

// Each row: a route past its limit, and the same route after a partial fix
// that is still past it (fewer levels, or fewer wrappers).
const table = [
  { check: 'block_nesting_deep', measure: (b) => finding('block_nesting_deep', b), before: page(16, 20), after: page(12, 20), value: 17, limit: 10 },
  { check: 'editor_list_view', measure: listView, before: page(14, 5), after: page(11, 5), value: (14 - 8) / 8 + (14 / 20 - 0.5) / 0.5, limit: 0 },
];

for (const row of table) {
  test(`${row.check}: a route past its limit carries evidence.measure, and a partial reduction lowers excess at the same count`, () => {
    const before = row.measure(row.before), after = row.measure(row.after);
    assert.ok(before, 'the route before the fix fails the check');
    assert.ok(after, 'the partially fixed route still fails the check');
    assert.equal(typeof before.evidence.measure.value, 'number');
    assert.equal(before.evidence.measure.limit, row.limit);
    assert.ok(Math.abs(before.evidence.measure.value - row.value) < 1e-3, `${before.evidence.measure.value} ≈ ${row.value}`);
    assert.equal(occurrences(asFinding(after)), occurrences(asFinding(before)));
    assert.ok(excess(asFinding(after)) < excess(asFinding(before)), `excess ${excess(asFinding(after))} < ${excess(asFinding(before))}`);
    assert.ok(excess(asFinding(after)) > 0);
  });
}

test('wrapper findings use the share proven redundant in the browser', async (t) => {
  const executablePath = process.env.WRAPPER_TEST_CHROMIUM || chromium.executablePath();
  const system = spawnSync('which', ['chromium'], { encoding: 'utf8' });
  const browser = await chromium.launch({ executablePath: process.env.WRAPPER_TEST_CHROMIUM || (system.status === 0 ? system.stdout.trim() : executablePath) });
  t.after(() => browser.close());
  const paragraph = '<!-- wp:paragraph --><p>Demo</p><!-- /wp:paragraph -->';
  const group = (inside, paint = '') => `<!-- wp:group --><div class="wp-block-group"${paint}>${inside}</div><!-- /wp:group -->`;
  const painted = ' style="background:red"';
  for (const { name, blocks, saved, selected, value, fails } of [
    { name: 'over 10%', blocks: page(1, 23), saved: group(paragraph) + paragraph.repeat(23), selected: true, value: 1 },
    { name: 'under 10% despite many groups', blocks: page(3, 0, 11), saved: group(group(group(paragraph, painted), painted)) + group(paragraph, painted).repeat(11), selected: true },
    { name: 'below the minimum', blocks: page(1, 22), saved: group(paragraph) + paragraph.repeat(22), selected: false },
    { name: 'failed measurement', blocks: page(1, 23), saved: group(paragraph) + paragraph.repeat(23), selected: true, fails: true },
  ]) {
    await t.test(name, async () => {
      const url = `data:text/html,${encodeURIComponent(`<main>${fails ? paragraph : saved}</main>`)}`;
      let sample;
      if (selected) {
        const frontend = await browser.newPage({ viewport: { width: 1440, height: 900 } });
        try {
          await frontend.goto(url);
          sample = await measureWrappers(browser, url, saved, undefined, frontend);
          assert.equal(frontend.isClosed(), false);
        } finally { await frontend.close(); }
      }
      const find = (sample) => blockStructureFindings(blocks, sample).find((f) => f.check === 'block_wrapper_heavy');
      const found = find(sample);
      if (fails) {
        assert.match(sample.error, /no saved groups aligned/);
        assert.equal(found.measured, false);
        assert.equal(find(undefined).measured, false);
      } else if (value !== undefined) {
        assert.ok(found, 'a page with provably redundant groups fails');
        assert.deepEqual(found.evidence.measure, { value, limit: 0.1 });
        assert.deepEqual(['groups', 'leaves', 'redundant_groups', 'unrendered_groups', 'unmatched_groups'].map((key) => found.evidence[key]), [1, 24, 1, 0, 0]);
      } else {
        if (selected) assert.equal(sample.redundant_groups, 1);
        assert.equal(found, undefined);
      }
      assert.equal(checks.needsWrapperMeasurement(blocks), selected);
    });
  }
});

test('editor_list_view records depth and group share in its evidence and message', () => {
  const failure = listViewFailure(page(14, 5));
  assert.equal(failure.evidence.depth, 14);
  assert.equal(failure.evidence.block_depth, 15);
  assert.equal(failure.evidence.group_share, 0.7);
  assert.match(failure.message, /depth 14 \(limit 8\), group share 0\.7 \(limit 0\.5\)/);
});

test('the thresholds are unchanged: shallow or group-light routes do not fail', () => {
  assert.equal(listViewFailure(page(8, 0)), null, 'eight group levels is at the limit');
  assert.equal(listViewFailure(page(14, 15)), null, 'half groups or fewer passes');
  assert.equal(listViewFailure([]), null);
  assert.equal(finding('block_nesting_deep', page(9, 20)), null, 'depth 10 is at the limit');
});

test('block_nesting_deep leaves out levels a block type requires, but counts columns', () => {
  const nested = (names, required) => names.map((name, i) => ({ name, depth: i + 1, parent: i - 1, valid: true, ...(required.includes(name) ? { required: true } : {}) }));
  const groups = Array(7).fill('core/group');
  const tabs = nested([...groups, 'core/tabs', 'core/tab-panels', 'core/tab-panel', 'core/group', 'core/paragraph'], ['core/tab-panels', 'core/tab-panel']);
  assert.equal(finding('block_nesting_deep', tabs), null, 'twelve levels, two of them required');
  const deeper = finding('block_nesting_deep', [...tabs, { name: 'core/group', depth: 12, parent: 10, valid: true }, { name: 'core/paragraph', depth: 13, parent: 12, valid: true }]);
  assert.deepEqual([deeper.evidence.depth, deeper.evidence.block_depth], [11, 13], 'a wrapper the import adds still counts');
  assert.equal(finding('block_nesting_deep', nested([...groups, 'core/columns', 'core/column', 'core/group', 'core/paragraph'], ['core/column'])).evidence.depth, 11);
});

// authoring_parity title landmark (SSI#3703, f32b40b4c78b): WordPress stored
// "Terms & Conditions" as "Terms-Conditions" while the heading reads
// "Terms &amp; Conditions"; the heading is still the post title.
test('authoring_parity counts a heading as the title when its words match the stored title', async (t) => {
  const { authoringParityExpression } = await import('../../../lib/authoring-parity.mjs');
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  try {
    const cases = [
      ['Terms-Conditions', 'Terms &amp;amp; Conditions', 1],
      ['Terms-Conditions', 'Terms &amp; Conditions', 1],
      ['About', 'About Elijah Louis', 0],
    ];
    for (const [title, heading, expected] of cases) {
      const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
      let recorded;
      await page.route('http://parity.test/**', async (route) => {
        const request = route.request();
        if (request.method() === 'POST') {
          const { operation, evidence } = JSON.parse(request.postData());
          if (operation === 'record') recorded = evidence;
          const values = { list: { posts: [{ id: 1, type: 'page', url: 'http://parity.test/imported', title }], terms: [] }, create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' } };
          return route.fulfill({ json: values[operation] ?? true });
        }
        const probe = request.url().endsWith('/probe');
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="theme//page"><main><h1>${probe ? 'Authoring parity probe' : heading}</h1><div class="entry-content"><p>Body</p></div></main>` });
      });
      await page.goto('http://parity.test/endpoint');
      await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
      assert.equal(recorded[0].landmarks.imported.title, expected, `${title} / ${heading}`);
      assert.equal(recorded[0].differences.includes('title'), expected !== 1, `${title} / ${heading}`);
      await page.close();
    }
  } finally { await browser.close(); }
});

// authoring_parity content column (SSI#3749): a header can carry a drawer
// whose root is a <main> element (a collapsed side cart). That drawer is
// header chrome, not the page's main content: the imported page's body column
// is measured from the page, the same as on a probe whose header has no drawer.
test('authoring_parity measures the content column outside a <main> drawer inside the header', async (t) => {
  const { authoringParityExpression } = await import('../../../lib/authoring-parity.mjs');
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const drawer = '<main class="drawer" style="position:fixed;top:0;right:0;width:0;height:0;overflow:hidden"><p>Your cart is empty.</p></main>';
  const document = withDrawer => `<!doctype html><meta name="ssi-authoring-template" content="theme//page"><body style="margin:0"><div class="wp-site-blocks"><header><nav>Menu</nav>${withDrawer ? drawer : ''}</header><div class="entry-content" style="margin-left:240px;width:960px"><p>Body text in the page column.</p></div><footer><p>Footer</p></footer></div></body>`;
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  try {
    let recorded;
    await page.route('http://parity.test/**', async (route) => {
      const request = route.request();
      if (request.method() === 'POST') {
        const { operation, evidence } = JSON.parse(request.postData());
        if (operation === 'record') recorded = evidence;
        const values = { list: { posts: [{ id: 1, type: 'page', url: 'http://parity.test/imported', title: 'Imported' }], terms: [] }, create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' } };
        return route.fulfill({ json: values[operation] ?? true });
      }
      return route.fulfill({ contentType: 'text/html', body: document(request.url().endsWith('/imported')) });
    });
    await page.goto('http://parity.test/endpoint');
    await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
    const { imported, new_post: probe } = recorded[0].landmarks;
    assert.deepEqual([imported.contentLeft, imported.contentWidth], [240, 960], 'the imported column is measured from the page, not the header drawer');
    assert.deepEqual([probe.contentLeft, probe.contentWidth], [240, 960]);
    assert.equal(recorded[0].pass, true, JSON.stringify(recorded[0].differences));
  } finally { await browser.close(); }
});

test('authoring_parity measures archive cards and dates through display: contents wrappers', async () => {
  const { authoringLandmarks } = await import('../../../lib/authoring-parity.mjs');
  const { chromium } = await import('playwright');
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const measure = async display => {
      await page.setContent(`<!doctype html>
        <style>
          body { margin: 0; }
          main { margin-left: 100px; width: 1000px; }
          article { margin-left: 140px; width: 600px; }
          .wp-block-query, .wp-block-post-date { display: ${display}; }
        </style>
        <body class="archive"><main><div class="wp-block-query">
          <article><h2>Card title</h2><div class="wp-block-post-date">
            <time datetime="2026-11-23">Nov 23</time>
          </div><a href="#">Read more<span style="position: absolute; width: 1px; height: 1px; overflow: hidden; white-space: nowrap">: an article title long enough to run past the card</span></a>
          <details><summary>Share</summary>
            <ul style="position: absolute; left: 1300px; width: 300px"><li>Copy link</li></ul>
          </details></article>
        </div></main></body>`);
      return page.evaluate(authoringLandmarks, 'Archive');
    };
    const block = await measure('block');
    const contents = await measure('contents');
    const observed = JSON.stringify({ block, contents });
    for (const { date, related } of [block, contents]) {
      assert.deepEqual({ date, related }, { date: 1, related: 1 }, observed);
    }
    assert.deepEqual([block.contentLeft, block.contentWidth], [240, 600], 'measure the card, not the full-width query wrapper');
    for (const key of ['contentLeft', 'contentWidth']) {
      assert.ok(Number.isFinite(contents[key]) && Math.abs(contents[key] - block[key]) <= 4, observed);
    }
  } finally { await browser.close(); }
});

test('authoring_parity measures a boxless content column as the union of its visible fragments', async () => {
  const { authoringLandmarks } = await import('../../../lib/authoring-parity.mjs');
  const { chromium } = await import('playwright');
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    await page.setContent(`<!doctype html><body style="margin:0"><main>
      <div class="entry-content" style="display:contents"><span style="display:contents">Body text</span>
        <div style="margin-left:200px;width:300px;height:20px"></div>
        <div style="visibility:hidden;width:900px;height:20px">Hidden content</div>
      </div>
    </main></body>`);
    const { contentLeft, contentWidth } = await page.evaluate(authoringLandmarks, 'Page');
    assert.deepEqual([contentLeft, contentWidth], [0, 500]);
  } finally { await browser.close(); }
});
