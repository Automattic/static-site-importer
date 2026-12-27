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

// Recorded at 1440 (loop signature e28d1c2fcc9b): service pages set their own
// text in columns of their own, above one line repeated over a contact form.
test('the column of a section repeated on several pages is not their page layout', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const text = (left, width, words) => `<p style="margin:0 0 0 ${left}px;width:${width}px">${`${words} `.repeat(30)}</p>`;
    const pages = {
      ...Object.fromEntries([[300, 700], [100, 500], [600, 560]].map(([left, width], i) => [`/service-${i}`, text(left, width, `Service ${i}`) + text(271, 392, 'Write to us')])),
      '/privacy': text(270, 900, 'Privacy'), '/cookies': text(270, 900, 'Cookies'), '/probe': text(270, 900, 'New'), '/form': text(271, 392, 'Write to us'),
    };
    const run = async paths => {
      let recorded;
      await page.unrouteAll();
      await page.route('http://parity.test/**', route => {
        const request = route.request();
        if (request.method() === 'POST') {
          const { operation, evidence } = JSON.parse(request.postData());
          if (operation === 'record') recorded = evidence;
          const values = { list: { posts: paths.map((path, id) => ({ id, type: 'page', url: `http://parity.test${path}`, title: path })), terms: [] }, create: { url: 'http://parity.test/probe', title: 'Probe' } };
          return route.fulfill({ json: values[operation] ?? true });
        }
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="theme//page"><body style="margin:0"><main>${pages[new URL(request.url()).pathname] ?? ''}</main>` });
      });
      await page.goto('http://parity.test/endpoint');
      await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
      return recorded[0];
    };
    const services = ['/service-0', '/service-1', '/service-2'];
    const row = await run([...services, '/privacy', '/cookies']);
    assert.deepEqual([row.pass, row.matched, row.majority], [true, 2, 2]);
    assert.deepEqual(row.siblings[0].landmarks.contentColumns, [[300, 700]]);
    assert.ok(!JSON.stringify(row).includes('Write to us'), 'page text stays out of the evidence');
    assert.equal(authoringParityPasses([row]), true);
    assert.equal((await run(services)).pass, false, 'a new page that matches no page still fails');
    assert.deepEqual((await run(['/service-0', '/form'])).siblings[1].landmarks.contentColumns, [[271, 392]], 'a page with only the repeated section keeps its column');
  } finally { await browser.close(); }
});
