// What a developer building the site by hand would get right beyond parity and
// editability: few layout wrappers, shallow nesting, and design tokens from the
// theme rather than literal values on blocks.
//
// The thresholds sit just past what developer-built block themes do
// (calibrate.mjs over Twenty Twenty-Five, Twenty Twenty-Four, Ollie and Frost:
// 76 full-page layouts of 25 or more blocks). Across them, groups per content
// block reach 1.07, depth reaches 10, and literal style values are 1-6% of a
// theme's style values. A repeated structure is not a defect: developer pages
// repeat cards inserted from one pattern too, so it stays an advisory.
//
// CSS a theme loads on a rendered page, beyond theme.json and core block
// styles, is 1.5-36 KB across Twenty Twenty-Three to Twenty Twenty-Five, Frost,
// Spiel, Raft, Spectra One, Ollie, Blockbase and Bricksy, and 85 KB for
// Extendable: a developer expresses the design in theme.json and blocks.
//
// Performance limits sit just past the frozen corpus (calibrate.mjs --corpus).
// Across 63 routes of agency, bizcasual, bolt-lumen, sdnunca, base44-imb and
// lovable-apex, an imported page weighs 0.8-2.11 times its captured source page
// (p50 1.18, p90 1.43).
//
// Import wall time and peak memory are the hosted importer's limits (#3825): a
// site that takes longer or a run that peaks higher fails there, whatever its
// per-page average. Page compile time is a stricter product target (#4028).
export const QUALITY = {
  min_blocks: 25, groups_per_leaf: 1.1, depth: 10, literal_share: 0.1, theme_css_kb: 90, unowned_style_share: 0.1, page_weight_ratio: 2.5,
  // The hosted deadline is one hour; Lab Studio PHP runs slower per core, so 50 minutes is conservative.
  import_wall_ms: 50 * 60_000,
  // The product target for one page's compile, below the hosted importer's 60 s
  // per-request budget. Compared with the page's CPU time when the run records
  // it, so a busy host does not fail it (#4197). The corpus CPU-ms-per-page ratchet (#3969) keeps every
  // gain; this limit keeps compile-speed fixes flowing until the target is met.
  page_compile_ms: 10_000,
  // A hosted import process past 1 GiB runs out of memory.
  peak_memory_bytes: 1024 ** 3,
  // One compose or materialize step past five minutes takes a tenth of the import budget: one bounded fix each.
  compose_step_ms: 300_000,
};

