import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { wordpressRunner } from '../wordpress.mjs';

// The editor, authoring-parity and owner-metadata checks parse WP-CLI's stdout
// as JSON. A WP-CLI given as `php <wp-cli.phar>` (--wp-cli), on WP-CLI 2.12
// on PHP 8.5 displays a deprecation notice; when PHP displays errors on stdout,
// every one of those checks reports a false blocker ("Unexpected token 'D'").
test('wordpressRunner keeps PHP notices out of a php WP-CLI command\'s stdout', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'wordpress-runner-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  // A host php.ini that displays every error, as a development PHP does.
  fs.writeFileSync(path.join(root, 'php.ini'), 'display_errors=1\nerror_reporting=-1\nlog_errors=0\nhtml_errors=0\n');
  const phar = path.join(root, 'wp-cli.php');
  fs.writeFileSync(phar, '<?php trigger_error( "fixture deprecation", E_USER_DEPRECATED ); echo json_encode( array_slice( $argv, 1 ) );');
  const previous = process.env.PHPRC;
  process.env.PHPRC = root;
  t.after(() => { if (previous === undefined) delete process.env.PHPRC; else process.env.PHPRC = previous; });

  const wp = wordpressRunner('/srv/site', `php ${phar}`);
  assert.deepEqual(JSON.parse(wp('post', 'list', '--format=json')), ['--path=/srv/site', 'post', 'list', '--format=json']);
});

// The authoring-parity collector the loop runs against the import
// (authoring-parity.mjs). An imported page's body text can sit in text boxes
// that each carry their own width (sdnunca-s10-p1's accessibility statement:
// 828, 777, 768, 683 and 616px boxes on one left edge). The widest box is one
// box, not the page's column: a new page whose 769px column is one the
// imported body text fills matches it.
// Collects authoring parity for one imported page (its <main> markup, under
// the title the page lists) against a new page with a 769px column at 56px.
async function collectParity(importedMain, importedTitle = 'Statement') {
  const { chromium } = await import('playwright');
  const { authoringParityExpression } = await import('../../../lib/authoring-parity.mjs');
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    let recorded;
    await page.route('http://parity.test/**', async (route) => {
      const request = route.request();
      if (request.method() === 'POST') {
        const { operation, evidence } = JSON.parse(request.postData());
        if (operation === 'record') recorded = evidence;
        const values = {
          list: { posts: [{ id: 2, type: 'page', url: 'http://parity.test/statement', title: importedTitle }], terms: [] },
          create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' },
        };
        return route.fulfill({ json: values[operation] ?? true });
      }
      const probe = request.url().endsWith('/probe');
      const [template, main] = probe
        ? ['theme//authored-page', '<h1 style="margin-left:56px">Authoring parity probe</h1><p style="margin:0 0 16px 56px;width:769px">Probe body.</p>']
        : ['theme//page-statement', importedMain];
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="${template}"><body style="margin:0"><main>${main}</main>` });
    });
    await page.goto('http://parity.test/endpoint');
    await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
    return recorded;
  } finally { await browser.close(); }
}

test('authoring parity matches a new page against any column the imported body text fills', async () => {
  const { authoringParityPasses } = await import('../../../lib/authoring-parity.mjs');
  const text = 'Body text that wraps across several lines of its column. '.repeat(30);
  const box = (width, body = text) => `<p style="margin:0 0 16px 56px;width:${width}px">${body}</p>`;
  const collect = (body) => collectParity(`<h1 style="margin-left:56px">Statement</h1>${body}`);

  const boxes = await collect([828, 777, 768, 683, 616].map((width) => box(width)).join(''));
  assert.equal(boxes[0].landmarks.imported.contentWidth, 828);
  assert.deepEqual(boxes[0].differences, []);
  assert.equal(boxes[0].pass, true);
  assert.equal(authoringParityPasses(boxes), true);

  // The column a new page renders still has to be one the body text fills.
  const wider = await collect([828, 828].map((width) => box(width)).join('') + box(769, 'One line.'));
  assert.deepEqual(wider[0].differences, ['contentWidth']);
  assert.equal(authoringParityPasses(wider), false);
});

// sdnunca-s14-p12's About page sets its heading (22.5 to 601px) beside its
// body text (705px, 712px wide), both hidden by an entrance animation that
// plays at a different time on each load; a short contact line under the
// heading is already shown. Read from the shown paragraphs only, the column
// was the contact line's on one load and the body text's on another. The
// heading and column are the author's split layout, not the template's, so
// they are not compared with a new page's, however far the animation got.
test('authoring parity does not compare a heading set beside the body text with a new page', async () => {
  const { authoringParityPasses } = await import('../../../lib/authoring-parity.mjs');
  const text = 'Body text that wraps across several lines of its column. '.repeat(12);
  const hidden = 'visibility:hidden';
  const page = `<div style="position:relative;height:1200px">
    <h1 style="position:absolute;left:22px;top:74px;width:579px;margin:0;${hidden}">About Elijah Louis</h1>
    <p style="position:absolute;left:705px;top:74px;width:712px;margin:0;${hidden}">${text}</p>
    <p style="position:absolute;left:705px;top:200px;width:712px;margin:0;${hidden}">${text}</p>
    <p style="position:absolute;left:550px;top:600px;width:341px;margin:0">Contact me at hello@example.test</p>
  </div>`;
  const evidence = await collectParity(page, 'About');
  assert.equal(evidence[0].landmarks.imported.headingBeside, true);
  assert.deepEqual(evidence[0].differences, []);
  assert.equal(evidence[0].pass, true);
  assert.equal(authoringParityPasses(evidence), true);
});
