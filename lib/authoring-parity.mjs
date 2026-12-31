import { randomUUID } from 'node:crypto';
import { readFileSync } from 'node:fs';

// Structural parity is deliberately independent of post text and image content.
export const AUTHORING_LANDMARKS = ['title', 'date', 'author', 'terms', 'sidebar', 'related', 'comments', 'contentLeft', 'contentWidth'];

// Archives list as many items as the term holds, so per-item landmarks
// (one date per listed post) compare by presence there, not by count.
export const ARCHIVE_ITEM_LANDMARKS = ['date', 'author', 'terms'];

// Landmarks that reflect a post type's data rather than its authoring, per
// post type: a WooCommerce product's comments are its reviews, so the
// imported product shows a reviews section a fresh probe product cannot.
export const DATA_DEPENDENT_LANDMARKS = { product: ['comments'] };

// The landmarks a cluster ignores, from its `<type> × <template>` name.
// A cluster is named "<content kind> × <template>".
const contentKind = cluster => cluster.split(' × ')[0];
const ignoredLandmarks = cluster => (cluster.startsWith('taxonomy:') ? [] : DATA_DEPENDENT_LANDMARKS[contentKind(cluster)] || []);

// A row recorded as not applicable: the sibling is outside what a newly
// authored post can reach (a WooCommerce-assigned page), so it is listed with
// its reason and not compared.
export const notApplicable = row => row?.status === 'not_applicable';

// The columns a page sets body text in; without a list, the one it measured.
function authoringColumns(side) {
  const listed = (Array.isArray(side?.contentColumns) ? side.contentColumns : []).filter(c => Array.isArray(c) && c.length === 2 && c.every(Number.isFinite));
  return listed.length ? listed : [[side?.contentLeft ?? null, side?.contentWidth ?? null]];
}

const hasColumn = side => authoringColumns(side)[0].every(Number.isFinite);

// `ownTemplate`: the new post is served by another template than the import.
export function compareAuthoringLandmarks(imported, newPost, { presence = [], ignore = [], ownTemplate = false } = {}) {
  // An imported entry without content has no column to compare with, so the
  // columns are listed as not measured and the new post's is judged alone.
  // An archive (compared by presence) that lists nothing still differs.
  const empty = !presence.length && !hasColumn(imported);
  if (empty) ignore = [...ignore, 'contentLeft', 'contentWidth'];
  // A page whose heading sits beside its body text (a split hero: heading in
  // one column, text in the next) lays both out in authored content, not in
  // the template a new post inherits. Its heading and text column are the
  // author's layout, so neither compares with a new post's.
  if (imported?.headingBeside === true || newPost?.headingBeside === true) ignore = [...ignore, 'title', 'contentLeft', 'contentWidth'];
  // A page whose body text sits in several columns (text boxes carrying their
  // own widths) matches when the new post's column is one of them. Compare
  // the closest pair of columns, left edge and width together.
  let column = null;
  for (const a of authoringColumns(imported)) {
    for (const b of authoringColumns(newPost)) {
      const distance = Math.max(Math.abs(a[0] - b[0]), Math.abs(a[1] - b[1]));
      if (!column || distance < column.distance) column = { imported: a, newPost: b, distance };
    }
  }
  const differences = AUTHORING_LANDMARKS.filter((key) => {
    if (ignore.includes(key)) return false;
    const clamp = value => (presence.includes(key) && Number.isInteger(value) ? Math.min(value, 1) : value);
    const position = ['contentLeft', 'contentWidth'].indexOf(key);
    const a = clamp(position < 0 ? imported?.[key] : column.imported[position]);
    const b = clamp(position < 0 ? newPost?.[key] : column.newPost[position]);
    if (key === 'contentLeft' || key === 'contentWidth') return (a ?? null) === null && (b ?? null) === null ? false : !Number.isFinite(a) || !Number.isFinite(b) || Math.abs(a - b) > 4;
    // An empty entry shows nothing a template of the new post's own must match,
    // so what that template adds (a title) is no difference; what it drops is.
    if (empty && ownTemplate && Number.isInteger(a) && a >= 0 && b > a) return false;
    return !Number.isInteger(a) || !Number.isInteger(b) || a < 0 || b < 0 || a !== b;
  });
  // Something painted over a new entry's title hides it from visitors. A
  // source that covers or leaves out its own title does so on purpose.
  if (newPost?.titleCovered === true && imported?.titleCovered !== true && imported?.title > 0) differences.push('titleCovered');
  if (empty && newPost?.textEdgeToEdge === true) differences.push('textEdgeToEdge');
  return { pass: differences.length === 0, differences, ...(empty ? { not_measured: ['contentLeft', 'contentWidth'] } : {}) };
}

