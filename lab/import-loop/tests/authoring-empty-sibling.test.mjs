// authoring_parity compares a new entry with imported ones. An imported entry
// that is empty at the source has no content column, so comparing columns with
// it proves nothing (loop signature 7715ef1103d5).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { authoringNotJudged, authoringParityExpression, authoringParityFindings, authoringParityPasses } from '../../../lib/authoring-parity.mjs';

const COLUMNS = ['contentLeft', 'contentWidth'];
const typed = html => `<!--ssi-authoring-post-content-->${html}<!--/ssi-authoring-post-content-->`;
const text = style => typed(`<p style="margin:0;${style}">Body copy.</p>`);
const framed = text('margin-left:200px;width:1040px'), bare = text('');
const empty = '', emptyBox = '<div class="entry-content" style="padding:32px 0"><div></div></div>';
const title = '<h1>Entry</h1>', date = '<time>1 May</time>';

test('a new entry is not compared with the column of an imported entry without content', async () => {
  // [imported entries, new entry, its template, differences, columns measured, reported sibling]
  const cases = {
    'padded text beside an empty entry': [[empty], framed, 'single', [], false, 0],
    'the box of an empty entry is no column': [[emptyBox], framed, 'single', [], false, 0],
    'text on both page edges beside an empty entry': [[empty], bare, 'single', ['textEdgeToEdge'], false, 0],
    'other landmarks still compared': [[title + date], title + framed, 'single', ['date'], false, 0],
    'a title added by the shared template': [[empty], title + framed, 'single', ['title'], false, 0],
    'a title added by a template of its own': [[empty], title + framed, 'authored-single', [], false, 0],
    'a title dropped by a template of its own': [[title], framed, 'authored-single', ['title'], false, 0],
    'a sibling with content is preferred': [[empty, empty, framed], framed, 'single', [], true, 2],
    'and still fails a different column': [[empty, empty, framed], bare, 'single', COLUMNS, true, 2],
    'text on both page edges as imported': [[empty, bare], bare, 'single', [], true, 1],
    'a new entry that shows no text beside one that does': [[framed], empty, 'single', COLUMNS, true, 0],
    'content without body text keeps its box': [[typed('<div class="entry-content" style="margin-left:200px;width:1040px"><h3>Part</h3></div>')], bare, 'single', COLUMNS, true, 0],
  };
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    for (const [name, [imported, authored, template, differences, measured, reported]] of Object.entries(cases)) {
      let recorded;
      await page.unrouteAll();
      await page.route('http://parity.test/**', route => {
        const request = route.request();
        if (request.method() === 'POST') {
          const { operation, evidence } = JSON.parse(request.postData());
          if (operation === 'record') recorded = evidence;
          const values = {
            list: { posts: imported.map((_, i) => ({ id: i + 1, type: 'post', url: `http://parity.test/${i}`, title: 'Entry' })), terms: [] },
            create: { url: 'http://parity.test/probe', title: 'Entry' },
          };
          return route.fulfill({ json: values[operation] ?? true });
        }
        const path = new URL(request.url()).pathname.slice(1);
        const [main, served] = path === 'probe' ? [authored, template] : [imported[path], 'single'];
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="theme//${served}"><body style="margin:0"><main>${main ?? ''}</main>` });
      });
      await page.goto('http://parity.test/endpoint');
      await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
      const [row] = recorded;
      assert.deepEqual([row.differences, row.sibling], [differences, `http://parity.test/${reported}`], name);
      assert.deepEqual(authoringParityFindings(recorded, 'http://parity.test').map(({ subject }) => subject), differences.length ? ['post'] : [], name);
      assert.equal(authoringParityPasses(recorded), !differences.length, `${name}: recorded evidence revalidates`);
      assert.deepEqual(authoringNotJudged(recorded, 'http://parity.test').map(({ route, landmarks }) => [route, landmarks]), measured ? [] : [[`/${reported}`, COLUMNS]], name);
    }
  } finally { await browser.close(); }
});

test('entries without content do not prove a shared layout that excuses another cluster', () => {
  const none = { title: 0, date: 0, author: 0, terms: 0, sidebar: 0, related: 0, comments: 0 };
  const at = (left, width) => ({ ...none, contentLeft: left, contentWidth: width });
  const row = (name, landmarks, pass, siblings) => ({ cluster: `post × t//${name}`, sibling: `http://site.test/${name}/`, sibling_template: `t//${name}`, probe_template: 't//single',
    landmarks: { imported: landmarks, new_post: at(200, 1040) }, ...(siblings ? { siblings } : {}), pass });
  const blank = at(null, null);
  const rows = [row('single-blank', blank, true, ['a', 'b'].map(sibling => ({ sibling, landmarks: blank }))), row('single-story', at(400, 640), false)];
  assert.deepEqual(authoringParityFindings(rows, 'http://site.test').map(({ route }) => route), ['/single-story/']);
});
