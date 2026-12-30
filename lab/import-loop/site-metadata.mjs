// Owner-facing site metadata: what an owner sees first in wp-admin after an
// import. Three deterministic checks against the WordPress the import wrote
// (one WP-CLI snapshot, no browser):
//
// - site identity: Settings > General's Site Title is the capture's site
//   title SSI's documented evidence order yields from the capture and
//   the Tagline is what SSI's documented evidence order yields from the
//   capture's entrypoint (docs/guides/site-identity.md);
// - page identity: each captured route's page carries the title and slug the
//   WordPress site plan named it (SSI writes the plan's title and slug; the
//   front page keeps the plan title only when its document has a title, else
//   "Home"). A route a provider claimed whole (a WooCommerce product in place
//   of the planned page) keeps the provider entity's name as post_title; its
//   source document title is delivered as the rendered document title, so
//   that is what is compared;
// - Media Library: every raster image a materialized page's content renders
//   from the site is an attachment. Template parts, SVG icons and CSS
//   backgrounds are theme-owned by SSI's contract and are not checked.
import fs from 'node:fs';
import path from 'node:path';
import { parse } from 'parse5';

const SSI = 'static-site-importer';
// SSI's title separators (Static_Site_Importer_Site_Identity::TITLE_SEPARATORS), in order.
const TITLE_SEPARATORS = ['-', '–', '—', '|', '·', '•', ':'];
const TAGLINE_CLASSES = ['tagline', 'site-tagline', 'site-description', 'site-slogan', 'slogan'];
// The raster formats SSI moves into the Media Library (RASTER_EXTENSIONS).
const RASTER = /\.(?:jpe?g|png|gif|webp|avif)$/i;

