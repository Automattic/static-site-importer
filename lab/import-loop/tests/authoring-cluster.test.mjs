// authoring_parity compares a new page with every sibling of its cluster
// (SSI#4025, loop signature 7b190ad949a9), not only the first one listed,
// and does not read an inline-level paragraph as a content column.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { authoringLandmarks, authoringParityExpression, authoringParityFindings, authoringParityPasses, compareAuthoringCluster } from '../../../lib/authoring-parity.mjs';

// Recorded at 1440 from a five-page import: the first listed sibling sets its
// copy in a narrower column than the others, one sibling has no body text.
const none = { title: 0, date: 0, author: 0, terms: 0, sidebar: 0, related: 0, comments: 0 };
const outlier = { ...none, contentLeft: 340, contentWidth: 668.265625, contentColumns: [[340, 668.265625], [536, 179], [346, 179]] };
const cards = { ...none, contentLeft: 140, contentWidth: 1160, contentColumns: [[140, 1160], [160, 320], [560, 320], [960, 320]] };
const gallery = { ...none, contentLeft: null, contentWidth: null };
const contact = { ...none, contentLeft: 140, contentWidth: 1160, contentColumns: [[140, 1160], [440, 560]] };
const probe = { ...none, contentLeft: 140, contentWidth: 1160, contentColumns: [[140, 1160]] };
const cluster = [outlier, cards, gallery, contact].map((landmarks, i) => ({ sibling: `http://site.test/${i}`, landmarks }));

test('a new page matching the column most siblings carry passes, whichever sibling is listed first', () => {
  const result = compareAuthoringCluster(cluster, probe);
  assert.deepEqual(result, { index: 1, majority: 2, matched: 2, pass: true, differences: [] });
  assert.equal(compareAuthoringCluster([...cluster].reverse(), probe).pass, true);
});

test('a new page matching only an outvoted sibling, or no sibling, still fails', () => {
  const outlierProbe = { ...none, contentLeft: 340, contentWidth: 668, contentColumns: [[340, 668]] };
  assert.deepEqual(compareAuthoringCluster(cluster, outlierProbe), { index: 1, majority: 2, matched: 1, pass: false, differences: ['contentLeft', 'contentWidth'] });
  const stray = { ...none, contentLeft: 600, contentWidth: 240 };
  assert.deepEqual(compareAuthoringCluster(cluster, stray), { index: 1, majority: 2, matched: 0, pass: false, differences: ['contentLeft', 'contentWidth'] });
  assert.equal(compareAuthoringCluster([{ landmarks: outlier }], probe).pass, false, 'a lone sibling must match');
});

test('a tie for the most support passes on either layout', () => {
  const pair = [outlier, contact].map(landmarks => ({ landmarks }));
  assert.equal(compareAuthoringCluster(pair, probe).pass, true);
  assert.equal(compareAuthoringCluster(pair, { ...none, contentLeft: 340, contentWidth: 668 }).pass, true);
});

// Recorded at 1440 from 15 posts sharing one template: each sets its body text
// at 280 / 880 above two related-post cards, except one without body text.
test('siblings that match each other only through different columns are not one layout', () => {
  const body = [280, 880], cards = [[966.65625, 413.34375], [60, 413.328125]];
  const post = columns => ({ landmarks: { ...none, title: 1, contentLeft: columns[0][0], contentWidth: columns[0][1], contentColumns: columns } });
  const posts = [post([body]), post([body, cards[0]]), post([body, cards[1]]), post(cards)];
  assert.deepEqual(compareAuthoringCluster(posts, post([body]).landmarks), { index: 0, majority: 3, matched: 3, pass: true, differences: [] });
  assert.equal(compareAuthoringCluster(posts, { ...post([body]).landmarks, title: 0 }).pass, false, 'a missing title fails');
  assert.equal(compareAuthoringCluster(posts, post([[0, 1440]]).landmarks).pass, false, 'a full-width post fails');
  assert.equal(compareAuthoringCluster(posts, post([cards[0]]).landmarks).pass, false, 'a post in the width of a card fails');
});

test('recorded evidence revalidates against every listed sibling', () => {
  const row = (siblings, pass) => ({ cluster: 'page × t//page', sibling: 'http://site.test/0', sibling_template: 't//page', probe_template: 't//authored-page', landmarks: { imported: outlier, new_post: probe }, siblings, pass });
  assert.equal(authoringParityPasses([row(cluster, true)]), true);
  assert.equal(authoringParityPasses([row(undefined, true)]), false, 'without siblings the row compares with its one sibling');
  assert.equal(authoringParityPasses([row(cluster.slice(0, 1), true)]), false, 'a forged pass is rejected');
});