// A cluster's siblings can lay their text out differently (one page sets its
// copy in a narrower column), so a new post is compared with every sibling,
// not one picked by listing order. It passes when it matches as many
// siblings as the best-supported sibling layout does: each sibling's support
// is the number of siblings it matches in one column, itself included. A tie
// for the most support passes on either layout, so with one or two siblings
// matching any sibling passes; a new post that matches no sibling fails. The reported
// sibling is the first one a passing new post matches, or the first sibling
// of the best-supported layout when it fails. Siblings without content have no
// column to match, so they count only when no sibling has one.
export function compareAuthoringCluster(siblings, newPost, { probeTemplate, ...options } = {}) {
  const compareNew = (sibling, side = newPost) => compareAuthoringLandmarks(sibling.landmarks, side,
    { ...options, ownTemplate: !!probeTemplate && !!sibling.sibling_template && sibling.sibling_template !== probeTemplate });
  const results = siblings.map(sibling => compareNew(sibling));
  const skipEmpty = !options.presence?.length && hasColumn(newPost) && siblings.some(sibling => hasColumn(sibling.landmarks));
  const counted = siblings.filter(sibling => !skipEmpty || hasColumn(sibling.landmarks));
  // Siblings agree on a layout only through one and the same column.
  const agreeing = (side, compare) => Math.max(...authoringColumns(side).map(column => counted.filter(sibling =>
    compare(sibling, { ...side, contentColumns: [column] }).pass).length));
  const support = siblings.map(({ landmarks }) => (skipEmpty && !hasColumn(landmarks) ? 0 : agreeing(landmarks, (sibling, side) =>
    ({ pass: hasColumn(sibling.landmarks) === hasColumn(side) && compareAuthoringLandmarks(sibling.landmarks, side, options).pass }))));
  const majority = Math.max(0, ...support);
  const matched = agreeing(newPost, compareNew);
  const pass = matched > 0 && matched >= majority;
  // A failing new post can still match one column of a best-supported sibling;
  // report one it differs from, so the finding names the difference.
  const failing = () => {
    const best = support.findIndex((count, index) => count === majority && !results[index].pass);
    return best < 0 ? Math.max(0, support.indexOf(majority)) : best;
  };
  const reported = pass ? results.findIndex((result, index) => result.pass && counted.includes(siblings[index])) : failing();
  const { differences = [], not_measured: notMeasured } = results[reported] ?? {};
  return { index: reported, majority, matched, pass, differences, ...(notMeasured ? { not_measured: notMeasured } : {}) };
}

// Every page (or post) an owner writes gets one template, whichever cluster
// it is compared with, so it cannot match the layout of each imported page
// that has a template of its own. It has to match one layout the import
// shares between pages, even when each page has its own template. Once it
// does, a differing cluster expects nothing of it when that cluster's pages
// have their own template, or when no two pages of the ordinary template
// agree on a layout. An ordinary template
// whose pages do agree is always compared. A new page that matches no shared
// layout fails every cluster it differs from.
const ordinaryTemplate = row => ['page', 'single'].includes(row.sibling_template?.split('//').pop()) || row.sibling_template === row.probe_template;
// Recomputed from the row's landmarks, so a recorded result cannot excuse another row.
const clusterResult = (row, ignore = []) => compareAuthoringCluster(Array.isArray(row.siblings) && row.siblings.length ? row.siblings : [{ sibling_template: row.sibling_template, landmarks: row.landmarks?.imported }],
  row.landmarks?.new_post, { probeTemplate: row.probe_template, presence: row.cluster.startsWith('taxonomy:') ? ARCHIVE_ITEM_LANDMARKS : [], ignore: [...ignoredLandmarks(row.cluster), ...ignore] });
const sharesLayout = row => clusterResult(row).majority >= 2;
// Pages can each be a free-form design with a text column of its own. When no
// two of them set text in the same column, no column is expected of a new page,
// so its column only has to be usable. Everything else still has to match.
const PROBE_WIDTH = 1440;
// The narrowest phone: text on a desktop is never set narrower than there.
const MIN_COLUMN = 320;
const rowSiblings = row => (row.siblings?.length ? row.siblings : [{ sibling: row.sibling, landmarks: row.landmarks?.imported }]);

function withoutSharedColumn(rows) {
  const pages = [...new Map(rows.flatMap(rowSiblings).map(entry => [entry.sibling, entry.landmarks])).values()].filter(hasColumn);
  const same = (a, b) => authoringColumns(a).some(x => authoringColumns(b).some(y => x.every((value, i) => Math.abs(value - y[i]) <= 4)));
  return pages.length >= 2 && !pages.some((a, i) => pages.slice(i + 1).some(b => same(a, b)));
}

// In view with space at both edges, no narrower than the narrowest imported
// page's column, and under the header the imported pages show. A header that
// was not recorded proves nothing.
function usableNewPage(rows, newPost) {
  const imported = rows.flatMap(rowSiblings).map(({ landmarks }) => landmarks);
  const narrowest = Math.min(...imported.filter(hasColumn).map(side => Math.max(...authoringColumns(side).map(([, width]) => width))));
  return hasColumn(newPost) && newPost.textEdgeToEdge !== true &&
    (newPost.header === true || imported.every(side => side?.header === false)) &&
    authoringColumns(newPost).every(([left, width]) => left >= 1 && left + width <= PROBE_WIDTH - 1 && width >= Math.max(MIN_COLUMN, narrowest - 4));
}

