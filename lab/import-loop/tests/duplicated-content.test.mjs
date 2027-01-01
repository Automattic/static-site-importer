import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { contentOccurrences, duplicatedContent, duplicatedContentOnPage, imageSource, repeatedKeys } from '../duplicated-content.mjs';
import { duplicatedContentFindings } from '../checks.mjs';

const WIDTHS = [390, 768, 1440];
const heading = (text) => `<!-- wp:heading -->\n<h2 class="wp-block-heading">${text}</h2>\n<!-- /wp:heading -->`;
const group = (className, inner) => `<!-- wp:group {"className":"${className}"} -->\n<div class="wp-block-group ${className}">${inner}</div>\n<!-- /wp:group -->`;

// Issue #3252: one heading shipped as a desktop copy and a mobile copy.
const breakpointCopies = group('desktop-only', heading('Build your <strong>dream</strong> home')) + group('mobile-only', heading('Build your <strong>dream</strong> home'));
// The same heading on three visible cards: repeated structure, not duplication.
const cardGrid = ['a', 'b', 'c'].map((c) => group(`card card-${c}`, heading('Build your dream home'))).join('');
const css = '<style>@media (max-width: 767px) { .desktop-only { display: none } } @media (min-width: 768px) { .mobile-only { display: none } }</style>';
const rendered = (content, head = `<meta name="viewport" content="width=device-width, initial-scale=1">${css}`) => `<!doctype html><html><head>${head}</head><body><main><div class="wp-block-post-content">${content.replace(/<!--[^]*?-->/g, '')}</div></main></body></html>`;
const deviceOnly = 'data-blocks-engine-capture-device-only';
const deviceCopies = ['desktop', 'tablet', 'mobile'].map((device) => group(device, heading('A field guide to cloud types')).replace('class="wp-block-group', `${deviceOnly}="${device}" class="wp-block-group`)).join('');
const deviceSelection = `<script>
  const ua = navigator.userAgent;
  // Without a viewport meta tag, mobile layout is wider than the device screen.
  const device = navigator.maxTouchPoints && innerWidth > screen.width
    ? (/PhoneFixture/.test(ua) ? 'mobile' : /TabletFixture/.test(ua) ? 'tablet' : 'desktop')
    : 'desktop';
  addEventListener('DOMContentLoaded', () => {
    for (const el of document.querySelectorAll('[${deviceOnly}]')) el.hidden = el.getAttribute('${deviceOnly}') !== device;
  });
</script>`;

test('saved content yields text runs and images with block paths', () => {
  const markup = group('hero', heading('Build your <strong>dream</strong> &amp; home') + '<!-- wp:image -->\n<figure class="wp-block-image"><img src="/wp-content/uploads/2024/01/hero-1024x768.jpg" alt=""/></figure>\n<!-- /wp:image --><!-- wp:paragraph --><p>Short</p><!-- /wp:paragraph -->');
  assert.deepEqual(contentOccurrences(markup), [
    { kind: 'text', key: 'buildyourdream&home', text: 'build your dream & home', block_path: 'core/group > core/heading' },
    { kind: 'image', key: '/wp-content/uploads/2024/01/hero.jpg', block_path: 'core/group > core/image' },
  ]);
  assert.equal(imageSource('https://example.com/wp-content/uploads/a-scaled.png'), '/wp-content/uploads/a.png');
});

test('copies visible at disjoint widths are one duplicate; copies visible together are none', () => {
  const copies = contentOccurrences(breakpointCopies);
  const [key] = repeatedKeys(copies);
  const at = (width, device, visible) => ({ width, device, matches: [{ ...key, visible }] });
  const found = duplicatedContent(copies, [at(390, 'mobile', [false, true]), at(768, 'tablet', [true, false]), at(1440, 'desktop', [true, false])]);
  assert.deepEqual(found, { duplicates: [{ text: 'build your dream home', occurrences: 2, copies: [
    { block_path: 'core/group > core/heading', visible_widths: [768, 1440], visible_devices: ['tablet', 'desktop'] },
    { block_path: 'core/group > core/heading', visible_widths: [390], visible_devices: ['mobile'] },
  ] }], unmeasured: [] });

  const sameWidth = duplicatedContent(copies, [at(768, 'desktop', [true, false]), at(768, 'tablet', [false, true])]);
  assert.deepEqual(sameWidth.duplicates[0].copies.map((copy) => copy.visible_devices), [['desktop'], ['tablet']]);

  const cards = contentOccurrences(cardGrid);
  const [cardKey] = repeatedKeys(cards);
  const all = { ...cardKey, visible: [true, true, true] };
  assert.deepEqual(duplicatedContent(cards, [{ width: 390, device: 'mobile', matches: [all] }]), { duplicates: [], unmeasured: [] });
});

