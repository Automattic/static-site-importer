// A page that lists posts as static cards shows their opening text in the
// card's column. That is not the column the page sets its own text in.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { authoringLandmarks, compareAuthoringCluster } from '../../../lib/authoring-parity.mjs';

const opening = 'The first post opens with a sentence that is long enough to wrap over a few lines in its narrow card. '.repeat(3).trim();
const own = 'This page says something of its own in a column that is wide enough to hold most of a sentence. '.repeat(4).trim();
const posts = [{ url: 'http://parity.test/post/one/', texts: [opening] }];
const at = (left, width, text) => `<p style="margin:0 0 0 ${left}px;width:${width}px">${text}</p>`;
const card = `<div><h2><a href="/post/one">One</a></h2><p style="margin-left:739px;width:300px">By Ann</p>${at(739, 414, `${opening.slice(0, 180)}…`)}</div>`;

test('the text of a listed post is not the column of the page that lists it', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const measure = async (html, listed = posts) => {
      await page.route('http://parity.test/**', route => route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta charset="utf-8"><body style="margin:0"><main><div class="entry-content">${html}</div></main>` }));
      await page.goto('http://parity.test/list/');
      return page.evaluate(`(${authoringLandmarks})('Page', ${JSON.stringify(listed)})`);
    };
    const columns = async (...args) => (await measure(...args)).contentColumns;

    assert.equal((await measure(card)).contentLeft, null, 'a page of cards has no column of its own');
    assert.deepEqual(await columns(card, []), [[739, 414]], 'text of no listed post still counts');
    assert.deepEqual(await columns(card.replace('/post/one', '/about')), [[739, 414]], 'a quote without a link to its post still counts');
    assert.deepEqual(await columns(at(418, 604, own) + card), [[418, 604]], 'the page keeps its own wider text');
    assert.deepEqual(await columns(at(100, 300, own) + card), [[100, 300]], 'and its own narrower text');

    const listing = await measure(card), text = await measure(at(100, 300, own) + card), fresh = await measure(at(418, 604, own));
    const compare = (...pages) => compareAuthoringCluster(pages.map(landmarks => ({ landmarks })), fresh).pass;
    assert.equal(compare(listing, listing), true, 'a new page is not held to a card');
    assert.equal(compare(listing, text), false, "a new page outside the page's own column still fails");
  } finally { await browser.close(); }
});

test('an archive that fills a row of cards has the column of an archive with one', async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const measure = async (entries, width = 380) => {
      await page.setContent(`<!doctype html><meta charset="utf-8"><body class="archive" style="margin:0"><main><div class="wp-block-query"><ul class="wp-block-post-template" style="display:contents">${`<li class="wp-block-post" style="display:contents"><article style="float:left;width:${width}px;margin-left:20px"><h3>Post</h3></article></li>`.repeat(entries)}</ul></div></main>`);
      return page.evaluate(`(${authoringLandmarks})('Term')`);
    };
    const row = await measure(3), one = await measure(1);
    assert.deepEqual([row.contentLeft, row.contentWidth], [20, 380]);
    assert.equal(compareAuthoringCluster([{ landmarks: row }], one, { presence: ['date'] }).pass, true);
    assert.equal(compareAuthoringCluster([{ landmarks: row }], await measure(1, 700), { presence: ['date'] }).pass, false, 'another card design still fails');
  } finally { await browser.close(); }
});