function expectsNoColumn(row, rows) {
  if (contentKind(row.cluster) !== 'page') return false;
  const kind = rows.filter(other => !notApplicable(other) && sameAuthoringKind(other, row));
  return withoutSharedColumn(kind) && usableNewPage(kind, row.landmarks?.new_post) &&
    clusterResult(row, ['contentLeft', 'contentWidth']).pass;
}
const sameAuthoringKind = (a, b) => contentKind(a.cluster) === contentKind(b.cluster) && a.probe_template === b.probe_template;

// Distinct pages served by different templates can share a layout even when
// some siblings within those templates differ. Require both probes and one
// measured sibling from each template to agree on the same probe column.
function sharesLayoutAcrossTemplates(a, b) {
  if (!a.sibling_template || !b.sibling_template || a.sibling_template === b.sibling_template ||
    !a.probe_template || !sameAuthoringKind(a, b)) return false;
  // Pages can each have a design of their own. Posts share one, so a few that
  // match inside a mixed template say nothing about the posts that differ.
  if (contentKind(a.cluster) !== 'page' && (a.siblings?.length || b.siblings?.length)) return false;
  const options = { ignore: ignoredLandmarks(a.cluster) };
  const comparable = side => hasColumn(side) && side?.headingBeside !== true;
  const probe = a.landmarks.new_post;
  if (!comparable(probe)) return false;
  return authoringColumns(probe).some(column => {
    const target = { ...probe, contentColumns: [column] };
    const agrees = side => comparable(side) && compareAuthoringLandmarks(side, target, options).pass;
    return agrees(b.landmarks.new_post) && rowSiblings(a).some(x => x.sibling && agrees(x.landmarks) &&
      rowSiblings(b).some(y => y.sibling && y.sibling !== x.sibling && agrees(y.landmarks)));
  });
}

export function expectedAuthoringRows(rows) {
  // A row whose columns were not measured proves no layout.
  const matching = rows.filter(row => {
    if (notApplicable(row) || !row.pass) return false;
    const result = clusterResult(row);
    return result.pass && !result.not_measured;
  });
  const entries = matching.filter(row => !row.cluster.startsWith('taxonomy:'));
  const matched = matching.filter(row => sharesLayout(row) ||
    (!row.cluster.startsWith('taxonomy:') && entries.some(other => sharesLayoutAcrossTemplates(row, other))));
  return rows.filter(row => notApplicable(row) || row.pass || row.cluster.startsWith('taxonomy:') || (ordinaryTemplate(row) && sharesLayout(row)) ||
    !(matched.some(other => sameAuthoringKind(other, row)) || expectsNoColumn(row, rows)));
}

// Whether an imported page is one of `routes`; without them, every page is.
export function onAuthoringRoute(sibling, siteUrl, routes) {
  if (!routes || !sibling) return !routes;
  const plain = route => route.replace(/(.)\/$/, '$1');
  const pathname = plain(new URL(sibling, siteUrl).pathname);
  return routes.some(route => plain(route) === pathname);
}

export const inAuthoringScope = (row, siteUrl, routes) => !routes || [row, ...(row.siblings || [])].some(({ sibling }) => onAuthoringRoute(sibling, siteUrl, routes));

// The landmarks each row could not compare, for the check's coverage.
export function authoringNotJudged(rows, siteUrl) {
  return rows.filter(row => row.not_measured?.length).map(row => ({
    route: new URL(row.sibling, siteUrl).pathname, cluster: row.cluster, landmarks: row.not_measured, reason: 'No imported entry of this layout shows content to measure a column from',
  }));
}

// One finding subject per content kind, one occurrence per failing cluster. A
// theme can give every term or page its own template, so a subject per cluster
// files the same defect once per template. With `routes`, only clusters that
// hold one of them are reported, at a page of that scope; the other rows still
// decide which layouts the import shares.
export function authoringParityFindings(rows, siteUrl, routes) {
  return expectedAuthoringRows(rows).filter(row => !notApplicable(row) && !row.pass && inAuthoringScope(row, siteUrl, routes)).map(row => {
    const scoped = [row, ...(row.siblings || [])].filter(({ sibling }) => onAuthoringRoute(sibling, siteUrl, routes));
    const { sibling } = scoped.find(entry => !entry.pass) || scoped[0] || row;
    return { subject: contentKind(row.cluster), route: sibling ? new URL(sibling, siteUrl).pathname : null, evidence: row };
  });
}

export function authoringParityPasses(evidence) {
  if (!Array.isArray(evidence)) return false;
  const skipped = evidence.filter(notApplicable);
  const measured = evidence.filter(row => !notApplicable(row));
  const wellFormed = row => typeof row?.cluster === 'string' && row.cluster.length > 0 && row.sibling &&
    typeof row.sibling_template === 'string' && row.sibling_template.length > 0 &&
    typeof row.probe_template === 'string' && row.probe_template.length > 0;
  return measured.length > 0 && new Set(measured.map(row => row?.cluster)).size === measured.length &&
    skipped.every(row => typeof row.cluster === 'string' && row.cluster.length > 0 && row.sibling && row.reason && typeof row.reason === 'object') &&
    measured.every(wellFormed) && expectedAuthoringRows(measured).every(row => row.pass === true && clusterResult(row).pass);
}

