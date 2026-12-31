// Text or images a page stores once per device: each device shows one copy and
// hides the others, so an editor who changes the copy they see leaves the rest
// stale. block_duplicated_content (duplicated-content.mjs) looks for the same
// fault in a resized desktop window and in post content only. A phone can be
// served its own document, and copies can sit in templates and their parts, so
// this reads the whole stored page and opens it as each device.
import { DEVICES } from './captured-popups.mjs';
import { drawingOf, imageSource, LOOPS, MIN_TEXT, normalizeText, renderedCopies, sampleVisibility, spreadCopies } from './duplicated-content.mjs';
import { NAVIGATION_TIMEOUT_MS } from './navigation.mjs';
import { wordpressRunner } from './wordpress.mjs';

export const CHECK = 'content_stored_per_device';
const TABLET = { width: 768, context: { viewport: { width: 768, height: 1024 }, isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' } };
const VIEWS = [...DEVICES, TABLET].sort((a, b) => a.width - b.width);

// The stored documents WordPress builds each path from. WordPress resolves the
// template itself: its own query and template loader run, with the page's
// output and redirects left out.
const STORED = String.raw`
$paths = json_decode( base64_decode( '%PATHS%' ), true );
$documents = array(); $pages = array();
$add = function ( $name, $content ) use ( &$documents, &$add ) {
	if ( isset( $documents[ $name ] ) ) { return; }
	$documents[ $name ] = (string) $content;
	$walk = function ( $blocks ) use ( &$walk, &$add ) {
		foreach ( $blocks as $block ) {
			$attrs = $block['attrs'];
			if ( 'core/template-part' === $block['blockName'] && ! empty( $attrs['slug'] ) ) {
				$part = get_block_template( ( $attrs['theme'] ?? get_stylesheet() ) . '//' . $attrs['slug'], 'wp_template_part' );
				if ( $part ) { $add( 'parts/' . $attrs['slug'], $part->content ); }
			} elseif ( 'core/block' === $block['blockName'] && ! empty( $attrs['ref'] ) ) {
				$add( 'block/' . $attrs['ref'], get_post_field( 'post_content', $attrs['ref'], 'raw' ) );
			} elseif ( 'core/pattern' === $block['blockName'] && ! empty( $attrs['slug'] ) ) {
				$pattern = WP_Block_Patterns_Registry::get_instance()->get_registered( $attrs['slug'] );
				if ( $pattern ) { $add( 'pattern/' . $attrs['slug'], $pattern['content'] ); }
			} elseif ( 'core/navigation' === $block['blockName'] && ! empty( $attrs['ref'] ) ) {
				$add( 'navigation/' . $attrs['ref'], get_post_field( 'post_content', $attrs['ref'], 'raw' ) );
			}
			$walk( $block['innerBlocks'] );
		}
	};
	$walk( parse_blocks( (string) $content ) );
};
defined( 'WP_USE_THEMES' ) || define( 'WP_USE_THEMES', true );
remove_all_actions( 'template_redirect' );
add_filter( 'template_include', '__return_empty_string', PHP_INT_MAX );
$home = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
$request = clone $GLOBALS['wp'];
foreach ( $paths as $path ) {
	global $wp, $wp_query, $wp_the_query, $_wp_current_template_id, $_wp_current_template_content;
	$_wp_current_template_id = null; $_wp_current_template_content = null;
	$_GET = array(); $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['PHP_SELF'] = '/index.php';
	$_SERVER['REQUEST_URI'] = $home . $path;
	parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $_GET );
	$wp = clone $request; $wp_the_query = new WP_Query(); $wp_query = $wp_the_query;
	ob_start();
	$wp->main();
	include ABSPATH . WPINC . '/template-loader.php';
	ob_end_clean();
	if ( ! $_wp_current_template_content || is_404() ) { $pages[ $path ] = null; continue; }
	$template = 'templates/' . preg_replace( '#^.*//#', '', (string) $_wp_current_template_id );
	$add( $template, $_wp_current_template_content );
	$post = is_singular() ? get_queried_object() : null;
	if ( $post ) { $add( 'post/' . $post->ID, $post->post_content ); }
	$pages[ $path ] = array( 'template' => $template, 'post' => $post ? 'post/' . $post->ID : null );
}
echo "\nstored-documents:" . wp_json_encode( array( 'pages' => (object) $pages, 'documents' => (object) $documents ) );
`;
export function storedDocuments(site, wpCli, paths) {
  const out = wordpressRunner(site, wpCli)('eval', STORED.replace('%PATHS%', Buffer.from(JSON.stringify(paths)).toString('base64')));
  return JSON.parse(out.slice(out.lastIndexOf('\nstored-documents:') + '\nstored-documents:'.length));
}

const BLOCK = /<!--\s+(\/)?wp:([a-z0-9_-]+(?:\/[a-z0-9_-]+)?)(?:\s+(\{[^]*?\}))?\s*(\/)?-->/g;
const SKIP = /<(script|style|noscript|template)\b[\s\S]*?<\/\1>/gi;
const strings = (value) => (typeof value === 'string' ? [value] : value && typeof value === 'object' ? Object.values(value).flatMap(strings) : []);

// The text and images of one page in the order it shows them, with the parts,
// patterns and post content its template includes read in place. `path` holds
// one step per enclosing block: the document, and the block's name and place.
export function pageContent({ template, post }, documents) {
  const items = [], places = [], squeeze = (text) => text.replace(/\s+/g, '');
  let order = 0;
  const read = (name, above, open) => {
    if (documents[name] == null || open.includes(name)) return;
    const text = documents[name], root = { path: [...above, name], count: {}, html: [], whole: [], inner: [] }, stack = [root];
    const finish = ({ name: block, path, order: opened, html, whole, inner, json, attributes, closed }) => {
      const own = html.join('').replace(SKIP, ' '), found = new Map(), plain = (value) => normalizeText(value.replace(SKIP, ' ').replace(/<[^>]+>/g, ' '));
      const loops = path.slice(0, -1).findLastIndex((step) => LOOPS.has(step.replace(/\[\d+\]$/, '')));
      const at = { path, order: opened, ...(loops < 0 ? {} : { loop: joined(path.slice(0, loops + 1)) }) };
      const add = (kind, key, sample, more = {}) => { if (key) found.set(`${kind}\n${key}`, { kind, key, sample, ...at, ...more }); };
      const all = plain(whole.join('')), parent = stack.at(-1);
      if (all) places.push({ kind: 'text', key: squeeze(all), sample: all, ...at, own: squeeze(plain(own)), inner });
      parent?.whole.push(whole.join(''));
      parent?.inner.push(squeeze(all));
      // A block with no markup of its own keeps its words in its attributes.
      const texts = closed ? strings(attributes) : [own];
      for (const value of texts) {
        const sample = normalizeText(value.replace(/<[^>]+>/g, ' '));
        add('text', squeeze(sample), sample);
      }
      for (const [, src] of own.matchAll(/<img\b[^>]*?\ssrc\s*=\s*["']([^"']+)["']/gi)) {
        const key = imageSource(src), drawing = drawingOf(json, key);
        add('image', key, key, drawing ? { drawing } : {});
      }
      if (closed) for (const value of texts) if (/^[^<>\s]+\.(?:avif|gif|jpe?g|png|svg|webp)(?:\?\S*)?$/i.test(value)) add('image', imageSource(value), imageSource(value));
      if (block) items.push(...found.values());
    };
    let at = 0;
    for (const m of text.matchAll(BLOCK)) {
      const top = stack.at(-1), [, closing, raw, json, closed] = m, block = raw.includes('/') ? raw : `core/${raw}`;
      for (const list of [top.html, top.whole]) list.push(text.slice(at, m.index));
      at = m.index + m[0].length;
      if (closing) {
        const opener = stack.map((f) => f.name).lastIndexOf(block);
        while (opener > 0 && stack.length > opener) finish(stack.pop());
        continue;
      }
      let attributes = {};
      try { attributes = JSON.parse(json || '{}'); } catch { /* the block's markup is still read */ }
      const place = (top.count[block] = (top.count[block] || 0) + 1);
      const frame = { name: block, path: [...top.path, `${block}[${place}]`], count: {}, html: [], whole: [], inner: [], order: order++, json, attributes, closed };
      const inQuery = stack.some((f) => f.name === 'core/post-template');
      const include = { 'core/template-part': `parts/${attributes.slug}`, 'core/pattern': `pattern/${attributes.slug}`, 'core/block': `block/${attributes.ref}`, 'core/navigation': `navigation/${attributes.ref}`, 'core/post-content': inQuery ? null : post }[block];
      if (include) read(include, frame.path, [...open, name]);
      if (!closed) stack.push(frame);
      else if (!include) finish(frame);
    }
    while (stack.length > 1) finish(stack.pop());
  };
  read(template, [], []);
  return [...items, ...spreadCopies(items, places)].sort((a, b) => a.order - b.order);
}

const joined = (list) => list.join('\n');
const prefix = (paths) => paths.reduce((a, b) => a.slice(0, a.findIndex((step, i) => step !== b[i]) < 0 ? Math.min(a.length, b.length) : a.findIndex((step, i) => step !== b[i])));
// Place names read from the document a copy is stored in, the one to edit.
const blockPath = (path) => path.slice(path.findLastIndex((step) => /^(?:templates|parts|pattern|block|navigation|post)\//.test(step))).join(' > ');

export const repeated = (items) => {
  const groups = Map.groupBy(items, ({ kind, key }) => `${kind}\n${key}`);
  return [...groups.values()].filter((group) => group.length > 1);
};

// The regions of `items` stored more than once and never shown together.
// `samples` maps a width to sampleVisibility's result there. `unmatched` holds
// the words whose stored and rendered counts differ although their rendered
// copies take turns: something is stored or built twice, but not provably what.
export function perDeviceRegions(items, samples) {
  const widths = Object.keys(samples).map(Number).sort((a, b) => a - b);
  const apart = (a, b) => a.length && b.length && !a.some((width) => b.includes(width));
  const pairs = [], unmatched = [], shownAt = new Map();
  for (const group of repeated(items)) {
    const [{ kind, key, sample }] = group;
    const matches = widths.map((width) => samples[width].find((s) => s.kind === kind && s.key === key));
    const seen = matches.map((match) => match?.visible || []), copies = matches.map((match) => renderedCopies(group, match));
    const shows = (i) => widths.filter((_, w) => copies[w][i].some((at) => seen[w][at]));
    if (copies.includes(null)) {
      const all = seen[0].map((_, i) => widths.filter((_, w) => seen[w][i]));
      if (sample.length >= MIN_TEXT && seen.every((copies) => copies.length === seen[0].length && copies.filter(Boolean).length < 2) && all.some((a) => all.some((b) => apart(a, b)))) unmatched.push(sample);
      continue;
    }
    group.forEach((item, i) => shownAt.set(item, shows(i)));
    // Copies that show at the same widths are one side: a line repeated within
    // a list is paired with the same line of the other device's list, in order.
    const sides = [...Map.groupBy(group.filter((item) => shownAt.get(item).length), (item) => shownAt.get(item).join()).values()];
    for (const [i, side] of sides.entries()) for (const other of sides.slice(i + 1)) {
      if (!apart(shownAt.get(side[0]), shownAt.get(other[0]))) continue;
      for (let n = 0; n < Math.max(side.length, other.length); n++) pairs.push([side[Math.min(n, side.length - 1)], other[Math.min(n, other.length - 1)]]);
    }
  }
  // The largest block around an item in which everything shows at its widths:
  // the device's copy of that part of the page.
  const mixed = new Map();
  for (const [item, shown] of shownAt) if (shown.length) item.path.forEach((_, i) => {
    const at = joined(item.path.slice(0, i + 1));
    if (!mixed.has(at)) mixed.set(at, new Set());
    mixed.get(at).add(shown.join());
  });
  const copyOf = (item) => joined(item.path.slice(0, item.path.findIndex((_, i) => mixed.get(joined(item.path.slice(0, i + 1))).size === 1) + 1));
  // Copies joined by any shared item are one region.
  const regions = [];
  for (const pair of pairs) {
    const copies = pair.map(copyOf), joins = regions.filter((region) => copies.some((copy) => region.has(copy)));
    const region = joins[0] || new Map();
    for (const other of joins.slice(1)) { for (const [copy, held] of other) region.set(copy, new Set([...(region.get(copy) || []), ...held])); regions.splice(regions.indexOf(other), 1); }
    if (!joins.length) regions.push(region);
    pair.forEach((item, i) => region.set(copies[i], (region.get(copies[i]) || new Set()).add(item)));
  }
  return { unmatched, regions: regions.flatMap((region) => {
    const held = [...region.values()].map((set) => [...set].sort((a, b) => items.indexOf(a) - items.indexOf(b))).sort((a, b) => items.indexOf(a[0]) - items.indexOf(b[0]));
    const texts = [...new Set(held.flat().filter(({ kind }) => kind === 'text').map(({ sample }) => sample))], images = [...new Set(held.flat().filter(({ kind }) => kind === 'image').map(({ sample }) => sample))];
    // One short word, such as a button's label, is not evidence of a copy.
    if (!images.length && texts.length < 2 && !(texts[0]?.length >= MIN_TEXT)) return [];
    return [{
      copies: held.map((list) => ({ block_path: blockPath(prefix(list.map(({ path }) => path))), widths: shownAt.get(list[0]) })),
      text: (texts.find((text) => text.length >= MIN_TEXT) ?? texts.join(' ')).slice(0, 160), texts: texts.length, images,
    }];
  }) };
}

// `remaining` and `unmeasured` entries for solvedResult (solved.mjs), read from
// the imported pages of the captured `routes`.
export async function contentStoredPerDevice({ wpUrl, site, wpCli, routes, importedRoutes = new Map(), stored = storedDocuments }) {
  const remaining = [], unmeasured = [];
  const pathOf = (route) => importedRoutes.get(route) ?? route;
  const { pages, documents } = stored(site, wpCli, routes.map(pathOf));
  const queue = [];
  for (const route of routes) {
    const page = pages[pathOf(route)];
    if (!page) { unmeasured.push({ check: CHECK, route, evidence: 'WordPress resolved no block template for this page' }); continue; }
    const items = pageContent(page, documents), keys = repeated(items).map(([{ kind, key }]) => ({ kind, key }));
    const drawings = items.filter(({ drawing }) => drawing).map(({ key, drawing }) => ({ key, drawing }));
    if (keys.length) queue.push({ route, items, keys, drawings, samples: {} });
  }
  if (!queue.length) return { remaining, unmeasured };
  const { chromium } = await import('playwright');
  const browser = await chromium.launch();
  try {
    await Promise.all(VIEWS.map(async ({ width, context: options }) => {
      const context = await browser.newContext(options);
      for (const entry of queue) {
        const page = await context.newPage();
        try {
          const response = await page.goto(new URL(pathOf(entry.route), wpUrl).href, { waitUntil: 'load', timeout: NAVIGATION_TIMEOUT_MS });
          if (!response.ok()) throw new Error(`HTTP ${response.status()}`);
          entry.samples[width] = await page.evaluate(sampleVisibility, { keys: entry.keys, wholePage: true, drawings: entry.drawings });
        } catch (error) { unmeasured.push({ check: CHECK, route: entry.route, width, evidence: String(error.message || error).split('\n')[0] }); } finally { await page.close(); }
      }
      await context.close();
    }));
  } finally { await browser.close(); }
  for (const { route, items, samples } of queue) {
    if (Object.keys(samples).length < VIEWS.length) continue;
    const { regions, unmatched } = perDeviceRegions(items, samples);
    for (const evidence of regions) remaining.push({ check: CHECK, route, subject: evidence.copies[0].block_path, evidence });
    if (unmatched.length) unmeasured.push({ check: CHECK, route, evidence: { reason: 'copies take turns by device, but the page renders a different number than it stores', texts: unmatched.slice(0, 5) } });
  }
  return { remaining, unmeasured };
}
