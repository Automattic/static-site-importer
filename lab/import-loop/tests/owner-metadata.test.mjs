import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { expectedSiteTitle, expectedTagline, mediaLibraryFindings, pageIdentityFindings, siteIdentityFindings } from '../site-metadata.mjs';

// A real import, reduced: the lovable-apex capture's entrypoint and four of its
// routes, the import report's desired pages and the site plan's pages for
// them, and the WordPress the import wrote (the front page's content reduced
// to its first image block).
const fixture = new URL('./fixtures/owner-metadata/', import.meta.url).pathname;
const read = (file) => JSON.parse(fs.readFileSync(path.join(fixture, file), 'utf8'));

const evaluate = (change = () => {}, catalog = null) => {
  const state = { receipt: read('capture/capture-receipt.json'), import: read('import.json'), wordpress: read('wordpress.json') };
  change(state);
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'owner-metadata-'));
  fs.cpSync(path.join(fixture, 'capture'), capture, { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify(state.receipt));
  if (catalog) fs.writeFileSync(path.join(capture, 'commerce-catalog.json'), JSON.stringify(catalog));
  const { site_identity: identity, desired_pages: desired, plan_pages: plan, site_url: url } = state.import;
  return [
    ...siteIdentityFindings(capture, state.wordpress, identity),
    ...pageIdentityFindings(capture, desired, plan, state.wordpress),
    ...mediaLibraryFindings(desired, state.wordpress, url),
  ].map(({ check, owner_repo, subject, route = null }) => ({ check, owner_repo, subject, route }));
};

const ssi = 'static-site-importer';
const post = (state, id) => state.wordpress.posts[id];
const planSlug = (state, slug) => { state.import.desired_pages[2].slug = slug; state.import.plan_pages[2].slug = slug; };
// A nested route whose intermediate segment has no source page: SSI serves it
// top-level at its full source route (#3280), where another imported page may
// already hold its slug.
const nestedPage = (state, { slug = 'cart', postName = 'cart-2', permalink = 'http://127.0.0.1:42685/account/cart/' } = {}) => {
  state.receipt.routes.push({ url: 'https://apex-auto-crafted.lovable.app/account/cart', path: 'website/account/cart/index.html' });
  state.import.desired_pages.push({ source_path: 'website/account/cart/index.html', materialized_post_id: 70, route: `/account/${slug}`, permalink: `/account/${slug}`, slug, post_type: 'page' });
  state.import.plan_pages.push({ ...state.import.plan_pages[2], source_path: 'website/account/cart/index.html', slug });
  state.wordpress.posts[70] = { ...post(state, 31), post_name: postName, permalink };
};
const themeImage = 'http://127.0.0.1:42685/wp-content/themes/apex-atelier/assets/media/hero.jpg';

