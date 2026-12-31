// theme_style_ownership counts colours WordPress can edit as owned.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { styleOwnership } from '../theme.mjs';

const measure = async (body) => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    await page.setContent(`<style>
      body { font-family: monospace; color: rgb(225, 210, 195) }
      .has-accent-color { color: rgb(17, 10, 23) }
      mark mark, .rich a { color: inherit }
      .own a { color: rgb(200, 0, 0) }
    </style><div class="wp-site-blocks">${body}</div>`);
    return await page.evaluate(styleOwnership);
  } finally {
    await browser.close();
  }
};

test('a link that shows the colour of the highlight around it is owned', async () => {
  const result = await measure('<div class="rich"><p>Read <mark class="has-inline-color has-accent-color"><mark style="background:0 0"><a href="#">the menu</a></mark></mark></p></div>');
  assert.equal(result.unowned, 0, JSON.stringify(result));
});

test('a link whose colour only imported CSS states stays unowned, in a highlight or not', async () => {
  const highlighted = await measure('<div class="own"><p>Read <mark class="has-inline-color has-accent-color"><a href="#">the menu</a></mark></p></div>');
  assert.deepEqual(highlighted.by_kind, { 'link.color': 1 });
  const plain = await measure('<div class="own"><p>Read <a href="#">the menu</a></p></div>');
  assert.deepEqual(plain.by_kind, { 'link.color': 1 });
  const unformatted = await measure('<div class="own"><p>Read <mark class="accent"><a href="#">the menu</a></mark></p></div>');
  assert.deepEqual(unformatted.by_kind, { 'link.color': 1 });
});
