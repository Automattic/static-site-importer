// The probe writes a few words where an imported entry holds an article. In a
// wrapper that shrinks to fit, that alone changes the measured text column.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { authoringLandmarks, compareAuthoringLandmarks } from '../../../lib/authoring-parity.mjs';

const ARTICLE = '<p>Imported article text that is long enough to fill the line. '.concat('More of it. '.repeat(40), '</p>');
const SHORT = '<p>Probe body.</p>';
const entry = (text, { left = 200, width = 536, wrapper = 'float:left' } = {}) =>
  `<body style="margin:0"><main><div style="margin-left:${left}px;width:${width}px"><div style="${wrapper}">${text}</div></div></main></body>`;

test('a short text measures the column it sits in, not its own words', async () => {
  const browser = await chromium.launch();
  try {
    const tab = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    const measure = async html => {
      await tab.setContent(html);
      const before = await tab.evaluate(() => document.body.innerHTML);
      const landmarks = await tab.evaluate(authoringLandmarks, 'Entry');
      assert.equal(await tab.evaluate(() => document.body.innerHTML), before, 'the page is left as it was');
      return landmarks;
    };
    const imported = await measure(entry(ARTICLE));
    assert.deepEqual([imported.contentLeft, imported.contentWidth], [200, 536]);
    for (const wrapper of ['float:left', 'display:table', 'display:inline-block', 'width:fit-content', '']) {
      const authored = await measure(entry(SHORT, { wrapper }));
      assert.deepEqual(compareAuthoringLandmarks(imported, authored), { pass: true, differences: [] }, wrapper || 'block');
      assert.deepEqual(authored.contentColumns, [[200, 536]], wrapper || 'block');
    }
    // An imported page can be the short one.
    assert.equal(compareAuthoringLandmarks(await measure(entry(SHORT)), imported).pass, true);

    // An entry that really is laid out elsewhere still differs.
    const differences = async options => compareAuthoringLandmarks(imported, await measure(entry(SHORT, options))).differences;
    assert.deepEqual(await differences({ width: 400 }), ['contentWidth'], 'narrower');
    assert.deepEqual(await differences({ width: 800 }), ['contentWidth'], 'wider');
    assert.deepEqual(await differences({ left: 260 }), ['contentLeft'], 'moved');
    assert.deepEqual(await differences({ left: 0, width: 1440 }), ['contentLeft', 'contentWidth'], 'unframed');

    // Text that never wraps has no column to fill.
    const nowrap = await measure(entry(SHORT, { wrapper: 'float:left;white-space:nowrap' }));
    assert.ok(nowrap.contentWidth < 200);
  } finally { await browser.close(); }
});