for (const [name, change, expected] of [
  ['the imported site as written', undefined, []],
  // Site identity.
  ['a Site Title left at the install default', (s) => { s.wordpress.blogname = 'bare'; }, [{ check: 'site_title', owner_repo: ssi, subject: 'blogname', route: null }]],
  ['a capture whose entrypoint names no site', (s) => { s.receipt.entrypoint = 'website/missing.html'; }, [{ check: 'site_title', owner_repo: 'data-liberation-agent', subject: 'capture_site_title', route: null }, { check: 'page_title', owner_repo: ssi, subject: 'post_title', route: '/' }]],
  ['an empty Tagline where the front page title states one', (s) => { s.wordpress.blogdescription = ''; }, [{ check: 'site_tagline', owner_repo: ssi, subject: 'blogdescription', route: null }]],
  ['an owner Tagline the import preserved', (s) => { s.wordpress.blogdescription = 'Owner words'; s.import.site_identity.blogdescription = { status: 'preserved_owner_value', source: 'front_page_title' }; }, []],
  // Page identity.
  ['a page title other than the plan names it', (s) => { post(s, 29).post_title = 'About'; }, [{ check: 'page_title', owner_repo: ssi, subject: 'post_title', route: '/about/' }]],
  ['a plan title that encodes the saved title as HTML', (s) => { s.import.plan_pages[3].title = 'Wheels &amp; Tyres'; }, []],
  ['a titled front page saved as Home', (s) => { post(s, 28).post_title = 'Home'; }, [{ check: 'page_title', owner_repo: ssi, subject: 'post_title', route: '/' }]],
  ['a page slug WordPress made unique', (s) => { post(s, 31).post_name = 'cart-2'; }, [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/cart/' }]],
  // WordPress stores a non-ASCII slug percent-encoded and lowercase
  // (sanitize_title_with_dashes); the plan may carry it encoded or decoded.
  ['an emoji slug WordPress stored as the plan encodes it', (s) => { planSlug(s, '%f0%9f%8f%a1-cart'); post(s, 31).post_name = '%f0%9f%8f%a1-cart'; }, []],
  ['an emoji slug the plan carries decoded', (s) => { planSlug(s, '🏡-cart'); post(s, 31).post_name = '%f0%9f%8f%a1-cart'; }, []],
  ['an emoji slug WordPress made unique', (s) => { planSlug(s, '%f0%9f%8f%a1-cart'); post(s, 31).post_name = '%f0%9f%8f%a1-cart-2'; }, [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/cart/' }]],
  ['a top-level nested page suffixed beside the imported page holding its slug', (s) => nestedPage(s), []],
  ['a suffixed nested page not served at its source route', (s) => nestedPage(s, { permalink: 'http://127.0.0.1:42685/cart-2/' }), [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/account/cart/' }]],
  ['a suffixed nested page whose slug no imported page holds', (s) => nestedPage(s, { slug: 'checkout', postName: 'checkout-2', permalink: 'http://127.0.0.1:42685/account/checkout/' }), [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/account/cart/' }]],
  // Core suffixes a page slug its pagination rewrites would capture; SSI serves the source route (#3990).
  ['a pagination-base page slug suffixed by core and served at its source route', (s) => { planSlug(s, 'page480698109'); post(s, 31).post_name = 'page480698109-2'; post(s, 31).permalink = 'http://127.0.0.1:42685/cart/'; }, []],
  ['a numeric page slug suffixed by core and served at its source route', (s) => { planSlug(s, '1031'); post(s, 31).post_name = '1031-2'; post(s, 31).permalink = 'http://127.0.0.1:42685/cart/'; }, []],
  ['a numeric page slug suffixed by core and redirected', (s) => { planSlug(s, '1031'); post(s, 31).post_name = '1031-2'; post(s, 31).permalink = 'http://127.0.0.1:42685/1031-2/'; }, [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/cart/' }]],
  ['a page slug core keeps, suffixed and served at its source route', (s) => { post(s, 31).post_name = 'cart-2'; post(s, 31).permalink = 'http://127.0.0.1:42685/cart/'; }, [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/cart/' }]],
  ['a plan page without a slug', (s) => { s.import.desired_pages[2].slug = ''; s.import.plan_pages[2].slug = ''; }, [{ check: 'page_slug', owner_repo: 'blocks-engine', subject: 'plan_slug', route: '/cart/' }]],
  ['a plan page without a title', (s) => { s.import.plan_pages[1].title = ''; }, [{ check: 'page_title', owner_repo: 'blocks-engine', subject: 'plan_title', route: '/about/' }]],
  ['no kept plan and an untitled page', (s) => { s.import.plan_pages = null; post(s, 31).post_title = ''; }, [{ check: 'page_title', owner_repo: ssi, subject: 'post_title', route: '/cart/' }]],
  // A route a provider claimed whole: a product serves /product/forged-wheel-set/
  // in place of the planned page. Its post_title is the catalog name, not the
  // plan title; the source <title> is its rendered document title.
  ['a provider-claimed route rendering its source document title', undefined, []],
  ['a provider-claimed route rendering only its entity name', (s) => { post(s, 60).document_title = 'Forged Wheel Set – Apex Atelier'; }, [{ check: 'page_title', owner_repo: ssi, subject: 'document_title', route: '/product/forged-wheel-set/' }]],
  ['a provider-claimed route with no rendered title measured', (s) => { delete post(s, 60).document_title; }, [{ check: 'page_title', owner_repo: ssi, subject: 'document_title', route: '/product/forged-wheel-set/' }]],
  ['an untitled provider post', (s) => { post(s, 60).post_title = ''; }, [{ check: 'page_title', owner_repo: ssi, subject: 'post_title', route: '/product/forged-wheel-set/' }]],
  ['a provider-claimed route without a kept plan', (s) => { s.import.plan_pages = null; }, []],
  // An ordinary page stays strict: its post_title is the plan title, whatever it renders.
  ['a page whose rendered title matches but post_title does not', (s) => { post(s, 29).post_title = 'About'; post(s, 29).document_title = 'About the Atelier | Apex Atelier'; }, [{ check: 'page_title', owner_repo: ssi, subject: 'post_title', route: '/about/' }]],
  // Media Library.
  ['a page image left in the theme', (s) => { post(s, 29).post_content += `<img src="${themeImage}" alt="">`; }, [{ check: 'media_library_image', owner_repo: ssi, subject: 'not_attachment', route: '/about/' }]],
  ['an uploads file that is no attachment', (s) => { delete s.wordpress.attachments['2026/12/forged-10-spoke-19-wheel-set.jpg']; }, [{ check: 'media_library_image', owner_repo: ssi, subject: 'not_attachment', route: '/shop/index-query-1.html' }]],
  ['theme-owned SVG icons and other hosts', (s) => { post(s, 29).post_content += '<img src="/wp-content/themes/apex-atelier/assets/icon.svg"><img src="https://cdn.example/photo.jpg">'; }, []],
]) {
  test(`owner metadata: ${name}`, () => {
    assert.deepEqual(evaluate(change), expected);
  });
}

// A Blogger entrypoint: BlogPosting nodes name their publisher "Blogger"; the
// site is named by the page title, as SSI reads it.
test('owner metadata: a nested JSON-LD publisher does not name the site', () => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'owner-metadata-'));
  const ld = (data) => `<script type="application/ld+json">${JSON.stringify(data)}</script>`;
  fs.writeFileSync(path.join(capture, 'index.html'), `<title>TrendKatha</title>${ld({ '@type': 'BlogPosting', publisher: { '@type': 'Organization', name: 'Blogger' } })}`);
  assert.deepEqual(expectedSiteTitle(capture, { entrypoint: 'index.html' }), { title: 'TrendKatha', source: 'front_page_title' });
  fs.writeFileSync(path.join(capture, 'index.html'), `<title>Post</title>${ld({ '@graph': [{ '@type': 'WebSite', name: 'TrendKatha' }] })}`);
  assert.equal(expectedSiteTitle(capture, { entrypoint: 'index.html' }).title, 'TrendKatha');
});

// Two routes repeating one title are one piece of evidence, as SSI counts
// them (#3579): the brand edge stays the only majority segment.
test('owner metadata: routes repeating one title add no title evidence', () => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'owner-metadata-'));
  fs.mkdirSync(path.join(capture, 'website/login'), { recursive: true });
  fs.mkdirSync(path.join(capture, 'website/admin/login'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'website/index.html'), '<title>Acme — Read. Write. Share. | Example Co</title>');
  fs.writeFileSync(path.join(capture, 'website/login/index.html'), '<title>Acme — Sign In</title>');
  fs.writeFileSync(path.join(capture, 'website/admin/login/index.html'), '<title>Acme — Sign In</title>');
  const receipt = { entrypoint: 'website/index.html', websiteRoot: 'website' };
  assert.deepEqual(expectedSiteTitle(capture, receipt), { title: 'Acme', source: 'majority_title_segment' });
  assert.deepEqual(expectedTagline(fs.readFileSync(path.join(capture, 'website/index.html'), 'utf8'), 'Acme'), { tagline: 'Read. Write. Share. | Example Co', source: 'front_page_title' });
});

// SSI takes the title the capture recorded before the documents' og:site_name,
// which can be an account slug rather than the brand.
test('owner metadata: the capture receipt title comes before og:site_name', () => {
  const findings = (title, blogname) => {
    const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'owner-metadata-'));
    fs.writeFileSync(path.join(capture, 'index.html'), '<meta property="og:site_name" content="harbourbks"><title>Harbour Books | Rare maps</title>');
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ entrypoint: 'index.html', title }));
    return siteIdentityFindings(capture, { blogname, blogdescription: 'Rare maps' }).filter(({ check }) => check === 'site_title').map(({ evidence }) => evidence);
  };
  assert.deepEqual(findings("Harbour's Books", "Harbour's Books"), []);
  assert.deepEqual(findings('Harbour Books · Quayside', 'Harbour Books'), []);
  // A receipt title that only repeats the entry title is no evidence.
  assert.deepEqual(findings('Harbour Books | Rare maps', 'harbourbks'), []);
  // Any other name is still wrong, the slug the receipt outranks included.
  for (const actual of ['Another Shop', 'harbourbks']) assert.deepEqual(findings("Harbour's Books", actual), [{ expected: "Harbour's Books", actual, source: 'capture_receipt_title' }]);
});

// A slash in a product's name splits its URL; the catalog still declares one slug.
test('a product whose name splits its URL is compared with its catalog slug', () => {
  const catalog = { products: [{ name: 'Ribbon 5000/Roll', slug: 'ribbon-5000-roll', source_url: 'https://apex-auto-crafted.lovable.app/shop/ribbon-5000/roll' }] };
  const product = (postName, postType = 'product') => (state) => {
    const source = 'website/shop/ribbon-5000/roll/index.html';
    state.receipt.routes.push({ url: 'https://apex-auto-crafted.lovable.app/shop/ribbon-5000/roll', path: source });
    state.import.desired_pages.push({ source_path: source, materialized_post_id: 71, slug: 'roll', post_type: 'page' });
    state.import.plan_pages.push({ ...state.import.plan_pages[2], source_path: source, slug: 'roll' });
    state.wordpress.posts[71] = { ...post(state, 31), post_type: postType, post_name: postName, permalink: `http://127.0.0.1:42685/product/${postName}/` };
  };
  const finding = [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route: '/shop/ribbon-5000/roll/' }];
  assert.deepEqual(evaluate(product('ribbon-5000-roll'), catalog), []);
  assert.deepEqual(evaluate(product('ribbon-5000-roll-2'), catalog), finding);
  assert.deepEqual(evaluate(product('roll'), catalog), finding);
  assert.deepEqual(evaluate(product('ribbon-5000-roll')), finding);
  assert.deepEqual(evaluate(product('ribbon-5000-roll', 'page'), catalog), finding);
});

// WordPress writes a slug without accents, as the plan does; the catalog keeps them.
test('a product with an accented catalog slug is compared with its planned slug', () => {
  const route = '/shop/cr%C3%A8me/';
  const catalog = { products: [{ name: 'Crème', slug: 'crème', source_url: 'https://apex-auto-crafted.lovable.app/shop/crème' }] };
  const product = (postName) => (state) => {
    const source = 'website/shop/cr%C3%A8me/index.html';
    state.receipt.routes.push({ url: `https://apex-auto-crafted.lovable.app${route}`, path: source });
    state.import.desired_pages.push({ source_path: source, materialized_post_id: 71, slug: 'creme', post_type: 'page' });
    state.import.plan_pages.push({ ...state.import.plan_pages[2], source_path: source, slug: 'creme' });
    state.wordpress.posts[71] = { ...post(state, 31), post_type: 'product', post_name: postName, permalink: `http://127.0.0.1:42685/product/${postName}/` };
  };
  assert.deepEqual(evaluate(product('creme'), catalog), []);
  assert.deepEqual(evaluate(product('creme-2'), catalog), [{ check: 'page_slug', owner_repo: ssi, subject: 'post_name', route }]);
});
