import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync, spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { chromium } from 'playwright';
import { ARCHIVE_ITEM_LANDMARKS, DATA_DEPENDENT_LANDMARKS, collectAuthoringParity, authoringParityExpression, authoringParityPasses, compareAuthoringLandmarks } from '../lib/authoring-parity.mjs';

test('shared browser probe measures authored pages and cleans up on success and navigation failure', async () => {
  const browser = await chromium.launch();
  try {
    for (const mode of ['pass', 'related-count', 'different', 'missing-template', 'record-failure']) {
      const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
      let cleanupCount = 0;
      let recorded;
      let recordCount = 0;
      await page.route('http://parity.test/**', async route => {
        const request = route.request();
        if (request.method() === 'POST') {
          const { operation, evidence } = JSON.parse(request.postData());
          if (operation === 'record') {
            recordCount++;
            if (mode === 'record-failure') return route.fulfill({ status: 500, json: { error: 'Storage failed' } });
            recorded = evidence;
            return route.fulfill({ json: true });
          }
          if (operation === 'clean') cleanupCount++;
          const values = {
            list: { posts: [{ id: 1, type: 'page', url: 'http://parity.test/imported', title: 'Imported' }], terms: [] },
            create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' },
            clean: true,
          };
          return route.fulfill({ json: values[operation] });
        }
        const probe = request.url().endsWith('/probe');
        const title = probe ? 'Authoring parity probe' : 'Imported';
        const template = probe && mode === 'missing-template' ? '' : '<meta name="ssi-authoring-template" content="page">';
        const sidebar = probe && mode === 'different' ? '<aside>Unexpected sidebar</aside>' : '';
        // A related query lists however many entries it finds; each card's date is one landmark.
        const related = mode === 'related-count' ? `<div class="wp-block-query">${'<p><time>Nov 1, 2023</time></p>'.repeat(probe ? 5 : 1)}</div>` : '';
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html>${template}<main><h1>${title}</h1><time>Nov 2, 2023</time><div class="entry-content">Body</div>${sidebar}${related}</main>` });
      });
      try {
        await page.goto('http://parity.test/endpoint');
        if (mode === 'missing-template') {
          await assert.rejects(page.evaluate(authoringParityExpression('http://parity.test/endpoint')), /No served template/);
        } else if (mode === 'record-failure') {
          await assert.rejects(page.evaluate(authoringParityExpression('http://parity.test/endpoint')), /endpoint failed: 500/);
        } else {
          assert.equal(await page.evaluate(authoringParityExpression('http://parity.test/endpoint')), undefined);
          assert.equal(authoringParityPasses(recorded), mode !== 'different');
          assert.equal(recorded[0].pass, mode !== 'different');
        }
        assert.equal(recordCount, mode === 'missing-template' ? 0 : 1);
        assert.equal(cleanupCount, 2);
      } finally { await page.close(); }
    }
  } finally { await browser.close(); }
});

test('local collector reads evidence from cleanup stdout and still cleans up after browser failure', async () => {
  for (const fail of [false, true]) {
    const evidence = [{ cluster: 'test', pass: true }];
    const calls = [];
    let closed = false;
    const wp = (command, code) => {
      assert.equal(command, 'eval');
      calls.push(code);
      return JSON.stringify(calls.length === 1 ? { url: 'http://parity.test/endpoint' } : { fixture_id: null, authoring_parity_evidence: fail ? null : evidence });
    };
    const browser = { newPage: async () => ({
      goto: async () => {},
      evaluate: async expression => {
        assert.match(expression, /rpc\('record'/);
        if (fail) throw new Error('Collection failed');
      },
      close: async () => { closed = true; },
    }) };
    if (fail) await assert.rejects(collectAuthoringParity({ wp, browser }), /Collection failed/);
    else assert.deepEqual(await collectAuthoringParity({ wp, browser }), evidence);
    assert.equal(closed, true);
    assert.equal(calls.length, 2);
    assert.ok(calls[1].startsWith('echo wp_json_encode('));
  }
});

const landmarks = { title: 1, date: 1, author: 1, terms: 2, sidebar: 2, related: 2, comments: 1, contentLeft: 180, contentWidth: 760 };
for (const [name, changes, missing, presence = [], base = {}] of [
  ['matching landmarks', {}, []],
  ['missing title', { title: 0 }, ['title']],
  ['missing sidebar', { sidebar: 1 }, ['sidebar']],
  ['missing related query', { related: 1 }, ['related']],
  ['within tolerance', { contentLeft: 184, contentWidth: 756 }, []],
  ['outside tolerance', { contentWidth: 765 }, ['contentWidth']],
  ['missing column', { contentLeft: null, contentWidth: null }, ['contentLeft', 'contentWidth']],
  ['no column on either', { contentLeft: null, contentWidth: null }, [], [], { contentLeft: null, contentWidth: null }],
  ['archive with fewer items', { date: 1, author: 1, terms: 1 }, [], ARCHIVE_ITEM_LANDMARKS],
  ['archive without dates', { date: 0 }, ['date'], ARCHIVE_ITEM_LANDMARKS],
]) {
  test(`authoring parity: ${name}`, () => {
    assert.deepEqual(compareAuthoringLandmarks({ ...landmarks, date: 9, ...base }, { ...landmarks, date: 9, ...changes }, { presence }), { pass: !missing.length, differences: missing, ...(base.contentLeft === null ? { not_measured: ['contentLeft', 'contentWidth'] } : {}) });
  });
}

test('authoring parity: a data-dependent landmark is ignored only where named', () => {
  assert.deepEqual(compareAuthoringLandmarks({ ...landmarks, comments: 1 }, { ...landmarks, comments: 0 }, { ignore: DATA_DEPENDENT_LANDMARKS.product }), { pass: true, differences: [] });
  assert.deepEqual(compareAuthoringLandmarks({ ...landmarks, comments: 1, sidebar: 1 }, { ...landmarks, comments: 0 }, { ignore: DATA_DEPENDENT_LANDMARKS.product }), { pass: false, differences: ['sidebar'] });
});

test('authoring parity evidence: not-applicable rows carry a reason and never stand in for a measurement', () => {
  const row = (cluster, imported, newPost) => ({ cluster, sibling: 'http://shop.test/x', sibling_template: 't//x', probe_template: 't//x', landmarks: { imported, new_post: newPost }, ...compareAuthoringLandmarks(imported, newPost, { ignore: DATA_DEPENDENT_LANDMARKS[cluster.split(' × ')[0]] || [] }) });
  const cart = { cluster: 'page × t//page-cart', sibling: 'http://shop.test/cart/', sibling_template: 't//page-cart', status: 'not_applicable', reason: { woocommerce_page: 'cart' } };
  const page = row('page × t//page', landmarks, landmarks);
  const reviews = { ...landmarks, comments: 0 };
  for (const [name, evidence, passes] of [
    ['a compared cluster beside a WooCommerce page', [cart, page], true],
    ['only WooCommerce pages', [cart], false],
    ['a not-applicable row without a reason', [{ ...cart, reason: undefined }, page], false],
    ['a product whose reviews the probe lacks', [page, row('product × t//single-product', landmarks, reviews)], true],
    ['a page whose comments the probe lacks', [row('page × t//page', landmarks, reviews)], false],
    ['a forged pass on a product with a real difference', [{ ...row('product × t//single-product', landmarks, { ...reviews, sidebar: 0 }), pass: true }], false],
  ]) assert.equal(authoringParityPasses(evidence), passes, name);
});

test('WooCommerce-assigned pages are recorded as not applicable and products ignore review state', async () => {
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
          list: { posts: [
            { id: 1, type: 'page', url: 'http://parity.test/shop/', title: 'Shop', woocommerce_page: 'shop' },
            { id: 2, type: 'page', url: 'http://parity.test/cart/', title: 'Cart', woocommerce_page: 'cart' },
            { id: 3, type: 'page', url: 'http://parity.test/my-account/', title: 'My account', woocommerce_page: 'myaccount' },
            { id: 4, type: 'page', url: 'http://parity.test/about/', title: 'About' },
            { id: 5, type: 'product', url: 'http://parity.test/product/aretes/', title: 'Aretes' },
          ], terms: [] },
          create: { url: `http://parity.test/probe-${sibling?.type}`, title: 'Authoring parity probe' },
        };
        return route.fulfill({ json: values[operation] ?? true });
      }
      const path = new URL(request.url()).pathname;
      // The shop and cart render their Woo templates and the imported product
      // has a reviews section; the probes are ordinary pages and a product
      // with no reviews.
      const served = {
        '/shop/': ['Shop', 'theme//archive-product', '<p style="width:1200px">Products</p>'],
        '/cart/': ['Cart', 'theme//page-cart', '<div class="wp-block-woocommerce-cart">Cart</div>'],
        '/my-account/': ['My account', 'theme//page', '<p style="width:576px">Body</p>'],
        '/about/': ['About', 'theme//page', '<p style="width:576px">Body</p>'],
        '/probe-page': ['Authoring parity probe', 'theme//page', '<p style="width:576px">Body</p>'],
        '/product/aretes/': ['Aretes', 'theme//single-product', '<p style="width:576px">Body</p><div id="comments">Reviews</div>'],
        '/probe-product': ['Authoring parity probe', 'theme//single-product', '<p style="width:576px">Body</p>'],
      }[path];
      if (!served) return route.fulfill({ status: 404, body: '' });
      const [title, template, body] = served;
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="${template}"><body style="margin:0"><main><h1>${title}</h1>${body}</main>` });
    });
    await page.goto('http://parity.test/endpoint');
    await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
    assert.deepEqual(created, [4, 5], 'only the ordinary page and the product are probed');
    assert.deepEqual(recorded.map(row => [row.cluster, row.status ?? null, row.reason ?? null, row.pass ?? null]), [
      ['page × theme//archive-product', 'not_applicable', { woocommerce_page: 'shop' }, null],
      ['page × theme//page-cart', 'not_applicable', { woocommerce_page: 'cart' }, null],
      ['page × theme//page', 'not_applicable', { woocommerce_page: 'myaccount' }, null],
      ['page × theme//page', null, null, true],
      ['product × theme//single-product', null, null, true],
    ]);
    assert.equal(recorded[4].landmarks.imported.comments, 1);
    assert.equal(recorded[4].landmarks.new_post.comments, 0);
    assert.deepEqual(recorded[4].data_dependent, ['comments']);
    assert.equal(authoringParityPasses(recorded), true);
    await page.close();
  } finally { await browser.close(); }
});

test('the runtime returns JSON with evidence of a warning emitted during WordPress bootstrap', () => {
  const dir = mkdtempSync(join(tmpdir(), 'ssi-authoring-warning-'));
  try {
    writeFileSync(join(dir, 'endpoint.php'), readFileSync(new URL('../lib/authoring-parity-runtime.php', import.meta.url), 'utf8'));
    writeFileSync(join(dir, 'wp-load.php'), `<?php
trigger_error( 'Authoring probe bootstrap warning', E_USER_WARNING );
function sanitize_text_field( $v ) { return $v; }
function wp_unslash( $v ) { return $v; }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
`);
    const stdout = execFileSync('php', ['-d', 'display_errors=1', '-d', 'html_errors=1', '-d', 'log_errors=0', '-r', `
$_GET['token'] = 'SSI_AUTHORING_TOKEN';
$_SERVER['REQUEST_METHOD'] = 'POST';
require 'endpoint.php';
`], { cwd: dir, encoding: 'utf8' });
    const response = JSON.parse(stdout);
    assert.equal(response.result, true);
    assert.match(response.warning, /Authoring probe bootstrap warning/);
  } finally { rmSync(dir, { recursive: true, force: true }); }
});

test('the runtime marks the pages WooCommerce assigns by ID and the static front page', async () => {
  const token = 'c'.repeat(32);
  const dir = mkdtempSync(join(tmpdir(), 'ssi-authoring-'));
  writeFileSync(join(dir, 'endpoint.php'), readFileSync(new URL('../lib/authoring-parity-runtime.php', import.meta.url), 'utf8').replaceAll('SSI_AUTHORING_TOKEN', token));
  writeFileSync(join(dir, 'wp-load.php'), `<?php
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function wp_unslash( $v ) { return $v; }
function is_wp_error( $v ) { return false; }
function esc_html( $v ) { return $v; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_post_types( $a = array() ) { return array( 'page' ); }
function get_posts( $a ) { return array_map( fn( $id ) => (object) array( 'ID' => $id, 'post_type' => 'page' ), array( 1, 2, 3, 4, 5 ) ); }
function get_permalink( $p ) { return 'http://parity.test/' . $p->ID; }
function get_the_title( $p ) { return 'Page ' . $p->ID; }
function get_taxonomies( $a, $o ) { return array(); }
// WooCommerce's page lookup: -1 for an unassigned role.
function wc_get_page_id( $page ) { return array( 'shop' => 1, 'cart' => 2, 'checkout' => 3, 'myaccount' => 4 )[ $page ] ?? -1; }
function get_option( $name, $default = false ) { return array( 'show_on_front' => 'page', 'page_on_front' => '5' )[ $name ] ?? $default; }
`);
  const server = spawn('php', ['-S', '127.0.0.1:0', '-t', dir], { stdio: ['ignore', 'ignore', 'pipe'] });
  try {
    const origin = await new Promise((resolve, reject) => {
      server.on('error', reject);
      server.stderr.on('data', chunk => { const match = /127\.0\.0\.1:(\d+)/.exec(String(chunk)); if (match) resolve(`http://127.0.0.1:${match[1]}`); });
    });
    const listed = await (await fetch(`${origin}/endpoint.php?token=${token}`, { method: 'POST', body: JSON.stringify({ operation: 'list' }) })).json();
    assert.deepEqual(listed.posts.map(item => [item.id, item.woocommerce_page ?? null]), [[1, 'shop'], [2, 'cart'], [3, 'checkout'], [4, 'myaccount'], [5, null]]);
    assert.deepEqual(listed.posts.map(item => [item.id, item.front_page ?? false]), [[1, false], [2, false], [3, false], [4, false], [5, true]], 'page_on_front is marked when show_on_front=page');
  } finally {
    server.kill();
    rmSync(dir, { recursive: true, force: true });
  }
});