export const normalizeText = (value) => String(value ?? '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim();

const children = (node) => node.childNodes || [];
const attr = (node, name) => node.attrs?.find((a) => a.name === name)?.value;
const textOf = (node) => node.nodeName === '#text' ? node.value : children(node.content || node).map(textOf).join('');
function* walk(node, ancestors = []) {
  for (const child of children(node.content || node)) {
    yield [child, ancestors];
    yield* walk(child, [...ancestors, child]);
  }
}
const documentOf = (html) => parse(html);
const elements = (doc, tag) => [...walk(doc)].filter(([n]) => n.tagName === tag);

// The entrypoint's first <title>, decoded and whitespace-collapsed.
export const documentTitle = (html) => {
  const [title] = elements(documentOf(html), 'title');
  return title ? normalizeText(textOf(title[0])) : '';
};
// Title text as an owner reads it: entities decoded (a <title> is RCDATA, so
// markup stays literal), as the snapshot decodes post_title.
const titleText = (value) => documentTitle(`<title>${String(value ?? '')}</title>`);

// Static_Site_Importer_Site_Identity::title_branding: the rest of a title
// that names the brand at either edge with a separator.
const titleBranding = (title, brand) => {
  brand = brand.trim();
  if (!brand) return '';
  for (const separator of TITLE_SEPARATORS) {
    const prefix = `${brand} ${separator} `, suffix = ` ${separator} ${brand}`;
    const rest = title.startsWith(prefix) ? title.slice(prefix.length).trim() : title.endsWith(suffix) ? title.slice(0, -suffix.length).trim() : '';
    if (rest) return rest;
  }
  return '';
};

const jsonLdNodes = (doc) => {
  const nodes = [];
  for (const [script] of elements(doc, 'script')) {
    if (String(attr(script, 'type') || '').trim().toLowerCase() !== 'application/ld+json') continue;
    let data;
    try { data = JSON.parse(textOf(script)); } catch { continue; }
    const pending = [[data, 0]];
    while (pending.length) {
      const [node, depth] = pending.pop();
      if (!node || typeof node !== 'object') continue;
      const types = [node['@type']].flat().filter((t) => typeof t === 'string');
      if (types.some((t) => t === 'Organization' || t === 'WebSite')) nodes.push(node);
      // As SSI reads JSON-LD: lists and @graph only, so a nested publisher or
      // author never names the site.
      const children = Array.isArray(node) ? node : [node['@graph']];
      if (depth < 8) for (const child of children) if (child && typeof child === 'object') pending.push([child, depth + 1]);
    }
  }
  return nodes;
};

// The one statement classed as a tagline outside any <article>; two different
// statements say nothing.
const taglineMarkup = (doc) => {
  const texts = new Set();
  for (const [node, ancestors] of walk(doc)) {
    if (!node.tagName || ![...ancestors].some((a) => a.tagName === 'body')) continue;
    const classes = String(attr(node, 'class') || '').split(/\s+/);
    if (!classes.some((c) => TAGLINE_CLASSES.includes(c)) || node.tagName === 'article' || ancestors.some((a) => a.tagName === 'article')) continue;
    const text = normalizeText(textOf(node));
    if (text && text.length <= 200) texts.add(text);
  }
  return texts.size === 1 ? [...texts][0] : '';
};

const metaDescription = (doc) => normalizeText(elements(doc, 'meta').map(([m]) => m).find((m) => String(attr(m, 'name') || '').toLowerCase() === 'description')?.attrs.find((a) => a.name === 'content')?.value);

// The tagline SSI's evidence order yields for an entrypoint and site title:
// JSON-LD slogan, the front page title's `site <separator> tagline`, the one
// tagline-classed statement, then the front page meta description.
export const expectedTagline = (html, siteTitle) => {
  const doc = documentOf(html);
  const slogan = jsonLdNodes(doc).map((n) => n.slogan).find((s) => typeof s === 'string' && s.trim());
  if (slogan) return { tagline: normalizeText(slogan), source: 'json_ld_slogan' };
  const front = titleBranding(documentTitle(html), normalizeText(siteTitle));
  if (front) return { tagline: front, source: 'front_page_title' };
  const markup = taglineMarkup(doc);
  if (markup) return { tagline: markup, source: 'entrypoint_tagline_markup' };
  const description = metaDescription(doc);
  return description ? { tagline: description, source: 'front_page_description' } : { tagline: '', source: null };
};

const readJson = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
const entrypointHtml = (captureRoot, receipt) => {
  const file = path.join(captureRoot, receipt.entrypoint || `${receipt.websiteRoot || 'website'}/index.html`);
  return fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '';
};

// The capture's HTML documents, as SSI reads the website artifact's files.
const htmlFiles = (dir) => !fs.existsSync(dir) ? [] : fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
  const full = path.join(dir, entry.name);
  return entry.isDirectory() ? htmlFiles(full) : /\.html?$/i.test(entry.name) ? [full] : [];
});
const titleSeparator = new RegExp(`\\s+(?:${TITLE_SEPARATORS.map((s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})\\s+`, 'u');
const titleEdges = (title) => {
  const parts = title.split(titleSeparator);
  return parts.length >= 2 ? [parts[0].trim(), parts.at(-1).trim()] : [];
};

// The site title the capture recorded in its receipt, as SSI reads it
// (Static_Site_Importer_Site_Identity::site_title_from_capture_title): trimmed
// to the one title segment the entry title repeats, and no evidence when it only
// repeats the entry title.
const recordedSiteTitle = (receipt, entryTitle) => {
  const title = typeof receipt.title === 'string' ? titleText(receipt.title) : '';
  if (title === entryTitle) return '';
  const segments = (value) => { const parts = value.split(titleSeparator); return parts.length >= 2 ? parts.map((part) => part.trim()).filter(Boolean) : []; };
  const entrySegments = segments(entryTitle);
  const shared = new Set(segments(title).filter((segment) => entrySegments.includes(segment)));
  return shared.size === 1 ? [...shared][0] : title;
};