// Executed in the frontend, not in the editor. Do not count global header/footer
// widgets as a sidebar or related query. Count regions, not their descendants.
export function authoringLandmarks(title, listedPosts = []) {
  // Builders fill a blank line with a zero-width space, which trim() keeps.
  const shown = text => text.replace(/[\s\p{Default_Ignorable_Code_Point}]+/gu, '');
  const hasArea = rect => rect.width > 0 && rect.height > 0;
  // Screen-reader text clips itself to a 1px box (or clips away entirely);
  // its text still reports full-width fragments.
  const visuallyHidden = (el, style) => {
    if (style.clipPath === 'inset(50%)' || /^rect\(0(px)?,? 0(px)?,? 0(px)?,? 0(px)?\)$/.test(style.clip)) return true;
    if (style.display === 'contents' || style.overflow === 'visible') return false;
    const rect = el.getBoundingClientRect();
    return rect.width <= 1 || rect.height <= 1;
  };
  const box = (el, { contents = false, includeHidden = false } = {}) => {
    const style = getComputedStyle(el);
    // A closed <details> paints only its summary, though its other content
    // still reports layout boxes.
    if (style.display === 'none' || el.closest('details:not([open]) > :not(summary)') || visuallyHidden(el, style)) return null;
    if (!contents && style.display !== 'contents') {
      if (!includeHidden && style.visibility === 'hidden') return null;
      const rect = el.getBoundingClientRect();
      return hasArea(rect) ? rect : null;
    }

    // A display: contents wrapper has no box of its own. Include both
    // descendant boxes and text fragments, which may sit directly in it.
    const range = document.createRange();
    let left = Infinity, top = Infinity, right = -Infinity, bottom = -Infinity;
    const include = rects => {
      for (const rect of rects) {
        if (!hasArea(rect)) continue;
        left = Math.min(left, rect.left);
        top = Math.min(top, rect.top);
        right = Math.max(right, rect.right);
        bottom = Math.max(bottom, rect.bottom);
      }
    };
    const collect = (parent, parentStyle) => {
      const closed = parent.localName === 'details' && !parent.open;
      for (const child of parent.childNodes) {
        if (closed && child.localName !== 'summary') continue;
        if (child.nodeType === Node.ELEMENT_NODE && visuallyHidden(child, getComputedStyle(child))) continue;
        if (child.nodeType === Node.ELEMENT_NODE) {
          const childStyle = getComputedStyle(child);
          if (childStyle.display === 'none') continue;
          if (includeHidden || childStyle.visibility !== 'hidden') include(child.getClientRects());
          collect(child, childStyle);
        } else if (child.nodeType === Node.TEXT_NODE && (includeHidden || parentStyle.visibility !== 'hidden')) {
          range.selectNodeContents(child);
          include(range.getClientRects());
        }
      }
    };
    collect(el, style);
    return left === Infinity ? null : new DOMRect(left, top, right - left, bottom - top);
  };
  const visible = el => box(el) !== null;
  const outsideChrome = el => !el.closest('header, footer, [role="banner"], [role="contentinfo"]');
  // A main landmark inside header or footer chrome (a drawer such as a side
  // cart) is part of that chrome, not the page's main content.
  const main = [...document.querySelectorAll('main, [role="main"]')].find(outsideChrome) || document.querySelector('.wp-site-blocks') || document.body;
  const elements = selector => [...main.querySelectorAll(selector)].filter(el => visible(el) && (selector !== '.wp-block-query' || outsideChrome(el)));
  const regions = selector => elements(selector).filter(el => !el.parentElement.closest(selector) || !main.contains(el.parentElement.closest(selector))).length;
  // Post content is what the author typed, not template chrome a new post
  // should reproduce. Themes may unwrap core/post-content, so the observer
  // also brackets its output with comments.
  const contentRanges = [];
  const walker = document.createTreeWalker(document.body || document.documentElement, NodeFilter.SHOW_COMMENT);
  const starts = [];
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const mark = node.data.trim();
    if (mark === 'ssi-authoring-post-content') starts.push(node);
    else if (mark === '/ssi-authoring-post-content' && starts.length) {
      const range = document.createRange();
      range.setStartAfter(starts.pop());
      range.setEndBefore(node);
      contentRanges.push(range);
    }
  }
  const inPostContent = el => !!el.closest('.wp-block-post-content, .entry-content') || contentRanges.some(range => range.isPointInRange(el, 0));
  // A query lists as many entries as it finds, so its per-entry landmarks
  // (one date per card) count once: the page's own, plus whether listed
  // entries show one. The post's own blocks count wherever they render;
  // loose markup (a <time>, an author link) counts outside the post content.
  const entryRegions = (blocks, markup) => {
    const selector = `${blocks}, ${markup}`;
    const all = elements(selector).filter(el => !el.parentElement.closest(selector) || !main.contains(el.parentElement.closest(selector)))
      .filter(el => el.matches(blocks) || !inPostContent(el));
    const listed = all.filter(el => el.closest('.wp-block-query'));
    return all.length - listed.length + (listed.length > 0 ? 1 : 0);
  };
  // The column is where body text renders. Themes may unwrap post content,
  // so measure the widest body paragraph (bylines and labels are narrower)
  // rather than a wrapper class. An inline-level paragraph (display: inline)
  // is as wide as its text, not its column, so it is not measured.
  // Gutters may be a wrapper's margin or the paragraph's own padding; the text
  // sits in the same place either way, so measure inside the padding.
  const column = el => {
    const { left, width } = box(el);
    const style = getComputedStyle(el);
    const [start, end] = ['Left', 'Right'].map(side => (parseFloat(style[`padding${side}`]) || 0) + (parseFloat(style[`border${side}Width`]) || 0));
    return { left: left + start, width: Math.max(0, width - start - end) };
  };
  // A page that lists posts as static cards shows each post's opening text in
  // the card's column, as a query does. Text that quotes a post the page links
  // to is that post's excerpt, not the page's own body text.
  const address = url => { const { origin, pathname } = new URL(url, location.href); return origin + pathname.replace(/\/$/, ''); };
  const letters = text => text.replace(/\s+/g, '').replace(/(?:\.{3}|…)$/, '');
  const linked = new Set([...main.querySelectorAll('a[href]')].map(link => address(link.href)));
  const quoted = listedPosts.filter(({ url }) => linked.has(address(url)) && address(url) !== address(location.href)).flatMap(({ texts }) => texts.map(letters));
  const isExcerpt = el => { const text = letters(el.textContent); return text.length >= 20 && quoted.some(post => post.includes(text)); };
  const bodyParagraphs = [...main.querySelectorAll('p')].filter(el => visible(el) && !getComputedStyle(el).display.startsWith('inline') && outsideChrome(el) && !el.closest('aside, [role="complementary"], .wp-block-query, .wp-block-comments, form') && shown(el.textContent))
    .sort((a, b) => column(b).width - column(a).width);
  // Imported body text may sit in text boxes that each carry their own width,
  // so the widest paragraph is one box, not the page's column. A paragraph
  // whose text wraps fills its column, so each wrapping paragraph lists one
  // too, alongside the widest.
  const wraps = el => {
    const range = document.createRange();
    range.selectNodeContents(el);
    // Line boxes do not overlap vertically; inline boxes on one line do.
    let lines = 0;
    let bottom = -Infinity;
    for (const r of [...range.getClientRects()].filter(r => r.width > 0 && r.height > 0).sort((a, b) => a.top - b.top)) {
      if (r.top >= bottom - 1) { lines += 1; bottom = r.bottom; } else bottom = Math.max(bottom, r.bottom);
    }
    return lines > 1;
  };
  // Where an excerpt is the widest text, a short line is a card's byline or a
  // label, so only the page's own wrapping text shows a column.
  const paragraphs = bodyParagraphs.filter(el => !isExcerpt(el) && (!isExcerpt(bodyParagraphs[0]) || wraps(el)));
  const body = paragraphs[0];
  const archive = document.body.matches('.archive');
  // Without body text the content's box stands in for the column, unless it
  // holds nothing: an empty box is as wide as the page, whatever the design.
  const holdsContent = el => el.innerText.trim() || [...el.querySelectorAll('img, picture, svg, video, audio, canvas, iframe, object, embed, input, select, textarea, button')].some(visible);
  // A term lists as many entries as it holds, in as many columns as they fill:
  // the first entry's place is the list's design, the row's width is not.
  const query = archive ? main.querySelector('.wp-block-query') : null;
  const content = archive ? [...(query?.querySelectorAll('.wp-block-post-template > *') ?? [])].find(el => box(el, { contents: true })) ?? query : body || [...main.querySelectorAll('.wp-block-post-content, .entry-content')].slice(0, 1).find(el => holdsContent(el) && !bodyParagraphs.length);
  // Inside a wrapper that shrinks to fit (a float, a table, a flex item) one
  // short line is as narrow as its own words, so two entries in the same
  // column measure differently. Read the column with words added until the
  // line wraps; text that never wraps keeps the width it has.
  const fullColumn = el => {
    if (wraps(el)) return column(el);
    const own = column(el);
    const filler = document.createTextNode('');
    el.append(filler);
    try {
      while (filler.length < 4000) {
        filler.data += ' words'.repeat(20);
        if (wraps(el)) return column(el);
      }
      return own;
    } finally { filler.remove(); }
  };
  // Compare where the query's content renders, not the width of a wrapper
  // that may or may not generate its own box.
  const rect = !content ? null : !archive && content === body ? fullColumn(body) : box(content, { contents: archive });
  // Whether the page's heading sits beside its body text. Entrance animations
  // keep the heading and text hidden until they play, at a time that varies
  // between loads, so this reads where they are laid out, revealed or not:
  // the widest body paragraph and each wrapping one.
  const layoutBox = el => box(el, { includeHidden: true });
  const laidOut = el => layoutBox(el) && !el.closest('[hidden]');
  const heading = [...main.querySelectorAll('h1')].find(el => laidOut(el) && outsideChrome(el) && shown(el.textContent));
  const bodyText = [...main.querySelectorAll('p')].filter(el => laidOut(el) && outsideChrome(el) && !el.closest('aside, [role="complementary"], .wp-block-query, .wp-block-comments, form') && shown(el.textContent))
    .sort((a, b) => layoutBox(b).width - layoutBox(a).width);
  const beside = (a, b) => {
    const x = layoutBox(a);
    const y = layoutBox(b);
    return (x.right <= y.left + 1 || y.right <= x.left + 1) && x.top < y.bottom - 1 && y.top < x.bottom - 1;
  };
  const headingBeside = !archive && !!heading && bodyText.filter((el, index) => index === 0 || wraps(el)).some(el => !heading.contains(el) && beside(heading, el));
  const contentColumns = [];
  if (!archive && rect && content === body) {
    for (const el of paragraphs.filter((el, index) => index === 0 || wraps(el))) {
      const { left, width } = column(el);
      if (!contentColumns.some(([l, w]) => Math.abs(l - left) < 0.5 && Math.abs(w - width) < 0.5)) contentColumns.push([left, width]);
    }
  }
  // The widest paragraph is listed first.
  if (contentColumns.length) contentColumns[0] = [rect.left, rect.width];
  // Typed text that spans the whole page has no space at either edge.
  const textEdgeToEdge = !archive && !!body && inPostContent(body) && rect.left < 1 && rect.left + rect.width > document.documentElement.clientWidth - 1;
  // The stored title and the rendered heading may spell the same words
  // differently: WordPress can store "Terms & Conditions" as
  // "Terms-Conditions" while the heading renders literal "&amp;". Compare
  // words (entities decoded, NFKC, case-folded, punctuation ignored); a title
  // without words compares as typed.
  const decode = text => {
    const area = document.createElement('textarea');
    area.innerHTML = String(text ?? '');
    return area.value;
  };
  const words = text => decode(text).normalize('NFKC').toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(Boolean).join(' ');
  const titleWords = words(title);
  const isTitle = el => (titleWords ? words(el.textContent) === titleWords : el.textContent.trim() === title);
  const named = elements('h1, h2').filter(isTitle);
  // An author can head a page with other words than its name ("bird cards",
  // headed "Cards to discover birds"). That page still opens with a title; a
  // main heading in its own content counts when none repeats the name.
  const headed = named.length || archive ? named
    : elements('h1').filter(el => outsideChrome(el) && inPostContent(el) && words(el.textContent)).slice(0, 1);
  // Without either, the page still shows a title when its first visible text is
  // an h1 or h2 that heads the page: not one of a row of headings (cards), nor
  // a link to an entry.
  const openingHeading = () => {
    // Text parked beside or above the page (a skip link) is not on it.
    const onPage = el => {
      const { left, right, bottom } = box(el);
      return right > 0 && bottom + window.scrollY > 0 && left < document.documentElement.clientWidth;
    };
    const walker = document.createTreeWalker(main, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      const el = node.parentElement;
      if (!shown(node.data) || !visible(el) || !onPage(el) || !outsideChrome(el) || el.closest('nav, [role="navigation"]')) continue;
      const first = el.closest('h1, h2');
      return first && main.contains(first) && !first.closest('a, .wp-block-query') && !first.querySelector('a')
        && !elements('h1, h2').some(other => other !== first && beside(first, other)) ? first : null;
    }
    return null;
  };
  const opening = headed.length || archive ? null : openingHeading();
  const titles = opening ? [opening] : headed;
  // Whether an element painted over the title hides it where the page opens:
  // a fixed header, say. An overlay that paints nothing (a stretched link)
  // does not. Hit testing skips pointer-events: none, on either side.
  const paints = el => {
    let opacity = 1;
    for (let node = el; node; node = node.parentElement) opacity *= Number(getComputedStyle(node).opacity);
    const color = getComputedStyle(el).backgroundColor;
    const alpha = color === 'transparent' ? 0 : Number(color.match(/^rgba\(.*,\s*([\d.]+)\)$|\/\s*([\d.]+)\)$/)?.slice(1).find(Boolean) ?? 1);
    return opacity * (el.matches('img, video, canvas') ? 1 : alpha) >= 0.5;
  };
  const covered = el => {
    const range = document.createRange();
    range.selectNodeContents(el);
    const lines = [...range.getClientRects()].filter(hasArea);
    if (!lines.length) return false;
    // Only a title outside the first screen is scrolled to, to be hit at all.
    const { scrollX, scrollY } = window;
    const offscreen = lines[0].top < 0 || lines[0].bottom > innerHeight;
    if (offscreen) el.scrollIntoView({ block: 'center', behavior: 'instant' });
    const points = (offscreen ? [...range.getClientRects()].filter(hasArea) : lines)
      .flatMap(line => [0.1, 0.5, 0.9].map(at => [line.left + line.width * at, line.top + line.height / 2]));
    const hidden = points.filter(([x, y]) => {
      const stack = document.elementsFromPoint(x, y);
      const own = stack.findIndex(hit => el.contains(hit));
      return own > 0 && stack.slice(0, own).some(hit => !hit.contains(el) && paints(hit));
    });
    if (offscreen) window.scrollTo({ left: scrollX, top: scrollY, behavior: 'instant' });
    return hidden.length * 2 > points.length;
  };
  let titleCovered = false;
  if (titles.length) {
    const hittable = document.createElement('style');
    hittable.textContent = '* { pointer-events: auto !important; }';
    document.head.append(hittable);
    titleCovered = titles.every(covered);
    hittable.remove();
  }
  // A header in an article heads that entry, not the page. An import can also
  // hold its menu as loose links, so links to two other pages of the site at
  // the top of the page count as a header.
  const topLinks = [...document.querySelectorAll('a[href]')].filter(link => new URL(link.href, location.href).origin === location.origin && box(link)?.top < 200).map(link => address(link.href));
  const header = [...document.querySelectorAll('header, [role="banner"]')].some(el => !el.closest('article') && visible(el)) ||
    new Set(topLinks.filter(link => link !== address(location.href))).size >= 2;
  return {
    title: titles.length,
    header,
    date: entryRegions('.wp-block-post-date', 'time'),
    author: entryRegions('.wp-block-post-author, .wp-block-post-author-name', '[rel="author"]'),
    terms: entryRegions('.wp-block-post-terms', '.cat-links, .tags-links'),
    sidebar: regions('aside, [role="complementary"], [class*="sidebar"]'),
    related: regions('.wp-block-query'),
    comments: regions('.wp-block-comments, .wp-block-post-comments-form, #comments'),
    contentLeft: rect ? rect.left : null,
    contentWidth: rect ? rect.width : null,
    ...(contentColumns.length ? { contentColumns } : {}),
    ...(textEdgeToEdge ? { textEdgeToEdge } : {}),
    ...(headingBeside ? { headingBeside } : {}),
    ...(titleCovered ? { titleCovered } : {}),
    ...(opening ? { openingHeading: true } : {}),
  };
}

