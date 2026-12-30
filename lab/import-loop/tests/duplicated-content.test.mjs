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

test('a rendered count mismatch reports the affected key and device as unmeasured', () => {
  const copies = contentOccurrences(breakpointCopies);
  const [key] = repeatedKeys(copies);
  const result = duplicatedContent(copies, [
    { width: 390, device: 'mobile', matches: [{ ...key, visible: [true] }] },
    { width: 1440, device: 'desktop', matches: [{ ...key, visible: [true, false] }] },
  ]);
  const [finding] = duplicatedContentFindings(result, '/');
  assert.equal(finding.check, 'block_duplicated_content');
  assert.equal(finding.measured, false);
  assert.deepEqual(finding.evidence, { unmeasured: [
    { ...key, saved_count: 2, mismatches: [{ width: 390, device: 'mobile', rendered_count: 1 }] },
  ] });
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
