import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { parse } from '@wordpress/block-serialization-default-parser';
import { parseFragment } from 'parse5';

// Match the packet's classification: PHP converts the 404 file key to an
// integer, which does not match the scorecard's strict string comparison.
const standard = new Set('index front-page home page single singular archive author category tag taxonomy date search attachment'.split(' '));
const references = new Set(['core/template-part', 'core/pattern', 'core/block', 'core/post-content']);
const containers = new Set(['core/group', 'core/columns', 'core/column']);
const escapes = { '\\\\': '\\u005c', '--': '\\u002d\\u002d', '<': '\\u003c', '>': '\\u003e', '&': '\\u0026', '\\"': '\\u0022' };

// As the scorecard's shows_content(): text, media, a control, an image or a
// block the server renders.
const showsHtml = (html) => /<(?:img|svg|picture|video|audio|canvas|iframe|embed|object|input|select|textarea|button|hr)\b|url\(/i.test(html)
  || /[^\s\p{Z}\p{Cf}]/u.test(html.replace(/<[^>]*>/g, '').replace(/&(?:nbsp|zwnj|zwj|shy|ensp|emsp|thinsp|#0*(?:160|173|820[0-7]|65279)|#x0*(?:a0|ad|200[0-f]|feff));/gi, ''));

function describe(block) {
  const name = block.blockName;
  const attrs = block.attrs ?? {};
  const children = block.innerBlocks.map(describe);
  let next = 0;
  const body = block.innerContent.map((part) => part ?? children[next++].markup).join('');
  const delimiter = name?.replace(/^core\//, '');
  const settings = Object.keys(attrs).length ? `${JSON.stringify(attrs).replace(/\\\\|--|[<>&]|\\"/g, (match) => escapes[match])} ` : '';
  // Match WordPress's comment delimiters, including the empty-content form.
  let markup = body;
  if (name) markup = !body || body === '0' ? `<!-- wp:${delimiter} ${settings}/-->` : `<!-- wp:${delimiter} ${settings}-->${body}<!-- /wp:${delimiter} -->`;
  let nextHtml = 0;
  const html = block.innerContent.map((part) => part ?? children[nextHtml++].html).join('');
  const rendered = Boolean(name) && !children.length && !block.innerContent.join('').trim();
  const isRendered = rendered || children.some((child) => child.isRendered);
  const hasContent = name === 'core/post-content' || children.some((child) => child.hasContent);
  const shareable = name && !references.has(name) && (settings || children.length || block.innerHTML.trim())
    && (isRendered || showsHtml(html))
    && !(containers.has(name) && hasContent);
  const hasInheritedQuery = (name === 'core/query' && attrs.query?.inherit === true)
    || children.some((child) => child.hasInheritedQuery);
  return { name, markup, html, children, isRendered, hasContent, shareable, hasInheritedQuery, shape: [name, attrs.layout?.type ?? '', attrs.tagName ?? '', children.filter((b) => b.name).map((b) => b.shape)] };
}

// A saved RichText mark can be a hidden target for projected CSS rather than
// editable frame content. Require the engine marker and a hidden carrier, not
// merely hidden markup (which might be a control or a responsive element).
function onlyHiddenRichTextCarriers(block) {
  if (block.name !== 'core/paragraph' || block.children.length || !block.html.includes('--blocks-engine-richtext-marker')) return false;
  const content = (node) => node.childNodes.filter((child) => child.nodeName !== '#text' || /[^\s\p{Z}\p{Cf}]/u.test(child.value));
  const roots = content(parseFragment(block.html));
  if (roots.length !== 1 || roots[0].tagName !== 'p') return false;
  const [paragraph] = roots;
  const marks = content(paragraph);
  // EngineSupportCss gives this generated paragraph class display:none!important.
  const hiddenParagraph = paragraph.attrs.some(({ name, value }) => name === 'class'
    && value.split(/\s+/).includes('blocks-engine-hidden-richtext-marker'));
  return marks.length > 0 && marks.every((mark) => {
    if (mark.tagName !== 'mark' || mark.childNodes.some((child) => child.nodeName !== '#text')) return false;
    if (mark.attrs.some(({ name, value }) => name !== 'style' && name !== 'class' && !(name === 'role' && value === 'none'))) return false;
    const style = mark.attrs.find(({ name }) => name === 'style')?.value ?? '';
    // Do not split ambiguous CSS (e.g. semicolons in strings or functions).
    if (/[\\'"(){}\[\]]|\/\*/.test(style)) return false;
    const declarations = style.split(';').map((value) => value.trim());
    const display = declarations.filter((value) => /^(?:all|display)\s*:/i.test(value));
    return declarations.some((value) => /^--blocks-engine-richtext-marker\s*:\s*blocks-engine-richtext-[a-f0-9]+-\d+$/.test(value))
      && (hiddenParagraph || (display.length === 1 && /^display\s*:\s*none\s*(?:!\s*important)?$/i.test(display[0])));
  });
}

function collect(block, slug, chunks, corrected) {
  if (!block.name) return;
  // An inherited Query Loop is part of the archive's listing, not standalone
  // chrome. Keep it and its enclosing layout in the template, still visiting
  // siblings to find markup that can be shared independently.
  // Keep the raw count intact so it still has to match the saved scorecard.
  if (block.shareable && !(corrected && (block.hasInheritedQuery || onlyHiddenRichTextCarriers(block)))) {
    if (!chunks.has(block.markup)) chunks.set(block.markup, { block, owners: new Set(), bytes: Buffer.byteLength(block.markup) });
    chunks.get(block.markup).owners.add(slug);
  }
  // A self-contained Query Loop can be shared as a unit. Its post template,
  // pagination, empty state and their children need the surrounding query.
  if (!corrected || block.name !== 'core/query') for (const child of block.children) collect(child, slug, chunks, corrected);
}

// Model an unwrapped shared frame part using the engine's reference format.
const referenceBytes = Buffer.byteLength('<!-- wp:template-part {"slug":"frame-chrome-2","tagName":"div","className":"blocks-engine-shell-transport"} /-->');

function repeatedBytes(chunks, referenceCost = 0) {
  let bytes = 0;
  const covered = new Map();
  const cover = (block, owners) => {
    if (!covered.has(block.markup)) covered.set(block.markup, new Set());
    for (const owner of owners) covered.get(block.markup).add(owner);
    for (const child of block.children) cover(child, owners);
  };
  // Count largest repeated subtrees first and don't charge their descendants again.
  for (const chunk of [...chunks.values()].filter(({ owners }) => owners.size > 1)
    .sort((a, b) => b.bytes - a.bytes || Buffer.compare(Buffer.from(a.block.markup), Buffer.from(b.block.markup)))) {
    const remaining = [...chunk.owners].filter((owner) => !covered.get(chunk.block.markup)?.has(owner));
    if (remaining.length < 2) continue;
    const repeated = chunk.bytes * (remaining.length - 1);
    // Extraction stores one copy and adds one reference per owner. Require
    // another reference's worth of savings to allow for final class renaming.
    if (repeated <= (remaining.length + 1) * referenceCost) continue;
    bytes += repeated;
    cover(chunk.block, remaining);
  }
  return bytes;
}

// The scorecard decides with WordPress's block registry and template hierarchy
// which copies in a default template only show the current item. It lists them
// by template and MD5 of the block; take its word rather than decide it twice.
function dropCurrentItemCopies(chunks, copies) {
  const dropped = Object.entries(copies ?? {}).map(([slug, digests]) => [slug, new Set(digests)]);
  if (!dropped.length) return;
  for (const [markup, { owners }] of chunks) {
    const digest = crypto.createHash('md5').update(markup).digest('hex');
    for (const [slug, digests] of dropped) if (digests.has(digest)) owners.delete(slug);
  }
}

function* templateFiles(dir, prefix = '') {
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const file = path.join(dir, entry.name);
    const relative = `${prefix}${entry.name}`;
    if (entry.isDirectory()) yield* templateFiles(file, `${relative}/`);
    else if (entry.isFile() && entry.name.endsWith('.html')) yield [relative.slice(0, -5), fs.readFileSync(file, 'utf8')];
  }
}

// Recheck a failed scorecard packet using the generated theme in the served
// import. If those files are unavailable or don't reproduce the packet's raw
// counts, keep the report's measurement rather than clearing it on weaker evidence.
export function remeasureTemplateEconomy(site, slug, measured, threshold) {
  if (!site || typeof slug !== 'string' || !/^[\w-]+$/.test(slug)) return null;
  try {
    const root = fs.realpathSync(site);
    const dir = fs.realpathSync(path.join(root, 'wp-content', 'themes', slug, 'templates'));
    if (!dir.startsWith(`${root}${path.sep}`)) return null;
    const shapes = new Set(), customShapes = new Set(), variants = new Set();
    const oldChunks = new Map(), shareableChunks = new Map();
    let custom = 0;
    for (const [name, source] of templateFiles(dir)) {
      const blocks = parse(source).map(describe);
      const shape = JSON.stringify(blocks.filter((block) => block.name).map((block) => block.shape));
      shapes.add(shape);
      if (!standard.has(name)) {
        custom++;
        customShapes.add(shape);
        // Shape alone cannot establish equivalence: keep saved content, block
        // settings (including queries), and the referenced frame parts.
        variants.add(JSON.stringify(blocks.filter((block) => block.name || block.markup.trim()).map((block) => block.markup)));
      }
      for (const block of blocks) {
        collect(block, name, oldChunks, false);
        collect(block, name, shareableChunks, true);
      }
    }
    const { current_item_copies: currentItemCopies, ...counts } = measured ?? {};
    for (const chunks of [oldChunks, shareableChunks]) dropCurrentItemCopies(chunks, currentItemCopies);
    if (custom !== measured?.custom_template_count || shapes.size !== measured?.distinct_template_structures
      || customShapes.size !== measured?.distinct_custom_template_structures || customShapes.size !== threshold?.custom_templates_max
      || repeatedBytes(oldChunks) !== measured?.repeated_block_markup_bytes || threshold?.repeated_block_markup_bytes_max !== 0) return null;
    return {
      measured: { ...counts, repeated_block_markup_bytes: repeatedBytes(shareableChunks, referenceBytes) },
      pass_threshold: { ...threshold, custom_templates_max: variants.size },
    };
  } catch (error) {
    if (error.code === 'ENOENT' || error.code === 'EACCES' || error.code === 'ENOTDIR') return null;
    throw error;
  }
}