// One browser-side orchestration serves both Codebox and the local import loop.
async function runAuthoringParity(endpoint, readLandmarks, compare, compareCluster, archivePresence, dataDependent) {
  const warnings = [];
  const rpc = async (operation, sibling, evidence) => {
    const response = await fetch(endpoint, { method: 'POST', body: JSON.stringify({ operation, sibling, evidence }) });
    if (!response.ok) {
      const body = await response.json().catch(() => null);
      throw new Error(`Authoring parity endpoint failed: ${response.status}${body?.warning ? ` (${body.warning})` : ''}`);
    }
    const result = await response.json();
    if (result?.warning) warnings.push({ operation, text: result.warning });
    return result;
  };
  const frame = document.createElement('iframe');
  frame.style.cssText = 'width:1440px;height:900px;border:0;position:absolute;left:0;top:0';
  document.body.append(frame);
  const read = async item => {
    await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error(`Authoring parity navigation timed out: ${item.url}`)), 120000);
      frame.onload = () => { clearTimeout(timer); resolve(); };
      frame.src = item.url;
    });
    const win = frame.contentWindow;
    await win.document.fonts.ready;
    await new Promise(resolve => win.requestAnimationFrame(() => win.requestAnimationFrame(resolve)));
    const template = win.document.querySelector('meta[name="ssi-authoring-template"]')?.content;
    if (!template) throw new Error(`No served template for ${item.url}`);
    return { template, landmarks: win.eval(`(${readLandmarks.toString()})(${JSON.stringify(item.title)}, ${JSON.stringify(listedPosts)})`) };
  };
  const evidence = [];
  const clusters = new Map();
  let listedPosts = [];
  try {
    const siblings = await rpc('list');
    listedPosts = siblings.posts.filter(({ texts }) => texts?.length).map(({ url, texts }) => ({ url, texts }));
    for (const sibling of [...siblings.posts, ...siblings.terms]) {
      const imported = await read(sibling);
      // A newly authored page cannot enter WordPress's front-page lifecycle,
      // so the static front page (page_on_front) is not an authoring
      // baseline, whichever template file serves it.
      if (!sibling.taxonomy && sibling.front_page) continue;
      const cluster = `${sibling.taxonomy ? `taxonomy:${sibling.taxonomy}` : sibling.type} × ${imported.template}`;
      // WooCommerce serves its shop, cart, checkout and account pages by page
      // ID (woocommerce_*_page_id). A newly authored page cannot enter that
      // lifecycle either, so the page is recorded as not applicable, with
      // its role, instead of being compared with an ordinary page.
      if (!sibling.taxonomy && sibling.woocommerce_page) {
        evidence.push({ cluster, sibling: sibling.url, sibling_template: imported.template, status: 'not_applicable', reason: { woocommerce_page: sibling.woocommerce_page } });
        continue;
      }
      // Every sibling of a cluster is measured; one probe serves the cluster.
      if (!clusters.has(cluster)) clusters.set(cluster, { first: sibling, members: [] });
      clusters.get(cluster).members.push({ sibling: sibling.url, sibling_template: imported.template, landmarks: imported.landmarks });
    }
    for (const [cluster, { first, members }] of clusters) {
      try {
        const probe = await rpc('create', first);
        const authored = await read(probe);
        const ignore = first.taxonomy ? [] : dataDependent[first.type] || [];
        const options = { presence: first.taxonomy ? archivePresence : [], ignore };
        const { index, majority, matched, ...result } = compareCluster(members, authored.landmarks, { ...options, probeTemplate: authored.template });
        const siblings = members.map(member => ({ ...member, ...compare(member.landmarks, authored.landmarks, { ...options, ownTemplate: member.sibling_template !== authored.template }) }));
        evidence.push({ cluster, sibling: members[index].sibling, sibling_template: members[index].sibling_template, probe_template: authored.template,
          landmarks: { imported: members[index].landmarks, new_post: authored.landmarks },
          ...(ignore.length ? { data_dependent: ignore } : {}),
          ...(members.length > 1 ? { siblings, matched, majority } : {}),
          ...result });
      } finally { await rpc('clean'); }
    }
  } finally {
    frame.remove();
    await rpc('clean');
  }
  if (warnings.length) for (const row of evidence) row.probe_warnings = warnings;
  await rpc('record', undefined, evidence);
}