// The Site Title SSI's evidence order yields: the capture receipt's title
// (docs/guides/cli.md), then the source documents (Static_Site_Importer_Site_Identity::
// site_title_from_website_artifact): the entrypoint's og:site_name, its JSON-LD
// Organization or WebSite name, then the one title edge segment a majority of
// routes share, else a lone route's leading segment, else the entry title.
export const expectedSiteTitle = (captureRoot, receipt) => {
  const html = entrypointHtml(captureRoot, receipt);
  // A capture without its entry document stays a capture defect.
  const recorded = html ? recordedSiteTitle(receipt, documentTitle(html)) : '';
  if (recorded) return { title: recorded, source: 'capture_receipt_title' };
  const doc = documentOf(html);
  const siteName = elements(doc, 'meta').map(([m]) => m).find((m) => String(attr(m, 'property') || attr(m, 'name') || '').toLowerCase() === 'og:site_name' && normalizeText(attr(m, 'content')));
  if (siteName) return { title: normalizeText(attr(siteName, 'content')), source: 'og_site_name' };
  const name = jsonLdNodes(doc).map((n) => n.name).find((n) => typeof n === 'string' && n.trim());
  if (name) return { title: normalizeText(name), source: 'json_ld_name' };
  const title = documentTitle(html);
  if (!title) return { title: '', source: null };
  const counts = new Map();
  let routes = 0;
  // A route repeating a title already counted adds no evidence (SSI #3579).
  const titles = new Set(htmlFiles(path.join(captureRoot, receipt.websiteRoot || 'website')).map((file) => documentTitle(fs.readFileSync(file, 'utf8'))));
  for (const routeTitle of titles) {
    const edges = titleEdges(routeTitle);
    if (!edges.length) continue;
    routes++;
    for (const segment of new Set(edges)) counts.set(segment, (counts.get(segment) || 0) + 1);
  }
  const majority = [...counts].filter(([segment, count]) => segment && count >= 2 && count * 2 > routes);
  if (majority.length === 1) return { title: majority[0][0], source: 'majority_title_segment' };
  const edges = titleEdges(title);
  return routes === 1 && edges.length ? { title: edges[0], source: 'front_page_title' } : { title, source: 'front_page_title' };
};

// Site Title and Tagline against the capture. `identity` is the
// materialization receipt's `completed.site_identity`: a tagline it preserved
// as the owner's value is the owner's, not the source's.
export function siteIdentityFindings(captureRoot, snapshot, identity = {}) {
  const receipt = readJson(path.join(captureRoot, 'capture-receipt.json'));
  const found = [];
  const { title, source: titleSource } = expectedSiteTitle(captureRoot, receipt);
  if (!title) found.push({ check: 'site_title', owner_repo: 'data-liberation-agent', subject: 'capture_site_title', evidence: { blogname: snapshot.blogname, entrypoint: receipt.entrypoint ?? null } });
  else if (normalizeText(snapshot.blogname) !== title) found.push({ check: 'site_title', owner_repo: SSI, subject: 'blogname', evidence: { expected: title, actual: snapshot.blogname, source: titleSource } });
  if (identity?.blogdescription?.status === 'preserved_owner_value') return found;
  const html = entrypointHtml(captureRoot, receipt);
  const { tagline, source } = expectedTagline(html, title || snapshot.blogname);
  if (tagline && normalizeText(snapshot.blogdescription) !== tagline) found.push({ check: 'site_tagline', owner_repo: SSI, subject: 'blogdescription', evidence: { expected: tagline, actual: snapshot.blogdescription, source, receipt: identity?.blogdescription ?? null } });
  return found;
}

// The site plan the import materialized, when its run kept it: the direct
// artifact import's composed result, matched to the report's plan identity.
export function sitePlanPages(siteDir, planIdentity) {
  const root = path.join(siteDir, 'wp-content', 'static-site-importer');
  const stack = fs.existsSync(root) ? [root] : [];
  while (stack.length) {
    const dir = stack.pop();
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const full = path.join(dir, entry.name);
      if (entry.isDirectory()) stack.push(full);
      else if (entry.name === 'composed-result.json') {
        let plan;
        try { plan = readJson(full).payload?.result?.wordpress_site_plan; } catch { continue; }
        if (plan?.pages && (!planIdentity?.hash || plan.plan_identity?.hash === planIdentity.hash)) return plan.pages;
      }
    }
  }
  return null;
}

