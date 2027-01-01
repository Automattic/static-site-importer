/**
 * Uses a built Playground test link the way a reviewer does, in a real browser:
 * pick a design, import it, look at every page, edit a heading and save it.
 * Each case gets a fresh WordPress.
 *
 *   npm run test:playground-test-link -- [--dir <built files>] [--port 9100]
 *     [--only <case>] [--hosted] [--screenshots <dir>]
 *
 * By default it starts a local Playground. With --hosted it opens
 * playground.wordpress.net instead and answers the requests for the built files
 * inside the test browser, so nothing has to be published first.
 */
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { chromium } from 'playwright';
import { blueprintAt, playgroundLink, startTestLink } from './build-playground-test-link.mjs';

const root = path.resolve(import.meta.dirname, '..');
const argument = (name, fallback) => {
  const index = process.argv.indexOf(name);
  return index < 0 ? fallback : process.argv[index + 1];
};
const directory = path.resolve(argument('--dir', path.join(root, 'build/playground-test-link')));
const port = Number(argument('--port', 9100));
const only = argument('--only');
const hosted = process.argv.includes('--hosted');
const screenshots = argument('--screenshots');
const work = await mkdtemp(path.join(tmpdir(), 'ssi-test-link-check-'));

const CASES = [
  { name: 'kept-one-page-form', mode: 'original_html', sample: 'chatgpt-08', pages: 1, form: true },
  { name: 'kept-nine-pages', mode: 'original_html', sample: 'claude-26', pages: 9 },
  { name: 'kept-movement', mode: 'original_html', sample: 'chatgpt-10', pages: 1 },
  { name: 'kept-articles', mode: 'original_html', sample: 'chatgpt-50', pages: 3, posts: 6 },
  { name: 'kept-uploaded-zip', mode: 'original_html', upload: 'claude-26', pages: 9 },
  { name: 'normal-one-page-form', mode: 'blocks', sample: 'chatgpt-08', pages: 1 },
];

/** A sample as a file on disk, to upload the way a tester uploads their own. */
function sampleZip(id) {
  execFileSync('unzip', ['-q', '-o', '-j', path.join(directory, 'static-site-importer-playground-demo.zip'), `*/samples/${id}.zip`, '-d', work]);
  return path.join(work, `${id}.zip`);
}

async function openHosted(page) {
  const base = 'https://ssi-review.invalid';
  const blueprint = await blueprintAt(directory, base);
  await page.context().route(`${base}/**`, async (route) => {
    const name = path.basename(new URL(route.request().url()).pathname);
    await route.fulfill({ body: name === 'blueprint.json' ? blueprint : await readFile(path.join(directory, name)), headers: { 'access-control-allow-origin': '*' } });
  });
  // Seamless leaves out Playground's own toolbar, so the site has the full width.
  await page.goto(`${playgroundLink(`${base}/blueprint.json`)}&mode=seamless`, { waitUntil: 'domcontentloaded' });
  const end = Date.now() + 240_000;
  while (Date.now() < end) {
    const frame = page.frames().find((candidate) => candidate.url().includes('/import/'));
    if (frame) return frame;
    await page.waitForTimeout(500);
  }
  throw new Error(`Playground did not open the importer: ${page.frames().map((frame) => frame.url()).join(' ')}`);
}

/** Every block of the open editor that WordPress would call invalid. */
const invalidBlocks = (frame) => frame.evaluate(() => {
  const { select } = window.wp.data;
  const all = (blocks) => blocks.flatMap((block) => [block, ...all(block.innerBlocks)]);
  const blocks = all(select('core/block-editor').getBlocks());
  return { count: blocks.length, invalid: blocks.filter((block) => block.isValid === false || block.name === 'core/missing').map((block) => block.attributes.originalName ?? block.name) };
});