test('templates of one content kind fail as occurrences of one finding', () => {
  const row = (cluster, route, pass = false) => ({ cluster, sibling: `http://site.test${route}`, pass });
  const rows = [
    row('taxonomy:post_tag × t//tag-audit', '/tag/audit/'), row('taxonomy:post_tag × t//tag-camera', '/tag/camera/'),
    row('page × t//page-contact', '/contact/'), row('page × t//page', '/about/', true),
  ];
  assert.deepEqual(authoringParityFindings(rows, 'http://site.test').map(({ subject, route }) => [subject, route]),
    [['taxonomy:post_tag', '/tag/audit/'], ['taxonomy:post_tag', '/tag/camera/'], ['page', '/contact/']]);
});

// Recorded at 1440 from an import whose pages use six templates (loop
// signature e28d1c2fcc9b): two text pages share a column, listing pages show
// one line in their hero, product pages have no body text, and the pages of
// the ordinary template each have a layout of their own.
const at = (left, width, title = 1) => ({ ...none, title, contentLeft: left, contentWidth: width, contentColumns: [[left, width]] });
const pageRows = (newPost, clusters) => Object.entries(clusters).map(([template, layouts]) => {
  const siblings = layouts.map((landmarks, i) => ({ sibling: `http://site.test/${template}-${i}/`, landmarks }));
  const { index, majority, matched, pass, differences } = compareAuthoringCluster(siblings, newPost);
  return { cluster: `page × t//${template}`, sibling: siblings[index].sibling, sibling_template: `t//${template}`, probe_template: 't//authored-page',
    landmarks: { imported: siblings[index].landmarks, new_post: newPost }, ...(siblings.length > 1 ? { siblings, matched, majority } : {}), pass, differences };
});
const templates = {
  'page-shared-text': [at(200, 1040), at(200, 1040)], 'page-shared-news': Array(8).fill(at(290, 1090)), 'page-shared-product': Array(10).fill(at(60, 198.6, 0)),
  'page-careers': [at(60, 1320, 0)], page: [at(225, 990), at(336, 768, 0), { ...none, title: 1, contentLeft: null, contentWidth: null }],
};
const failing = rows => authoringParityFindings(rows, 'http://site.test').map(({ route }) => route);

test('a new page that matches one shared page layout need not match pages with a template of their own', () => {
  const rows = pageRows(at(200, 1040), templates);
  assert.deepEqual(failing(rows), []);
  assert.equal(authoringParityPasses(rows), true);
});

// The gate measures a candidate on part of the site. The page that shows the
// new page's layout is shared can lie outside that part.
test('a scope narrows which clusters are reported, not which layouts are shared', () => {
  const scoped = (rows, routes) => authoringParityFindings(rows, 'http://site.test', routes).map(({ route }) => route);
  const matching = pageRows(at(200, 1040), templates);
  assert.deepEqual(scoped(matching, ['/page-shared-news-3', '/page-careers-0/']), []);
  const wrong = pageRows(at(220, 1000), templates);
  assert.deepEqual(scoped(wrong, ['/page-shared-news-3', '/page-careers-0/']), ['/page-shared-news-3/', '/page-careers-0/'], 'a cluster is reported at its page in the scope');
  assert.deepEqual(scoped(wrong, ['/elsewhere']), []);
  assert.equal(scoped(wrong).length, 5);
});

test('a new page that matches no shared page layout fails every cluster', () => {
  for (const wrong of [at(220, 1000), at(0, 1440), at(200, 1040, 0)]) {
    const rows = pageRows(wrong, templates);
    assert.equal(failing(rows).length, 5);
    assert.equal(authoringParityPasses(rows), false);
  }
  assert.equal(failing(pageRows(at(60, 1320, 0), templates)).length, 4, 'one page of its own is not a shared layout');
});

test('a new page is always compared with a layout the ordinary template shares', () => {
  const rows = pageRows(at(200, 1040), { ...templates, page: [at(140, 1160), at(140, 1160)] });
  assert.deepEqual(failing(rows), ['/page-0/']);
  assert.equal(authoringParityPasses(rows), false);
});

