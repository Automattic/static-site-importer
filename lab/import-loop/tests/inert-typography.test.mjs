import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { parityCellReports } from '../checks.mjs';
import { remeasureInertTypography } from '../inert-typography.mjs';
import { launchChromium } from '../playwright.mjs';
import { UPLOAD_FILES, UPLOAD_MARKER } from '../upload.mjs';

test('inert typography uses visible text, without pairing it with hidden controls of the same name', async (t) => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-typography-'));
  t.after(() => fs.rmSync(capture, { recursive: true, force: true }));
  fs.writeFileSync(path.join(capture, UPLOAD_MARKER), 'example');
  const upload = path.join(capture, UPLOAD_FILES);
  fs.mkdirSync(upload);
  const markup = `<!doctype html><style>
    h2 { font: 700 24px/30px monospace; }
    button { font: 400 12px/16px sans-serif; }
  </style>
  <div hidden><button>Map</button></div>
  <h2>Map</h2>
  <script>document.querySelector('[hidden]').hidden = false;</script>`;
  fs.writeFileSync(path.join(upload, 'catalog.html'), markup);
  const route = '/catalog.html', width = 768;
  const reference = { entries: [{ route, viewport: width, viewportHeight: 900, profile: 'desktop', state: 'baseline' }] };
  const failure = 'typography differs for 1 matched text run(s): "Map" size 24px !== 12px';
  const other = 'text 3 chars !== source 6';
  // Measure advances in the local browser rather than assuming a generic
  // font resolves to the same installed font on every CI host.
  const browser = await launchChromium();
  let title, control;
  try {
    const page = await browser.newPage();
    await page.setContent(markup);
    [title, control] = await page.evaluate(() => ['h2', 'button'].map(selector => {
      const element = document.querySelector(selector), css = getComputedStyle(element);
      const range = document.createRange();
      range.selectNodeContents(element);
      return { key: element.textContent, fontFamily: css.fontFamily, fontWeight: css.fontWeight,
        fontSize: parseFloat(css.fontSize), lineHeight: parseFloat(css.lineHeight), letterSpacing: 0,
        advance: Math.round(range.getBoundingClientRect().width) };
    }));
  } finally { await browser.close(); }
  const score = (copy, mismatch) => ({ profile: 'desktop', state: 'baseline', pass: false, failures: [mismatch, other], source: { typography: [control, title] }, liberated: { typography: [copy] } });
  const good = score(title, failure);
  const regression = 'typography differs for 1 matched text run(s): "Map" size 20px !== 12px';
  const changed = score({ ...title, fontSize: 20 }, regression);
  const cells = [good, changed].map(s => ({ route, width, verified: true, scores: [s] }));
  await remeasureInertTypography(cells, { capture, reference, scriptPolicy: 'isolated_preview' });
  assert.deepEqual(cells[0].scores[0].failures, [failure, other]);
  await remeasureInertTypography(cells, { capture, reference, scriptPolicy: 'inert' });
  assert.deepEqual(parityCellReports(cells[0]).flatMap(r => r.evidence.failures), [other]);
  assert.deepEqual(parityCellReports(cells[1]).flatMap(r => r.evidence.failures), [regression, other]);
});