test('a rendered count mismatch lists the affected key and device without a gap in the check', () => {
  const copies = contentOccurrences(breakpointCopies);
  const [key] = repeatedKeys(copies);
  const result = duplicatedContent(copies, [
    { width: 390, device: 'mobile', matches: [{ ...key, visible: [true] }] },
    { width: 1440, device: 'desktop', matches: [{ ...key, visible: [true, false] }] },
  ]);
  assert.equal(result.duplicates.length, 0);
  assert.deepEqual(result.unmeasured.map(({ mismatches }) => mismatches.map(({ device }) => device)), [['mobile']]);
  assert.deepEqual(duplicatedContentFindings(result, '/'), [], 'one text that cannot be matched must not leave the site unmeasured');
});

// A loop prints both copies its template stores once per post.
const loopCopies = `<!-- wp:query --><div class="wp-block-query"><!-- wp:post-template -->${breakpointCopies}<!-- /wp:post-template --></div><!-- /wp:query -->`;
const printedLoop = `<ul>${['a', 'b'].map((post) => `<li class="wp-block-post ${post}">${breakpointCopies}</li>`).join('')}</ul>`;
// Two copies of a choice, and its words once more in the entries of a list.
const choice = (className) => `<!-- wp:acme/choice --><select class="${className}"><option>Newest first</option><option>Lowest price</option></select><!-- /wp:acme/choice -->`;
const spreadWords = choice('desktop-only') + group('entries', '<!-- wp:paragraph --><p>Newest first</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Lowest price</p><!-- /wp:paragraph -->') + choice('mobile-only');

test('copies that a loop prints once per post are told apart', () => {
  const copies = contentOccurrences(loopCopies), [key] = repeatedKeys(copies);
  const at = (width, visible, loops) => ({ width, device: 'desktop', matches: [{ ...key, visible, loops }] });
  const found = duplicatedContent(copies, [at(390, [false, true, false, true], [0, 0, 1, 1]), at(1440, [true, false, true, false], [0, 0, 1, 1])]);
  assert.deepEqual([found.unmeasured, found.duplicates[0].copies.map((copy) => copy.visible_widths)], [[], [[1440], [390]]]);
  // One post shows fewer copies, or the copies are in no loop: nothing tells which is which.
  assert.equal(duplicatedContent(copies, [at(390, [true, true, true, true], [0, 1, 1, 1])]).unmeasured.length, 1);
  assert.equal(duplicatedContent(contentOccurrences(breakpointCopies), [at(390, [true, true, true, true], [0, 0, 1, 1])]).unmeasured.length, 1);
});

test('a duplicate is one blocker per owner and route, linked to any source device document finding', () => {
  assert.deepEqual(duplicatedContentFindings({ duplicates: [], unmeasured: [] }, '/'), []);
  const dup = [{ text: 'x', occurrences: 2, copies: [] }];
  const marked = { text: 'y', occurrences: 2, copies: [{ capture_device_only: 'mobile' }] };
  const [finding, capture] = duplicatedContentFindings({ duplicates: [...dup, marked], unmeasured: [] }, '/', [{ check: 'source_device_documents', signature: 'abc', occurrences: [{ route: '/' }] }]);
  assert.equal(capture.owner_repo, 'data-liberation-agent');
  assert.deepEqual(capture.evidence, { count: 1, duplicates: [marked], source_device_documents: ['abc'] });
  assert.equal(finding.check, 'block_duplicated_content');
  assert.equal(finding.stage, 'editability');
  assert.equal(finding.owner_repo, 'blocks-engine');
  assert.deepEqual(finding.evidence, { count: 1, duplicates: dup, source_device_documents: ['abc'] });
  assert.equal(duplicatedContentFindings({ error: 'boom' }, '/')[0].measured, false);
});