const phpValue = value => `json_decode(base64_decode('${Buffer.from(JSON.stringify(value)).toString('base64')}'), true)`;

export function authoringParityRuntime(token = randomUUID().replaceAll('-', ''), fixtureId = null) {
  if (!/^[a-f0-9]{32}$/.test(token)) throw new Error('Invalid authoring parity token');
  const name = `ssi-authoring-${token}.php`;
  const cleanup = `function ssi_authoring_cleanup() {
    foreach (get_posts(['post_type'=>get_post_types(),'post_status'=>array_keys(get_post_stati()),'numberposts'=>-1,'meta_key'=>'_ssi_authoring_probe','meta_value'=>'${token}']) as $post) { wp_delete_post($post->ID, true); }
    foreach (get_option('ssi_authoring_terms_${token}', []) as $term) { wp_delete_term($term[0], $term[1]); }
    delete_option('ssi_authoring_terms_${token}');
  }`;
  const observer = `<?php
${cleanup}
// Bracket post content so the probe can tell typed content from template
// chrome even when a theme unwraps the core/post-content wrapper.
add_filter('render_block_core/post-content', function($content) {
  return '' === trim((string) $content) ? $content : '<!--ssi-authoring-post-content-->' . $content . '<!--/ssi-authoring-post-content-->';
}, PHP_INT_MAX);
add_filter('template_include', function($path) {
  add_action('wp_head', function() use ($path) {
    global $_wp_current_template_id;
    echo '<meta name="ssi-authoring-template" content="' . esc_attr($_wp_current_template_id ?: basename($path)) . '">';
  });
  return $path;
}, PHP_INT_MAX);
`;
  const endpoint = readFileSync(new URL('./authoring-parity-runtime.php', import.meta.url), 'utf8').replaceAll('SSI_AUTHORING_TOKEN', token);
  return {
    path: `/${name}?token=${token}`,
    stage: `delete_option('ssi_authoring_evidence_${token}'); wp_mkdir_p(WPMU_PLUGIN_DIR); if (false === file_put_contents(WPMU_PLUGIN_DIR . '/${name}', ${phpValue(observer)}) || false === file_put_contents(ABSPATH . '${name}', ${phpValue(endpoint)})) { throw new Exception('Cannot stage authoring parity'); } echo wp_json_encode(['url'=>site_url('/${name}?token=${token}')]);`,
    cleanup: `echo wp_json_encode(['fixture_id'=>${phpValue(fixtureId)},'authoring_parity_evidence'=>get_option('ssi_authoring_evidence_${token}', null)]); delete_option('ssi_authoring_evidence_${token}'); if (!function_exists('ssi_authoring_cleanup')) { ${cleanup} } ssi_authoring_cleanup(); foreach ([ABSPATH . '${name}', WPMU_PLUGIN_DIR . '/${name}'] as $file) { if (is_file($file) && !unlink($file)) { throw new Exception('Cannot remove authoring parity file'); } }`,
  };
}