/** Open an address in the site's frame and return its HTTP status. */
async function visit(frame, page, url) {
  if (frame === page.mainFrame()) return (await page.goto(url)).status();
  // Playwright loses a nested frame that changes process during its own goto, so the frame goes there by itself.
  const answer = page.waitForResponse((response) => response.url() === url && response.request().isNavigationRequest(), { timeout: 60_000 });
  const loaded = page.waitForEvent('framenavigated', { predicate: (candidate) => candidate === frame, timeout: 60_000 });
  await frame.evaluate((address) => void setTimeout(() => window.location.assign(address)), url);
  const [response] = await Promise.all([answer, loaded]);
  await frame.waitForLoadState('load');
  return response.status();
}

async function editHeading(frame, page) {
  await frame.locator('[data-static-site-importer-edit-home]').click();
  await frame.waitForURL(/post\.php\?post=\d+/, { timeout: 120_000 });
  await frame.waitForFunction(() => window.wp?.data?.select('core/block-editor')?.getBlocks().length > 0, null, { timeout: 120_000 });
  const blocks = await invalidBlocks(frame);
  assert.ok(blocks.count > 0);
  assert.deepEqual(blocks.invalid, [], 'The editor must open without invalid blocks');
  await frame.evaluate(() => window.wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false));

  const canvas = frame.frameLocator('iframe[name="editor-canvas"]');
  // A kept heading is the design's own element with a text block in it; a converted one is a block itself.
  const heading = canvas.locator('[data-block][contenteditable="true"]:is(h1, h2, h1 *, h2 *)').first();
  await heading.waitFor({ state: 'visible', timeout: 120_000 });
  if (screenshots) await page.screenshot({ path: path.join(screenshots, `${current}-editor.png`) });
  await heading.click();
  await page.keyboard.press('End');
  await page.keyboard.type('!!');
  const save = frame.getByRole('button', { name: 'Save', exact: true });
  await save.click();
  await frame.waitForFunction(() => {
    const editor = window.wp.data.select('core/editor');
    return !editor.isSavingPost() && !editor.isEditedPostDirty() && editor.didPostSaveRequestSucceed();
  }, null, { timeout: 60_000 });
  return blocks.count;
}

async function sendForm(frame) {
  for (const [name, value] of Object.entries({ customer: 'Test Person', email: 'test@example.com', area: 'Here', size: '3 rooms' })) await frame.fill(`[name=${name}]`, value);
  await frame.selectOption('[name=frequency]', 'Weekly');
  await frame.click('#request button[type=submit]');
  await frame.getByRole('button', { name: 'Send message' }).click();
  await frame.getByText('Thank you. Your message was sent.').waitFor({ timeout: 120_000 });
}

let current = '';