test('a match excuses only rows of the same content kind and new-page template, and only when its landmarks prove it', () => {
  const rows = pageRows(at(200, 1040), templates);
  const [text, news] = rows;
  assert.equal(failing([text, { ...news, cluster: 'event × t//event-news' }]).length, 1);
  assert.equal(failing([text, { ...news, probe_template: 't//page-other' }]).length, 1);
  assert.equal(failing([text, { ...news, cluster: 'taxonomy:category × t//category-news' }]).length, 1);
  const forged = { ...news, pass: true, matched: 8 };
  assert.equal(authoringParityPasses([forged, rows[2]]), false);
});

// Recorded at 1440 (loop signature e28d1c2fcc9b): free-form pages, each with a
// text column of its own, one of them without body text.
const freeForm = [at(619.5, 754.9, 0), at(67, 442, 0), at(706.3, 663, 0), { ...none, contentLeft: null, contentWidth: null }].map(side => ({ ...side, header: true }));
const newPage = (left, width, changes = {}) => ({ ...at(left, width, 0), header: true, ...changes });
const freeFormFindings = (probe, layouts = freeForm) => [{ page: layouts }, Object.fromEntries(layouts.map((side, i) => [`page-${i}`, [side]]))].map(templates => {
  const rows = pageRows(probe, templates);
  assert.equal(authoringParityPasses(rows), failing(rows).length === 0);
  return failing(rows).length > 0;
});

test('pages that share no text column expect only a usable new page', () => {
  assert.deepEqual(freeFormFindings(newPage(67, 1215.5)), [false, false], 'in one template or in one each');
  for (const [name, probe] of Object.entries({
    'narrower than a phone': newPage(529, 201),
    'narrower than every imported page': newPage(67, 400),
    'outside the page': newPage(700, 900),
    'edge to edge': newPage(0, 1440),
    'no header': newPage(67, 1215.5, { header: false }),
    'header not recorded': newPage(67, 1215.5, { header: undefined }),
    'a sidebar no page has': newPage(67, 1215.5, { sidebar: 1 }),
  })) assert.deepEqual(freeFormFindings(probe), [true, true], name);
  const caption = [...freeForm.slice(0, 3), { ...at(1179.9, 144, 0), header: true }];
  assert.deepEqual(freeFormFindings(newPage(529, 201), caption), [true, true], 'an imported caption does not lower the bar');
  assert.deepEqual(freeFormFindings(newPage(67, 1215.5, { header: false }), freeForm.map(side => ({ ...side, header: false }))), [false, false], 'a site without a header');
});

test('a new page still has to match a column two pages share, and a page or post that stands alone', () => {
  const shared = [...freeForm, { ...at(620, 755, 0), header: true }];
  assert.deepEqual(freeFormFindings(newPage(67, 1215.5), shared), [true, true]);
  assert.deepEqual(freeFormFindings(newPage(67, 1215.5), freeForm.slice(0, 1)), [true, true]);
  const posts = pageRows(newPage(67, 1215.5), { single: freeForm }).map(row => ({ ...row, cluster: 'post × t//single' }));
  assert.equal(failing(posts).length, 1);
});

test('the page header is recorded, as an element or as a menu of loose links', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    let html;
    await page.route('http://parity.test/**', route => route.fulfill({ contentType: 'text/html', body: `<!doctype html><body style="margin:0">${html}` }));
    const header = async body => { html = body; await page.goto('http://parity.test/about/'); return (await page.evaluate(authoringLandmarks, 'About')).header; };
    const menu = (style, ...paths) => `<main><div style="${style}">${paths.map(path => `<p><a style="display:contents" href="${path}">Link</a></p>`).join('')}</div><p>Text</p></main>`;
    assert.equal(await header('<header>Menu</header><main><p>Text</p></main>'), true);
    assert.equal(await header(menu('', '/', '/about/', '/contact/')), true);
    assert.equal(await header('<header style="display:none">Menu</header><main><article><header>Entry</header><p>Text</p></article></main>'), false);
    assert.equal(await header(menu('display:none', '/', '/contact/')), false, 'a hidden menu');
    assert.equal(await header(menu('margin-top:600px', '/', '/contact/')), false, 'links further down');
    assert.equal(await header(menu('', '/contact/', '/contact/#form', '/about/', 'http://other.test/')), false, 'links to one other page');
  } finally { await browser.close(); }
});

