// authoring_parity counts a new entry's title, but a title behind a fixed
// header is counted and still invisible. The title has to be visible where
// the page opens, unless the source covers its own title too.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { authoringLandmarks, authoringParityFindings, compareAuthoringCluster, compareAuthoringLandmarks } from '../../../lib/authoring-parity.mjs';

const BAR = 'position:fixed;top:0;left:0;right:0;height:96px;';
const page = (before, space = 0, title = '<h1 style="margin:0">New page</h1>') =>
  `<body style="margin:0">${before}<main style="padding-top:${space}px">${title}<p>Body copy.</p></main></body>`;

test('a title is covered only by an element painted over it where the page opens', async () => {
  const cases = {
    'fixed header over the title': [page(`<header style="${BAR}background:#fff">Menu</header>`), true],
    'header whose child paints': [page(`<header style="${BAR}"><div style="height:96px;background:#fff">Menu</div></header>`), true],
    'header that lets clicks through': [page(`<header style="${BAR}background:#fff;pointer-events:none">Menu</header>`), true],
    'image over the title': [page(`<img alt="" style="${BAR}width:100%" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=">`), true],
    'header above the title': [page(`<header style="${BAR}background:#fff">Menu</header>`, 150), false],
    'transparent header': [page(`<header style="${BAR}">Menu</header>`), false],
    'faded overlay': [page(`<div style="${BAR}background:#fff;opacity:0"></div>`), false],
    'faint tint': [page(`<div style="${BAR}background:rgba(0, 0, 0, 0.1)"></div>`), false],
    'header behind the title': [page(`<header style="${BAR}background:#fff;z-index:-1">Menu</header>`), false],
    'title that ignores the pointer': [page('', 0, '<h1 style="pointer-events:none">New page</h1>'), false],
    'title with its own background': [page('', 0, '<h1><span style="background:#fff">New page</span></h1>'), false],
    'title below the first screen': [page(`<header style="${BAR}background:#fff">Menu</header>`, 2000), false],
    'one of two titles covered': [page(`<header style="${BAR}background:#fff">Menu</header>`, 0, '<h1>New page</h1><h2 style="margin-top:200px">New page</h2>'), false],
  };
  const browser = await chromium.launch();
  try {
    const tab = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    for (const [name, [html, expected]] of Object.entries(cases)) {
      await tab.setContent(html);
      const landmarks = await tab.evaluate(authoringLandmarks, 'New page');
      assert.ok(landmarks.title > 0, `${name}: the title is counted`);
      assert.equal(landmarks.titleCovered === true, expected, name);
      assert.equal(await tab.evaluate(() => scrollY), 0, `${name}: the page is left where it was`);
    }
  } finally { await browser.close(); }
});

test('a main heading in the page content is its title when worded unlike the page name', async () => {
  const content = html => `<body><header><h1>Site name</h1></header><main><div class="entry-content">${html}<p>Body copy.</p></div></main></body>`;
  const cases = {
    'reworded heading': [content('<h1>Cards to discover birds</h1><h1>Second</h1>'), 1],
    'heading that repeats the name': [content('<h2>Bird cards</h2><h1>Discover</h1>'), 1],
    'section heading only': [content('<p>Copy above.</p><h2>A question?</h2>'), 0],
    'site name only': [content(''), 0],
    'empty heading': [content('<h1><img alt="" width="20" height="20"></h1>'), 0],
    'template heading outside the content': ['<body><main><p>Copy above.</p><h1>Untitled</h1><div class="entry-content"><p>Body copy.</p></div></main></body>', 0],
  };
  const browser = await chromium.launch();
  try {
    const tab = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    for (const [name, [html, expected]] of Object.entries(cases)) {
      await tab.setContent(html);
      assert.equal((await tab.evaluate(authoringLandmarks, 'Bird cards')).title, expected, name);
    }
  } finally { await browser.close(); }
});

const visible = { title: 1, date: 0, author: 0, terms: 0, sidebar: 0, related: 0, comments: 0, contentLeft: 200, contentWidth: 1040 };
const covered = { ...visible, titleCovered: true };

test('a covered title fails unless the source covers its title too', () => {
  assert.deepEqual(compareAuthoringLandmarks(visible, covered), { pass: false, differences: ['titleCovered'] });
  assert.equal(compareAuthoringLandmarks(covered, covered).pass, true);
  assert.equal(compareAuthoringLandmarks(covered, visible).pass, true);
  assert.equal(compareAuthoringLandmarks(visible, visible).pass, true);
  // A source page without a visible title is the title count's difference.
  assert.deepEqual(compareAuthoringLandmarks({ ...visible, title: 0 }, covered).differences, ['title']);
});

test('a covered title is a finding against the cluster its siblings agree on', () => {
  const siblings = ['/privacy/', '/terms/'].map(path => ({ sibling: `http://site.test${path}`, landmarks: visible }));
  const result = compareAuthoringCluster(siblings, covered);
  assert.equal(result.pass, false);
  assert.deepEqual(result.differences, ['titleCovered']);
  const row = { cluster: 'page × theme//page', sibling: siblings[0].sibling, sibling_template: 'theme//page', probe_template: 'theme//authored-page', siblings, landmarks: { imported: visible, new_post: covered }, pass: result.pass, differences: result.differences };
  const [finding] = authoringParityFindings([row], 'http://site.test');
  assert.equal(finding.route, '/privacy/');
  assert.deepEqual(finding.evidence.differences, ['titleCovered']);
});
