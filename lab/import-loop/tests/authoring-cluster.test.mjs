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
  const posts = [post([body, cards[1]]), post([body, ...cards]), post([body, ...cards]), post(cards)];
  assert.deepEqual(compareAuthoringCluster(posts, post([body]).landmarks), { index: 0, majority: 3, matched: 3, pass: true, differences: [] });
  assert.equal(compareAuthoringCluster(posts, { ...post([body]).landmarks, title: 0 }).pass, false, 'a missing title fails');
  assert.equal(compareAuthoringCluster(posts, post([[0, 1440]]).landmarks).pass, false, 'a full-width post fails');
  const more = [...posts, post([body])];
  assert.equal(compareAuthoringCluster(more, post([cards[0]]).landmarks).pass, false, 'a post in the width of a card fails');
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