test('matching singleton templates can establish a shared authoring layout', () => {
  const probe = { ...at(320, 800), date: 1 };
  const directory = at(180, 1080);
  const rows = pageRows(probe, { 'single-post-muffins': [probe], 'single-post-scones': [probe], 'single-post-bakers': [directory] })
    .map(row => ({ ...row, cluster: row.cluster.replace('page × ', 'post × '), probe_template: 't//single' }));
  const [muffins, scones, bakers] = rows;
  assert.deepEqual(failing(rows), []);
  assert.equal(authoringParityPasses(rows), true);
  assert.deepEqual(failing([muffins, bakers]), ['/single-post-bakers-0/'], 'one matching post does not establish a shared layout');
  assert.deepEqual(failing([muffins, { ...scones, probe_template: 't//single-recipe' }, bakers]), ['/single-post-bakers-0/']);
  assert.deepEqual(failing([muffins, { ...scones, landmarks: { imported: directory, new_post: probe } }, bakers]), ['/single-post-bakers-0/'], 'an unsubstantiated pass cannot corroborate a layout');
  const otherLayout = { ...at(400, 640), date: 1 };
  const otherScones = { ...scones, landmarks: { imported: otherLayout, new_post: otherLayout } };
  assert.deepEqual(failing([muffins, otherScones, bakers]), ['/single-post-bakers-0/'], 'two distinct passing layouts do not establish a shared one');
});

test('a matching page in a mixed template can corroborate a layout in another template', () => {
  const probe = at(360, 720);
  const directory = at(120, 480);
  const rows = pageRows(probe, {
    'page-notes': [probe],
    'page-mixed': [directory, probe, at(240, 960)],
    'page-directory': [directory],
  });
  assert.equal(rows[1].majority, 1, 'no layout is shared within the mixed template');
  assert.deepEqual(failing([rows[0], rows[2]]), ['/page-directory-0/'], 'one matching page still proves no shared layout');
  assert.deepEqual(failing(rows), []);
  assert.equal(authoringParityPasses(rows), true);

  const posts = pageRows(probe, { 'page-most': Array(18).fill(directory), 'page-notes': [probe], 'page-mixed': [directory, probe, at(240, 960)] })
    .map(row => ({ ...row, cluster: row.cluster.replace('page ×', 'post ×') }));
  assert.deepEqual(failing(posts), ['/page-most-0/'], 'a stray match does not excuse a new post that differs from most posts');
});

test('an inline paragraph is not measured as the content column', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.setContent(`<body style="margin:0"><main>
      <div style="margin-left:140px;width:1160px"><p style="width:400px;margin-left:200px">A narrow block paragraph.</p></div>
      <div style="margin-left:340px;width:760px"><p style="display:inline">A single unwrapped line of inline text that runs wider than the block paragraph does.</p></div>
    </main></body>`);
    const { contentLeft, contentWidth, contentColumns } = await page.evaluate(authoringLandmarks, 'Page');
    assert.deepEqual([contentLeft, contentWidth, contentColumns], [340, 400, [[340, 400]]]);
  } finally { await browser.close(); }
});

test('a paragraph is measured where its text sits, inside its own padding', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const measure = async style => {
      await page.setContent(`<body style="margin:0"><main><p style="margin:0 auto;box-sizing:border-box;${style}">Body copy.</p></main></body>`);
      const { contentLeft, contentWidth, contentColumns } = await page.evaluate(authoringLandmarks, 'Page');
      return [contentLeft, contentWidth, contentColumns];
    };
    const inMargins = await measure('max-width:1160px');
    assert.deepEqual(inMargins, [140, 1160, [[140, 1160]]]);
    assert.deepEqual(await measure('max-width:1200px;padding:0 20px'), inMargins, 'gutters as padding place the text alike');
    assert.deepEqual(await measure('max-width:1200px'), [120, 1200, [[120, 1200]]], 'a wider text column still differs');
  } finally { await browser.close(); }
});

test('a page whose paragraphs hold only invisible characters sets no text column', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const measure = async text => {
      await page.setContent(`<body style="margin:0"><main><img alt="" width="400" height="300"><p style="margin:0 0 0 680px;width:55px">${text}</p></main></body>`);
      const { contentLeft, contentWidth, contentColumns } = await page.evaluate(authoringLandmarks, 'Page');
      return [contentLeft, contentWidth, contentColumns];
    };
    assert.deepEqual(await measure('Copy'), [680, 55, [[680, 55]]]);
    for (const blank of ['&nbsp;', '&#8203;', '&#xFEFF;', '&nbsp;&#8203;', '&#8288;']) {
      assert.deepEqual(await measure(blank), [null, null, undefined], blank);
    }
  } finally { await browser.close(); }
});