export function authoringParityExpression(endpoint) {
  return `(async () => { const AUTHORING_LANDMARKS = ${JSON.stringify(AUTHORING_LANDMARKS)}; ${authoringColumns.toString()} const hasColumn = ${hasColumn.toString()}; const compareAuthoringLandmarks = ${compareAuthoringLandmarks.toString()}; await (${runAuthoringParity.toString()})(${JSON.stringify(endpoint)}, ${authoringLandmarks.toString()}, compareAuthoringLandmarks, ${compareAuthoringCluster.toString()}, ${JSON.stringify(ARCHIVE_ITEM_LANDMARKS)}, ${JSON.stringify(DATA_DEPENDENT_LANDMARKS)}); })()`;
}

export async function withAuthoringProbe({ wp, browser }, observe) {
  const runtime = authoringParityRuntime();
  let page;
  let result, evidence;
  try {
    const { url } = JSON.parse(wp('eval', runtime.stage));
    page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await page.goto(url, { waitUntil: 'load', timeout: 120000 });
    result = await observe(page, url);
  } finally {
    try { await page?.close(); } finally {
      evidence = JSON.parse(wp('eval', runtime.cleanup)).authoring_parity_evidence;
    }
  }
  return { result, evidence };
}

export async function collectAuthoringParity({ wp, browser }) {
  const { evidence } = await withAuthoringProbe({ wp, browser }, (page, url) => page.evaluate(authoringParityExpression(url)));
  return evidence;
}