async function check(browser, test) {
  current = test.name;
  const context = await browser.newContext({ viewport: { width: 1300, height: 900 } });
  const page = await context.newPage();
  const errors = [];
  let watching = false;
  page.on('crash', () => errors.push('the browser tab crashed'));
  page.on('pageerror', (error) => watching && errors.push(`script error: ${error.message}`));
  page.on('console', (message) => watching && message.type() === 'error' && errors.push(`console: ${message.text()} ${message.location().url}`));
  const local = hosted ? null : await startTestLink(directory, port);
  const shoot = async (name) => screenshots && page.screenshot({ path: path.join(screenshots, `${test.name}-${name}.png`), fullPage: !hosted });
  try {
    let frame = page.mainFrame();
    if (hosted) frame = await openHosted(page);
    else await page.goto(`http://127.0.0.1:${port}/import/?conversion=original_html`);
    await frame.locator('.ssi-importer').waitFor({ timeout: 120_000 });
    assert.equal(await frame.locator('[name=ssi_conversion]:checked').inputValue(), 'original_html', 'The link must open with the mode under test chosen');
    assert.equal(await frame.locator('[data-static-site-importer-sample]').count(), 4);
    await shoot('form');

    await frame.locator(`[name=ssi_conversion][value=${test.mode}]`).check();
    if (test.sample) await frame.locator(`[name=ssi_sample][value=${test.sample}]`).check();
    else await frame.locator('[data-static-site-importer-source-files]').setInputFiles(sampleZip(test.upload));
    const started = Date.now();
    await frame.locator('[data-static-site-importer-submit]').click();
    await frame.locator('[data-static-site-importer-submit]:enabled').waitFor({ timeout: 400_000 });
    const report = JSON.parse(await frame.locator('[data-static-site-importer-report]').inputValue());
    assert.equal(report.success, true, JSON.stringify(report.error ?? report));
    const posts = test.posts ?? 0;
    assert.equal(report.result.page_count, test.pages + posts);
    const seconds = Math.round((Date.now() - started) / 1000);
    const notes = await frame.locator('[data-static-site-importer-notes] li').allInnerTexts();
    await shoot('result');

    const importer = frame.url();
    const home = new URL(await frame.locator('[data-static-site-importer-view-site]').getAttribute('href'), importer).href;
    const blocks = await editHeading(frame, page);

    await visit(frame, page, importer);
    watching = true;
    await frame.locator('[data-static-site-importer-view-site]').waitFor({ state: 'attached' });
    errors.length = 0; // The design's scripts also run on the importer page, where the design is not.
    await visit(frame, page, home);
    assert.match(await frame.locator('h1, h2').allInnerTexts().then((texts) => texts.join(' ')), /!!/, 'The edited heading must be on the site');
    for (const width of [1300, 390]) {
      await page.setViewportSize({ width, height: 900 });
      await visit(frame, page, home);
      await frame.evaluate(async () => {
        for (let top = 0; top < document.body.scrollHeight; top += 600) {
          window.scrollTo(0, top);
          await new Promise((done) => setTimeout(done, 60));
        }
        window.scrollTo(0, 0);
      });
      await page.waitForTimeout(700);
      const seen = await frame.evaluate(() => ({
        broken: [...document.images].filter((image) => image.getAttribute('src') && image.complete && !image.naturalWidth).map((image) => image.src),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      }));
      assert.deepEqual(seen.broken, [], `Images must load at ${width}`);
      assert.ok(seen.overflow <= 0, `The page is ${seen.overflow}px too wide at ${width}`);
      await shoot(width);
    }
    await page.setViewportSize({ width: 1300, height: 900 });

    const links = await frame.evaluate(async (base) => {
      const list = async (type) => (await fetch(`${base}wp-json/wp/v2/${type}?per_page=100&_fields=link,slug`)).json();
      const own = (items) => items.filter((item) => item.slug !== 'import').map((item) => item.link);
      return { pages: own(await list('pages')), posts: own(await list('posts')) };
    }, home);
    assert.equal(links.pages.length, test.pages, `WordPress must have exactly the pages of the design: ${links.pages.join(' ')}`);
    assert.equal(links.posts.length, posts, `WordPress must have exactly the articles of the design as posts: ${links.posts.join(' ')}`);
    for (const link of [...links.pages, ...links.posts]) {
      assert.equal(await visit(frame, page, link), 200, link);
      await frame.locator('h1').first().waitFor({ timeout: 10_000 });
    }
    if (test.form) {
      await visit(frame, page, home);
      await sendForm(frame);
    }
    assert.deepEqual(errors, [], 'The site must run without errors');
    return { case: test.name, result: 'passed', seconds, pages: links.pages.length, posts, blocks, notes, form: test.form ? 'sent' : undefined };
  } catch (error) {
    await shoot('failure').catch(() => {});
    return { case: test.name, result: 'FAILED', error: error.message, errors };
  } finally {
    await context.close();
    if (local) await local.stop();
  }
}

if (screenshots) await mkdir(screenshots, { recursive: true });
const browser = await chromium.launch();
try {
  for (const test of CASES.filter((candidate) => !only || candidate.name === only)) {
    const outcome = await check(browser, test);
    console.log(JSON.stringify(outcome, null, 2));
    if (outcome.result !== 'passed') process.exitCode = 1;
  }
} finally {
  await browser.close();
  await rm(work, { recursive: true, force: true });
}
