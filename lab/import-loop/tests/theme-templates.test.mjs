import test from 'node:test';
import assert from 'node:assert/strict';
import { coverageFindings, pageTypes, resolveRoutes, sitePlan, templateFallback } from '../theme.mjs';

// An import report and receipt as SSI writes them: plan pages in the
// source-of-truth manifest, taxonomy archives in the receipt's applied entities.
const importReport = (...pages) => ({ source_of_truth: { desired: { pages: pages.map(([route, postType, slug]) => ({ route, post_type: postType, slug })) } } });
const receipt = (...archives) => ({ applied: { taxonomy_entities: archives.map(([route, taxonomy, slug]) => ({ archive_route: route, taxonomy, slug, term_id: 7 })) } });
const blockTheme = ['front-page', 'page', 'index'];

const cases = [
  {
    name: 'pages only: the page templates serve every page',
    routes: ['/', '/about/', '/contact.html'],
    plan: sitePlan(importReport(['/', 'page', 'home'], ['/about/', 'page', 'about'])),
    templates: blockTheme,
    types: [{ page_type: 'page', routes: ['/', '/about/', '/contact.html'], expected: ['front-page', 'page', 'singular'], provided: true }],
    findings: [],
  },
  {
    name: 'posts and a posts index served by the fallback',
    routes: ['/', '/blog/', '/blog/hello/', '/blog/second/'],
    plan: { ...sitePlan(importReport(['/', 'page', 'home'], ['/blog/hello/', 'post', 'hello'], ['/blog/second/', 'post', 'second'])), posts_index: '/blog' },
    templates: blockTheme,
    types: [
      { page_type: 'page', routes: ['/'], expected: ['front-page', 'page', 'singular'], provided: true },
      { page_type: 'posts_index', routes: ['/blog/'], expected: ['home'], provided: false },
      { page_type: 'post', routes: ['/blog/hello/', '/blog/second/'], expected: ['single-post', 'single'], provided: false },
    ],
    findings: [
      ['theme_template_coverage', { page_type: 'posts_index', routes: ['/blog/'], expected: ['home'], resolved: { '/blog/': 'index' } }],
      ['theme_template_coverage', { page_type: 'post', routes: ['/blog/hello/', '/blog/second/'], expected: ['single-post', 'single'], resolved: { '/blog/hello/': 'index', '/blog/second/': 'index' } }],
    ],
  },
  {
    name: 'posts and a posts index with their own templates',
    routes: ['/', '/blog/', '/blog/hello/'],
    plan: { ...sitePlan(importReport(['/', 'page', 'home'], ['/blog/hello/', 'post', 'hello'])), posts_index: '/blog/' },
    templates: [...blockTheme, 'home', 'single'],
    findings: [],
  },
  {
    name: 'WooCommerce products and shop without product templates',
    routes: ['/', '/shop/', '/products/mug/', '/cart/'],
    plan: { ...sitePlan(importReport(['/', 'page', 'home'], ['/products/mug/', 'product', 'mug'], ['/cart/', 'page', 'cart'])), shop: '/shop/' },
    templates: [...blockTheme, 'single'],
    findings: [
      ['theme_template_coverage', { page_type: 'shop', routes: ['/shop/'], expected: ['archive-product'], resolved: { '/shop/': 'index' } }],
      ['theme_template_coverage', { page_type: 'product', routes: ['/products/mug/'], expected: ['single-product'], resolved: { '/products/mug/': 'single' } }],
    ],
  },
  {
    name: 'WooCommerce products and shop with their templates',
    routes: ['/shop/', '/products/mug/'],
    plan: { ...sitePlan(importReport(['/products/mug/', 'product', 'mug'])), shop: '/shop' },
    templates: [...blockTheme, 'archive-product', 'single-product'],
    findings: [],
  },
  {
    name: 'taxonomy archives without archive templates',
    routes: ['/', '/category/news/', '/shop/mugs/'],
    plan: sitePlan(importReport(['/', 'page', 'home']), receipt(['/category/news/', 'category', 'news'], ['/shop/mugs/', 'product_cat', 'mugs'])),
    templates: blockTheme,
    findings: [
      ['theme_template_coverage', { page_type: 'taxonomy:category', routes: ['/category/news/'], expected: ['category', 'archive'], resolved: { '/category/news/': 'index' } }],
      ['theme_template_coverage', { page_type: 'taxonomy:product_cat', routes: ['/shop/mugs/'], expected: ['taxonomy-product_cat', 'taxonomy', 'archive'], resolved: { '/shop/mugs/': 'index' } }],
    ],
  },
  {
    name: 'taxonomy archives served by a term-specific and the archive template',
    routes: ['/category/news/', '/shop/mugs/'],
    plan: sitePlan({}, receipt(['/category/news/', 'category', 'news'], ['/shop/mugs/', 'product_cat', 'mugs'])),
    templates: ['index', 'category-news', 'archive'],
    findings: [],
  },
  {
    name: 'a fallback-only theme serves pages and posts from index',
    routes: ['/', '/about/', '/blog/hello/'],
    plan: sitePlan(importReport(['/', 'page', 'home'], ['/about/', 'page', 'about'], ['/blog/hello/', 'post', 'hello'])),
    templates: ['index'],
    findings: [
      ['theme_template_coverage', { page_type: 'page', routes: ['/', '/about/'], expected: ['front-page', 'page', 'singular'], resolved: { '/': 'index', '/about/': 'index' } }],
      ['theme_template_coverage', { page_type: 'post', routes: ['/blog/hello/'], expected: ['single-post', 'single'], resolved: { '/blog/hello/': 'index' } }],
    ],
  },
  {
    name: 'no import report and no templates: every route is a page that resolves nothing',
    routes: ['/', '/about/'],
    plan: sitePlan(null, null),
    templates: [],
    findings: [['theme_template_coverage', { page_type: 'page', routes: ['/', '/about/'], expected: ['front-page', 'page', 'singular'], resolved: { '/': null, '/about/': null } }]],
  },
];