test('the static front page is never an authoring baseline, whichever template serves it', async () => {
  const browser = await chromium.launch();
  try {
    // Blocks Engine drops a front-page.html identical to page.html, so the
    // front page renders through page.html as well as through front-page.
    for (const frontTemplate of ['theme//front-page', 'theme//page']) {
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
            list: { posts: [
              { id: 1, type: 'page', url: 'http://parity.test/', title: 'Home', front_page: true },
              { id: 2, type: 'page', url: 'http://parity.test/about', title: 'About' },
            ], terms: [] },
            create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' },
          };
          return route.fulfill({ json: values[operation] ?? true });
        }
        const path = new URL(request.url()).pathname;
        const served = {
          '/': ['Home', frontTemplate, 'margin:0 auto;width:672px'],
          '/about': ['About', 'theme//page', 'margin-left:120px;width:576px'],
          '/probe': ['Authoring parity probe', 'theme//authored-page', 'margin-left:120px;width:576px'],
        }[path];
        if (!served) return route.fulfill({ status: 404, body: '' });
        const [title, template, column] = served;
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="${template}"><body style="margin:0"><main><h1>${title}</h1><p style="${column}">Body</p></main>` });
      });
      await page.goto('http://parity.test/endpoint');
      await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
      assert.deepEqual(created, [2], `front page served by ${frontTemplate} is not probed`);
      assert.deepEqual(recorded.map(row => [row.cluster, row.sibling, row.pass]), [['page × theme//page', 'http://parity.test/about', true]]);
      assert.equal(authoringParityPasses(recorded), true);
      await page.close();
    }
  } finally { await browser.close(); }
});

test('a date typed in post content is not a template landmark; a post-date block is', async () => {
  const browser = await chromium.launch();
  try {
    const cases = [
      // The byline date is the author's text inside the post content.
      ['typed in entry content', '<div class="entry-content"><p>By us · <time datetime="2026-11-23">Nov 23</time></p><p>Body</p></div>', 0, true],
      // Themes may unwrap core/post-content; the observer marks its output.
      ['typed in unwrapped post content', '<!--ssi-authoring-post-content--><p>By us · <time datetime="2026-11-23">Nov 23</time></p><p>Body</p><!--/ssi-authoring-post-content-->', 0, true],
      ['typed author link in post content', '<div class="entry-content"><p>By <a rel="author" href="/a">us</a></p><p>Body</p></div>', 0, true],
      // The template renders a date the authored page lacks: still a difference.
      ['template time outside content', '<time datetime="2026-11-23">Nov 23</time><div class="entry-content"><p>Body</p></div>', 1, false],
      ['post-date block inside content', '<div class="entry-content"><div class="wp-block-post-date"><time>Nov 23</time></div><p>Body</p></div>', 1, false],
    ];
    for (const [name, imported, date, pass] of cases) {
      const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
      let recorded;
      await page.route('http://parity.test/**', async route => {
        const request = route.request();
        if (request.method() === 'POST') {
          const { operation, evidence } = JSON.parse(request.postData());
          if (operation === 'record') recorded = evidence;
          const values = { list: { posts: [{ id: 1, type: 'page', url: 'http://parity.test/imported', title: 'Imported' }], terms: [] }, create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' } };
          return route.fulfill({ json: values[operation] ?? true });
        }
        const probe = request.url().endsWith('/probe');
        const body = probe ? '<div class="entry-content"><p>Body</p></div>' : imported;
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="theme//page"><main><h1>${probe ? 'Authoring parity probe' : 'Imported'}</h1>${body}</main>` });
      });
      await page.goto('http://parity.test/endpoint');
      await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
      assert.equal(recorded[0].landmarks.imported.date, date, name);
      assert.equal(recorded[0].landmarks.imported.author, 0, name);
      assert.equal(recorded[0].pass, pass, name);
      await page.close();
    }
  } finally { await browser.close(); }
});