test('device copies already present in the capture do not count as import duplication', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dup-provenance-'));
  try {
    const inherited = 'Sourdough baking schedule', introduced = 'Saturday pastry selection';
    const imported = group('mobile-only', heading(inherited) + heading(introduced))
      + group('desktop-only', heading(inherited) + heading(introduced));
    const capture = `<main><div ${deviceOnly}="mobile"><h2>${inherited}</h2></div>
      <section data-blocks-engine-capture-device-hide="mobile"><h2>${inherited}</h2></section>
      <h2>${introduced}</h2><h2>${introduced}</h2></main>`;
    const file = path.join(dir, 'fixture.html');
    fs.writeFileSync(file, rendered(imported));
    const result = await duplicatedContentOnPage(browser, `file://${file}`, imported, WIDTHS, [], capture);
    const [finding] = duplicatedContentFindings(result, '/fixture/');
    assert.equal(finding.owner_repo, 'blocks-engine');
    assert.deepEqual(finding.evidence.duplicates.map(({ text, occurrences }) => [text, occurrences]), [[introduced.toLowerCase(), 2]]);
    assert.deepEqual(result.unmeasured, []);
  } finally {
    await browser.close();
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('rendered fixtures distinguish user-agent and breakpoint copies from repeated cards', async (t) => {
  let browser;
  try { browser = await (await import('playwright')).chromium.launch(); } catch (error) { t.skip(`chromium unavailable: ${error.message.split('\n')[0]}`); return; }
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dup-content-'));
  try {
    const page = (name, content, head) => { const file = path.join(dir, `${name}.html`); fs.writeFileSync(file, rendered(content, head)); return `file://${file}`; };
    const result = await duplicatedContentOnPage(browser, page('copies', breakpointCopies), breakpointCopies, WIDTHS);
    assert.equal(result.duplicates.length, 1);
    assert.deepEqual(result.duplicates[0].copies.map((c) => c.visible_widths), [[768, 1440], [390]]);
    assert.deepEqual(await duplicatedContentOnPage(browser, page('cards', cardGrid), cardGrid, WIDTHS), { duplicates: [], unmeasured: [] });

    const looped = await duplicatedContentOnPage(browser, page('loop', printedLoop), loopCopies, WIDTHS);
    assert.deepEqual([looped.unmeasured, looped.duplicates.length], [[], 1]);
    const spread = await duplicatedContentOnPage(browser, page('spread', spreadWords), spreadWords, WIDTHS);
    assert.deepEqual([spread.unmeasured, spread.duplicates[0].copies.map((c) => c.visible_widths)], [[], [[768, 1440], [390, 768, 1440], [390]]]);

    // An image the page prints as the drawing itself, in two colors of one shape.
    const icon = (color) => `<svg viewBox="0 0 8 4"><path d="M0 0l4 4 4-4z" fill="${color}"></path></svg>`;
    const image = (color, src) => `<!-- wp:image ${JSON.stringify({ metadata: { blocksEngineInlineSvg: { svg: icon(color), src } } })} --><figure class="wp-block-image"><img src="${src}" alt=""/></figure><!-- /wp:image -->`;
    const icons = group('desktop-only', image('red', '/uploads/one.svg')) + group('mobile-only', image('red', '/uploads/one.svg')) + image('blue', '/uploads/two.svg');
    const printed = (stored) => stored.replace(/<!-- wp:image (\{.*?\}) -->(<figure[^>]*>)<img[^>]*>/g, (_, json, figure) => figure + JSON.parse(json).metadata.blocksEngineInlineSvg.svg);
    const drawn = await duplicatedContentOnPage(browser, page('drawn', printed(icons)), icons, WIDTHS);
    assert.deepEqual([drawn.unmeasured, drawn.duplicates.map((d) => [d.src, d.copies.map((c) => c.visible_widths)])], [[], [['/uploads/one.svg', [[768, 1440], [390]]]]]);
    const lost = await duplicatedContentOnPage(browser, page('lost', printed(icons).replace(icon('blue'), '')), icons, WIDTHS);
    assert.deepEqual([lost.duplicates, lost.unmeasured.map(({ key }) => key)], [[], ['/uploads/one.svg']], 'drawings that cannot be told apart stay unmeasured');

    // A photo the page serves in another file than the saved one.
    const photo = `<!-- wp:image --><figure><img src="/uploads/one.svg" srcset="/uploads/other.svg 2x" alt=""/></figure><!-- /wp:image -->`, photos = group('desktop-only', photo) + group('mobile-only', photo);
    const dense = await browser.newContext({ deviceScaleFactor: 2 });
    try { assert.deepEqual((await duplicatedContentOnPage(dense, page('photos', photos), photos, WIDTHS)).unmeasured, []); } finally { await dense.close(); }

    // What a closed section holds is a copy too: a press shows it.
    const section = group('desktop-only', heading('Everything the plan includes')) + group('mobile-only', `<!-- wp:details --><details class="wp-block-details"><summary>More</summary>${heading('Everything the plan includes')}</details><!-- /wp:details -->`);
    const folded = await duplicatedContentOnPage(browser, page('folded', section), section, WIDTHS);
    assert.deepEqual(folded.duplicates[0]?.copies.map((c) => c.visible_widths), [[768, 1440], [390]]);

    const reference = ['mobile', 'tablet', 'desktop'].map((profile, i) => ({
      route: '/fixture/', state: 'baseline', profile, viewport: WIDTHS[i], viewportHeight: 900,
      userAgent: ['PhoneFixture', 'TabletFixture', 'DesktopFixture'][i], browserProfile: { isMobile: i < 2, hasTouch: i < 2 },
    }));
    const deviceResult = await duplicatedContentOnPage(browser, page('device-copies', deviceCopies, deviceSelection), deviceCopies, WIDTHS, reference);
    const [finding] = duplicatedContentFindings(deviceResult, '/fixture/');
    assert.equal(finding.owner_repo, 'data-liberation-agent');
    assert.equal(finding.evidence.count, 1);
    assert.deepEqual(finding.evidence.duplicates[0].copies.map((c) => [c.visible_widths, c.visible_devices, c.capture_device_only]), [
      [[1440], ['desktop'], 'desktop'], [[768], ['tablet'], 'tablet'], [[390], ['mobile'], 'mobile'],
    ]);
  } finally {
    await browser.close();
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