// The receipt route each captured file serves, keyed by its source path.
const capturedFiles = (captureRoot) => {
  const receipt = readJson(path.join(captureRoot, 'capture-receipt.json'));
  return (receipt.routes || []).map((r) => r.path).filter(Boolean);
};
// The route a captured file serves, as compare scores it: a directory
// (`website/about/index.html` → `/about/`) or a file (`website/about.html` →
// `/about.html`).
export const receiptRoute = (file) => '/' + file.replace(/^website\//, '').replace(/(?:^|\/)index\.html$/, (m) => (m.startsWith('/') ? '/' : ''));

// Match DLA's document identity for slash variants, without conflating query routes.
export const sourceKey = (url) => {
  const parsed = new URL(url);
  parsed.hash = '';
  parsed.pathname = parsed.pathname.replace(/\/$/, '') || '/';
  return parsed.href;
};

// Join the actual permalink (not the planned slug) to the capture path via
// the same materialized post ID that page identity uses. Native archive
// documents have no post ID, so their links come from the receipt instead.
export function importedSourceRoutes(desired, snapshot, receipt) {
  const routes = new Map();
  for (const page of desired) {
    const permalink = snapshot.posts?.[page.materialized_post_id]?.permalink;
    if (permalink && page.source_path?.startsWith('website/')) routes.set(new URL(permalink).pathname, receiptRoute(page.source_path));
  }
  for (const target of receipt?.skipped_targets || []) {
    if (target.wordpress_route && target.source_path) routes.set(target.wordpress_route, receiptRoute(target.source_path));
  }
  return routes;
}

// WordPress stores a non-ASCII slug percent-encoded (sanitize_title_with_dashes);
// a plan slug may be encoded or decoded, so both sides compare decoded.
const decodeSlug = (slug) => { try { return decodeURIComponent(slug); } catch { return slug; } };

// A nested route whose intermediate segments have no source page is served
// top-level at its full source route, with no placeholder parent (#3280).
// When another imported page already holds its slug at the top level,
// WordPress allows that slug only once, so core's numeric suffix is expected:
// the route is still served, and no other parent exists to separate them.
// WordPress also suffixes every page slug its pagination rewrites would
// capture (`1031`, `page2`: wp_unique_post_slug()); SSI serves such a page at
// its exact source route instead (#3990).
const siblingSuffixed = (page, post, slug, desired, snapshot, route) => {
  const name = decodeSlug(post.post_name), base = `${decodeSlug(slug)}-`;
  const suffixed = name.startsWith(base) && /^\d+$/.test(name.slice(base.length));
  let served = false;
  try { served = new URL(post.permalink).pathname === route; } catch { /* no permalink measured */ }
  if (!suffixed || !served) return false;
  if ((page.post_type || 'page') === 'page' && /^(page)?\d+$/.test(decodeSlug(slug))) return true;
  const holder = (desired || []).some((other) => other !== page && decodeSlug(snapshot.posts?.[other.materialized_post_id]?.post_name ?? '') === decodeSlug(slug));
  return route.split('/').filter(Boolean).length > 1 && holder;
};

// The slug the source's own product catalog declares, by product route. A name
// with a slash can split the product's URL (`/ribbon-5000/roll` for the slug
// `ribbon-5000-roll`), so the route's last segment is not always the slug. When
// it is, the plan already holds that slug as WordPress writes it (no accents).
const catalogSlugs = (captureRoot) => {
  const file = path.join(captureRoot, 'commerce-catalog.json');
  const slugs = new Map();
  if (!fs.existsSync(file)) return slugs;
  for (const { source_url: url, slug } of readJson(file).products || []) {
    try {
      const route = new URL(url).pathname.replace(/\/+$/, '');
      if (slug && decodeSlug(route.split('/').pop()) !== decodeSlug(String(slug))) slugs.set(`${route}/`, String(slug));
    } catch { /* not a route */ }
  }
  return slugs;
};

// Each captured route's page against the plan's title and slug. `desired` is
// the import report's `source_of_truth.desired.pages`; `planPages` the plan's
// pages (null when the run kept no plan: then only an empty title is checked).
export function pageIdentityFindings(captureRoot, desired, planPages, snapshot) {
  const found = [];
  const plans = new Map((planPages || []).map((p) => [p.source_path, p]));
  const entry = readJson(path.join(captureRoot, 'capture-receipt.json'));
  const entryTitle = documentTitle(entrypointHtml(captureRoot, entry));
  const productSlugs = catalogSlugs(captureRoot);
  for (const file of capturedFiles(captureRoot)) {
    const page = (desired || []).find((p) => p.source_path === file);
    if (!page || !page.materialized_post_id) continue;
    const route = receiptRoute(file);
    const post = snapshot.posts?.[page.materialized_post_id];
    if (!post) { found.push({ check: 'page_title', owner_repo: SSI, subject: 'post_missing', route, evidence: { source_path: file, post_id: page.materialized_post_id } }); continue; }
    const plan = plans.get(file);
    const front = plan ? plan.entrypoint === true : route === '/';
    // A product serving the route takes its slug from the catalog, not the path.
    const slug = String((post.post_type === 'product' && productSlugs.get(route)) || page.slug || plan?.slug || '');
    if (!slug) found.push({ check: 'page_slug', owner_repo: 'blocks-engine', subject: 'plan_slug', route, evidence: { source_path: file, post_name: post.post_name } });
    else if (decodeSlug(post.post_name) !== decodeSlug(slug) && !siblingSuffixed(page, post, slug, desired, snapshot, route)) found.push({ check: 'page_slug', owner_repo: SSI, subject: 'post_name', route, evidence: { source_path: file, expected: slug, actual: post.post_name } });
    const title = normalizeText(post.post_title);
    // A provider claimed the route when the post serving it is not the post
    // type the plan desired. Its post_title is the provider entity's name (a
    // product's catalog name); the source <title> is the route's rendered
    // document title, through the registered SEO owner.
    if (post.post_type && post.post_type !== (page.post_type || 'page')) {
      if (!title) { found.push({ check: 'page_title', owner_repo: SSI, subject: 'post_title', route, evidence: { source_path: file, post_type: post.post_type, expected: null, actual: post.post_title } }); continue; }
      const sourceFile = path.join(captureRoot, file);
      const sourceTitle = fs.existsSync(sourceFile) ? documentTitle(fs.readFileSync(sourceFile, 'utf8')) : '';
      const rendered = normalizeText(post.document_title);
      if (sourceTitle && rendered !== sourceTitle) found.push({ check: 'page_title', owner_repo: SSI, subject: 'document_title', route, evidence: { source_path: file, post_type: post.post_type, expected: sourceTitle, actual: post.document_title ?? null } });
      continue;
    }
    if (!planPages) {
      if (!title) found.push({ check: 'page_title', owner_repo: SSI, subject: 'post_title', route, evidence: { source_path: file, expected: null, actual: post.post_title } });
      continue;
    }
    const planned = titleText(plan?.title);
    if (!front && !planned) { found.push({ check: 'page_title', owner_repo: 'blocks-engine', subject: 'plan_title', route, evidence: { source_path: file, actual: post.post_title } }); continue; }
    const expected = front ? (entryTitle && planned ? planned : 'Home') : planned;
    if (title !== expected) found.push({ check: 'page_title', owner_repo: SSI, subject: 'post_title', route, evidence: { source_path: file, expected, actual: post.post_title } });
  }
  return found;
}

// Image URLs a block document renders: each <img> src and srcset candidate.
export const contentImages = (html) => [...String(html).matchAll(/<img\b[^>]*>/gi)].flatMap(([tag]) => {
  const value = (name) => tag.match(new RegExp(`\\s${name}\\s*=\\s*(?:"([^"]*)"|'([^']*)')`, 'i'))?.slice(1).find((v) => v != null);
  return [value('src'), ...(value('srcset') || '').split(',').map((c) => c.trim().split(/\s+/)[0])];
}).filter(Boolean).map((u) => u.replace(/&amp;/g, '&'));

// Each materialized page's raster images served from the site that are not
// Media Library files. `snapshot.attachments` maps upload-relative files
// (originals, scaled and registered sizes) to attachment ids.
export function mediaLibraryFindings(desired, snapshot, siteUrl) {
  const found = [];
  const site = new URL(siteUrl);
  const uploads = new URL(snapshot.uploads_baseurl || '/wp-content/uploads', site).pathname.replace(/\/$/, '') + '/';
  for (const page of desired || []) {
    const post = page.materialized_post_id && snapshot.posts?.[page.materialized_post_id];
    if (!post) continue;
    const missing = [];
    for (const src of new Set(contentImages(post.post_content))) {
      let url;
      try { url = new URL(src, site); } catch { continue; }
      if (!/^https?:$/.test(url.protocol) || url.host !== site.host || !RASTER.test(url.pathname)) continue;
      const pathname = decodeURIComponent(url.pathname);
      const file = pathname.startsWith(uploads) ? pathname.slice(uploads.length) : null;
      if (file == null || !snapshot.attachments?.[file]) missing.push({ src, owner: file == null ? (pathname.includes('/wp-content/themes/') ? 'theme' : 'site') : 'uploads' });
    }
    if (missing.length) found.push({ check: 'media_library_image', owner_repo: SSI, subject: 'not_attachment', route: String(page.source_path).startsWith('website/') ? receiptRoute(page.source_path) : page.route || null, evidence: { count: missing.length, source_path: page.source_path, post_id: page.materialized_post_id, images: missing } });
  }
  return found;
}

// One WP-CLI evaluation: the options, each imported page's title, slug, post
// type, content and rendered document title, and every attachment's upload
// files.
export const snapshotCode = (ids) => `
$ids = json_decode(${JSON.stringify(JSON.stringify(ids.map(Number)))}, true);
$decode = static fn( $v ) => html_entity_decode( (string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
$out = array( 'blogname' => $decode( get_option( 'blogname' ) ), 'blogdescription' => $decode( get_option( 'blogdescription' ) ), 'uploads_baseurl' => wp_get_upload_dir()['baseurl'], 'posts' => array(), 'attachments' => new stdClass() );
foreach ( $ids as $id ) {
  $post = get_post( $id );
  if ( ! $post ) { continue; }
  $row = array( 'post_title' => $decode( $post->post_title ), 'post_name' => $post->post_name, 'post_type' => $post->post_type, 'post_content' => $post->post_content, 'permalink' => get_permalink( $post ) );
  // The <title> the post's view renders, as its singular main query sets it.
  $query = new WP_Query( array( 'p' => $id, 'post_type' => $post->post_type, 'post_status' => 'any' ) );
  $GLOBALS['wp_query'] = $query;
  $GLOBALS['wp_the_query'] = $query;
  $GLOBALS['post'] = $post;
  setup_postdata( $post );
  $row['document_title'] = $decode( wp_get_document_title() );
  wp_reset_postdata();
  $out['posts'][ $id ] = $row;
}
$files = array();
foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
  $file = (string) get_post_meta( $id, '_wp_attached_file', true );
  if ( '' === $file ) { continue; }
  $files[ $file ] = $id;
  $meta = wp_get_attachment_metadata( $id );
  $dir = dirname( $file );
  $prefix = '.' === $dir ? '' : $dir . '/';
  foreach ( array_merge( (array) ( $meta['sizes'] ?? array() ), empty( $meta['original_image'] ) ? array() : array( array( 'file' => $meta['original_image'] ) ) ) as $size ) {
    if ( ! empty( $size['file'] ) ) { $files[ $prefix . $size['file'] ] = $id; }
  }
}
if ( $files ) { $out['attachments'] = $files; }
if ( ! $out['posts'] ) { $out['posts'] = new stdClass(); }
echo wp_json_encode( $out );`;

export const wordpressSnapshot = (wp, ids) => JSON.parse(wp('eval', snapshotCode(ids)));