// The stylesheets a rendered page loads, as `{ href, id, source, runtime, bytes }`:
// a theme stylesheet file or a non-core inline <style> counts toward the
// theme's CSS. Global Styles (theme.json), core block CSS and plugin
// stylesheets do not, however WordPress delivers them: it inlines small files
// and names each one's URL in a sourceURL comment (`source`), and the packages
// it ships insert their components' styles from script (`runtime`). An inline
// style that names no file stays counted: nothing proves it is not the theme's.
const CORE_STYLE = /^(global-styles|core-|wp-|classic-theme|block-style-variation|admin-bar|dashicons)/;
const THEME_FILE = '/wp-content/themes/';
const isThemeSheet = ({ href, id, source, runtime }) => {
  const file = href || source;
  return file ? file.includes(THEME_FILE) : !runtime && !CORE_STYLE.test(id || '');
};
export const themeSheets = (sheets) => sheets.filter(isThemeSheet);
// The file an inline <style> was inlined from; WordPress writes the style's
// handle there instead when it has no single file.
export const inlinedSource = (css, base) => {
  const file = css.match(/\/\*# sourceURL=(\S+) \*\/\s*$/)?.[1];
  return file?.includes('/') && URL.canParse(file, base) ? { source: new URL(file, base).href } : {};
};
export function themeCss(sheets, provenance) {
  const theme = themeSheets(sheets);
  const label = ({ href, id }) => href ? new URL(href).pathname : `<style id="${id || ''}">`;
  const evidence = { kb: +(theme.reduce((n, s) => n + s.bytes, 0) / 1024).toFixed(1), largest: theme.sort((a, b) => b.bytes - a.bytes).slice(0, 5).map((s) => ({ source: label(s), kb: +(s.bytes / 1024).toFixed(1) })) };
  if (!provenance) return evidence;
  const counted = new Set(theme);
  return { ...evidence, sheets: sheets.map((s) => ({
    source: label(s), bytes: s.bytes, counted: counted.has(s),
    ...((s.href || s.source) && provenance(s.href || s.source) || { producer: 'unknown', origin: null }),
  })) };
}
//
// `blocks` is the flat list editor.mjs's walk records: document order, depth
// starting at 1, and a `parent` index into the same array.

// Groups outnumbering the content they hold, or wrapping a single child, are
// structure an editor has to click through without it meaning anything.
export function wrapperWeight(blocks) {
  const children = new Map();
  blocks.forEach((b) => children.set(b.parent, (children.get(b.parent) || 0) + 1));
  const groups = blocks.map((b, i) => i).filter((i) => blocks[i].name === 'core/group');
  const leaves = blocks.filter((b, i) => !children.has(i)).length;
  return { groups: groups.length, leaves, single_child_groups: groups.filter((i) => children.get(i) === 1).length, heavy: blocks.length >= QUALITY.min_blocks && groups.length > QUALITY.groups_per_leaf * leaves };
}

// The same block tree, three blocks or larger, appearing three or more times on
// a page: a card or row a developer would build once as a pattern or a query
// loop. Only the outermost repeated tree is reported, not its repeated parts.
export function repeatedStructures(blocks, min = 3) {
  const kids = blocks.map(() => []);
  blocks.forEach((b, i) => { if (b.parent >= 0) kids[b.parent].push(i); });
  const shape = [];
  for (let i = blocks.length - 1; i >= 0; i--) {
    shape[i] = { tree: `${blocks[i].name.replace(/^core\//, '')}${kids[i].length ? `(${kids[i].map((k) => shape[k].tree).join(',')})` : ''}`, size: 1 + kids[i].reduce((n, k) => n + shape[k].size, 0) };
  }
  const count = new Map();
  shape.forEach(({ tree, size }) => { if (size >= 3) count.set(tree, (count.get(tree) || 0) + 1); });
  const repeated = new Set([...count].filter(([, n]) => n >= min).map(([tree]) => tree));
  return [...repeated]
    .filter((tree) => shape.some((s, i) => s.tree === tree && !(blocks[i].parent >= 0 && repeated.has(shape[blocks[i].parent].tree))))
    .map((tree) => ({ tree, count: count.get(tree), blocks: shape.find((s) => s.tree === tree).size }));
}

// Colors and font settings on blocks: a preset slug or `var:preset|` reference
// follows the theme when Global Styles change; a literal value does not. A
// CSS-wide keyword such as `inherit` is not a design value either way. A custom
// color follows the theme only when `theme` (its theme.json) computes it from a
// palette preset; one with a fixed value, or none, is a literal.
// calibrate.mjs measures developer themes with it; an import's share is
// measured once, by the plugin scorecard's design_tokens check, against
// QUALITY.literal_share.
const PRESET_ATTRIBUTES = new Set(['textColor', 'backgroundColor', 'gradient', 'borderColor', 'fontSize', 'fontFamily']);
const KEYWORDS = new Set(['inherit', 'initial', 'unset', 'revert', 'currentcolor', 'transparent']);
const TOKEN_PATH = /^style\.(?:.*\.)?(?:color\.[a-zA-Z]+|border\.color|typography\.font(?:Size|Family))$/;
export function styleTokens(markup, theme = {}) {
  const derived = new Set(Object.entries(theme.settings?.custom?.color || {})
    .filter(([, value]) => typeof value === 'string' && value.includes('var(--wp--preset--color--'))
    .map(([slug]) => `var(--wp--custom--color--${slug})`));
  let presets = 0;
  const literals = new Map();
  for (const [, json] of markup.matchAll(/<!-- wp:[a-z0-9/-]+ (\{[^]*?\}) \/?-->/g)) {
    let attributes;
    try { attributes = JSON.parse(json); } catch { continue; }
    for (const key of Object.keys(attributes)) if (PRESET_ATTRIBUTES.has(key)) presets++;
    const walk = (value, path) => {
      if (value && typeof value === 'object') { for (const [key, child] of Object.entries(value)) walk(child, `${path}.${key}`); return; }
      if (typeof value !== 'string' || !TOKEN_PATH.test(path)) return;
      if (KEYWORDS.has(value.trim().toLowerCase())) return;
      if (/^var:preset\||var\(--wp--preset--/.test(value) || derived.has(value.trim())) presets++;
      else literals.set(value, (literals.get(value) || 0) + 1);
    };
    walk(attributes.style, 'style');
  }
  const literal = [...literals.values()].reduce((n, c) => n + c, 0);
  return { presets, literal, share: +(literal / Math.max(1, presets + literal)).toFixed(2), values: [...literals].sort((a, b) => b[1] - a[1]).slice(0, 10).map(([value, count]) => ({ value, count })) };
}