for (const { name, routes, plan, templates, types, findings } of cases) {
  test(name, async () => {
    const mapped = pageTypes(routes, plan, templates);
    if (types) assert.deepEqual(mapped.map(({ lookups, ...type }) => type), types);
    assert.deepEqual(coverageFindings(mapped, await resolveRoutes(mapped, templateFallback(templates))), findings);
  });
}

test('a front page resolves its page template unless the theme has front-page', async () => {
  const [type] = pageTypes(['/'], sitePlan(importReport(['/', 'page', 'home'])));
  assert.deepEqual(type.lookups['/'], [{ slug: 'front-page', exact: true }, { slug: 'page-home', template_prefix: 'page' }]);
  assert.deepEqual(await resolveRoutes([type], templateFallback(['home', 'page', 'index'])), { '/': 'page' });
  assert.deepEqual(await resolveRoutes([type], templateFallback(['front-page', 'page', 'index'])), { '/': 'front-page' });
});

test('the resolution WordPress reports decides the finding', async () => {
  // As /wp/v2/templates/lookup answers: a plugin's single-product template, or nothing.
  const types = pageTypes(['/products/mug/', '/blog/hello/'], sitePlan(importReport(['/products/mug/', 'product', 'mug'], ['/blog/hello/', 'post', 'hello'])));
  const lookup = { 'single-product-mug': 'single-product', 'single-post-hello': undefined };
  const resolved = await resolveRoutes(types, async ({ slug }) => lookup[slug]);
  assert.deepEqual(resolved, { '/products/mug/': 'single-product', '/blog/hello/': null });
  assert.deepEqual(coverageFindings(types, resolved), [['theme_template_coverage', { page_type: 'post', routes: ['/blog/hello/'], expected: ['single-post', 'single'], resolved: { '/blog/hello/': null } }]]);
});