test('encoded titles from the runtime match the rendered heading text', async () => {
  // Serve the real endpoint with a minimal WordPress stand-in that returns
  // titles encoded the way WordPress does (wptexturize, sanitized term names).
  const token = 'b'.repeat(32);
  const dir = mkdtempSync(join(tmpdir(), 'ssi-authoring-'));
  writeFileSync(join(dir, 'endpoint.php'), readFileSync(new URL('../lib/authoring-parity-runtime.php', import.meta.url), 'utf8').replaceAll('SSI_AUTHORING_TOKEN', token));
  writeFileSync(join(dir, 'wp-load.php'), `<?php
function sanitize_text_field( $v ) { return trim( (string) $v ); }
function wp_unslash( $v ) { return $v; }
function is_wp_error( $v ) { return false; }
function esc_html( $v ) { return $v; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_post_types( $a = array() ) { return array( 'page' ); }
function get_posts( $a ) { return array( (object) array( 'ID' => 1, 'post_type' => 'page' ) ); }
function get_permalink( $p ) { return 'http://parity.test/terms'; }
function get_the_title( $p ) { return 'Terms &#038; Conditions'; }
function get_taxonomies( $a, $o ) { return array( (object) array( 'name' => 'category', 'object_type' => array( 'post' ) ) ); }
function get_terms( $a ) { return array( (object) array( 'term_id' => 2, 'name' => 'Terms &amp; Conditions' ) ); }
function get_term_link( $t ) { return 'http://parity.test/category/terms'; }
function get_option( $name, $default = false ) { return array( 'show_on_front' => 'posts', 'page_on_front' => '1' )[ $name ] ?? $default; }
`);
  const server = spawn('php', ['-S', '127.0.0.1:0', '-t', dir], { stdio: ['ignore', 'ignore', 'pipe'] });
  const browser = await chromium.launch();
  try {
    const origin = await new Promise((resolve, reject) => {
      server.on('error', reject);
      server.stderr.on('data', chunk => { const match = /127\.0\.0\.1:(\d+)/.exec(String(chunk)); if (match) resolve(`http://127.0.0.1:${match[1]}`); });
    });
    const listed = await (await fetch(`${origin}/endpoint.php?token=${token}`, { method: 'POST', body: JSON.stringify({ operation: 'list' }) })).json();
    assert.deepEqual([...listed.posts, ...listed.terms].map(item => item.title), ['Terms & Conditions', 'Terms & Conditions']);
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    let recorded;
    await page.route('http://parity.test/**', async route => {
      const request = route.request();
      if (request.method() === 'POST') {
        const { operation, evidence } = JSON.parse(request.postData());
        if (operation === 'record') recorded = evidence;
        const values = { list: { posts: listed.posts, terms: [] }, create: { url: 'http://parity.test/probe', title: 'Authoring parity probe' } };
        return route.fulfill({ json: values[operation] ?? true });
      }
      const title = request.url().endsWith('/probe') ? 'Authoring parity probe' : 'Terms &amp; Conditions';
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><meta name="ssi-authoring-template" content="page"><main><h1>${title}</h1><p>Body</p></main>` });
    });
    await page.goto('http://parity.test/endpoint');
    await page.evaluate(authoringParityExpression('http://parity.test/endpoint'));
    assert.equal(recorded[0].landmarks.imported.title, 1);
    assert.equal(recorded[0].pass, true);
    await page.close();
  } finally {
    await browser.close();
    server.kill();
    rmSync(dir, { recursive: true, force: true });
  }
});