test('the probe compares with every sibling of the cluster, not the first listed', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    let recorded;
    const created = [];
    await page.route('http://parity.test/**', async route => {
      const request = route.request();
      if (request.method() === 'POST') {
        const { operation, evidence, sibling } = JSON.parse(request.postData());
        if (operation === 'record') recorded = evidence;
        if (operation === 'create') created.push(sibling.id);
        const values = {
          list: { posts: ['prices', 'team', 'contact'].map((slug, i) => ({ id: i + 1, type: 'page', url: `http://parity.test/${slug}`, title: slug })), terms: [] },
          create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' },
        };
        return route.fulfill({ json: values[operation] ?? true });
      }
      const path = new URL(request.url()).pathname;
      const column = path === '/prices' ? 'margin-left:340px;width:668px' : 'margin-left:140px;width:1160px';
      const template = path === '/probe' ? 'theme//authored-page' : 'theme//page';
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="${template}"><body style="margin:0"><main><p style="${column}">Body</p></main>` });
    });
    await page.goto('http://parity.test/endpoint');
    await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
    assert.deepEqual(created, [1], 'one probe per cluster');
    assert.equal(recorded.length, 1);
    assert.deepEqual([recorded[0].sibling, recorded[0].pass, recorded[0].matched, recorded[0].majority], ['http://parity.test/team', true, 2, 2]);
    assert.deepEqual(recorded[0].siblings.map(row => [row.sibling, row.pass]), [['http://parity.test/prices', false], ['http://parity.test/team', true], ['http://parity.test/contact', true]]);
    assert.equal(authoringParityPasses(recorded), true);
  } finally { await browser.close(); }
});

// A page's visible title is often worded differently from its stored one
// ("Contact me" on the page named "How to contact us?"). BE#8961.
test('a page that opens with a heading shows a title, whatever the heading says', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const title = async body => {
      await page.setContent(`<body style="margin:0"><header><h2>Site name</h2></header><main>${body}</main><footer><h2>Visit</h2></footer></body>`);
      const { title, openingHeading } = await page.evaluate(authoringLandmarks, 'Stored name');
      return [title, openingHeading];
    };
    const copy = '<p>Body copy.</p>';
    assert.deepEqual(await title(`<h1>Stored name</h1>${copy}<h2>Later</h2>`), [1, undefined], 'its stored title');
    assert.deepEqual(await title(`<nav><a href="http://site.test/">Home</a></nav><h2>Other words</h2>${copy}<h2>Later</h2>`), [1, true], 'other words');
    assert.deepEqual(await title(`<p style="position:absolute;left:-1440px"><a href="http://site.test/#c">Skip to content</a></p><h2>Other words</h2>${copy}`), [1, true], 'an off-screen skip link is not visible text');
    for (const blank of ['&nbsp;', '&#8203;', '&#xFEFF;', '&#8288;']) {
      assert.deepEqual(await title(`<p>${blank}</p><h2>Other words</h2>${copy}`), [1, true], `a blank line of ${blank} shows no text`);
    }
    assert.deepEqual(await title(`${copy}<div class="entry-content"><h1>Other words</h1></div>`), [1, undefined], 'a main heading in the page\'s own content needs not open it');
    assert.deepEqual(await title(copy), [0, undefined], 'no heading');
    assert.deepEqual(await title(`${copy}<h2>Other words</h2>`), [0, undefined], 'a heading below body text');
    assert.deepEqual(await title(`<h3>Card</h3>${copy}`), [0, undefined], 'a lower-level heading');
    assert.deepEqual(await title(`<h2 style="display:none">Hidden</h2>${copy}`), [0, undefined], 'a hidden heading');
    assert.deepEqual(await title(`<div style="display:flex"><div><h2>One</h2>${copy}</div><div><h2>Two</h2>${copy}</div></div>`), [0, undefined], 'the first of a row of cards');
    assert.deepEqual(await title(`<h2><a href="http://site.test/entry">Entry</a></h2>${copy}`), [0, undefined], 'a listed entry');
  } finally { await browser.close(); }
});

// Recorded at 1440: a page whose copy sits in one full column and two boxes,
// one page carrying only the full column, two carrying only a box.
test('a failing new page names what differs, not a sibling one of whose columns it matches', () => {
  const full = [267, 800];
  const boxed = [283, 406];
  const side = (...columns) => ({ landmarks: { ...none, title: 1, contentLeft: columns[0][0], contentWidth: columns[0][1], contentColumns: columns } });
  const result = compareAuthoringCluster([side(full, boxed, [751, 406]), side(full), side(boxed), side(boxed)], side(full).landmarks);
  assert.deepEqual(result, { index: 2, majority: 3, matched: 2, pass: false, differences: ['contentLeft', 'contentWidth'] });
});
