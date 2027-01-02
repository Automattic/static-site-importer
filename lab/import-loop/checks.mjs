// One check implementation for live evaluation and candidate acceptance.
import { createHash } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'parse5';
import { editorPages } from './editor.mjs';
import { authoringListing, authoringParity, frontPageOnly } from './authoring-parity.mjs';
import { LISTING_CHECK } from './listing-new-post.mjs';
import { authoringNotJudged, authoringParityFindings, inAuthoringScope, notApplicable, onAuthoringRoute } from '../../lib/authoring-parity.mjs';
import { blockShape, blockSubject } from './shape.mjs';
import { coreHtmlFindings } from './core-html.mjs';
import { compareImports, excess, measurementOf, parityClassReports, progressSummary, sameView } from './progress.mjs';
import { wrapperWeight, repeatedStructures, QUALITY } from './quality.mjs';
import { canonicalSiteUrl, findingSignature, routeDocument } from './lib.mjs';
import { importedSourceRoutes, mediaLibraryFindings, pageIdentityFindings, receiptRoute, siteIdentityFindings, sitePlanPages, sourceKey, wordpressSnapshot } from './site-metadata.mjs';
import { wordpressRunner } from './wordpress.mjs';
import { captureProvenance } from './provenance.mjs';
import { captureDir } from './capture-dir.mjs';
import { readCaptureHtml } from './capture-includes.mjs';
import { importTimeFindings, pageWeightFindings } from './performance.mjs';
import { purchaseFlow, purchaseFlowFinding } from './commerce.mjs';
import { capturedPopupsFindings } from './captured-popups.mjs';
import { capturedTabsFindings } from './captured-tabs.mjs';
import { deadControlsFindings } from './dead-controls.mjs';
import { sourcePlatformFindings } from './source-platform.mjs';
import { remeasureTemplateEconomy } from './template-economy.mjs';

import { importedUploadMode, isUploadCapture, UPLOAD_DATE } from './upload.mjs';
import { SOURCE_UNOBSERVED, WIDTHS, compareInvocation, visualCells } from './visual.mjs';
import { logSourceObservations, sourceObservationsDir, sourceObservationsFor } from './source-observations.mjs';
import { assertClientBrowser, clientCommand, forCapture, installChromium, installClient, rethrowMissingBrowser } from './playwright.mjs';
import { fixedViewports, servedCandidates, withCandidateRoutes } from './candidate-routes.mjs';
import { loginFormRoutes } from './login-form.mjs';
import { whileServed } from './studio.mjs';
import { editorBreakageFindings, editorVisual, exactVisual, openStateVisual } from './exact-match.mjs';
import { CHECK as PER_DEVICE, contentStoredPerDevice } from './per-device-content.mjs';
import { solvedResult, solvedSummary } from './solved.mjs';
import { liveSource } from './live-source.mjs';
import { inheritRoutes, routeOf, servedDigests as routeDigests } from './changed-routes.mjs';
import { renderedDigests as renderRoutes } from './rendered-digests.mjs';
import { fileDigest } from './evaluation-cache.mjs';
export { WIDTHS } from './visual.mjs';
const compareClient = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));
const slugStem = (slug) => slug.replace(/-[0-9a-f]{64}$/, '');
const advisory = new Set(['restyle_coverage_low', 'quality_status', 'block_repeated_structure', 'capture_routes_uncompared', 'capture_routes_absent', 'capture_interactions_incomplete', 'non_core_block_no_core_equivalent', 'source_fixed_viewport',
  // Structure the engine keeps from the source's own boxes. Folding it further
  // is engine-wide work, not a per-site defect: measured and reported on every
  // pass, and a blocker again once the engine reaches these limits.
  'block_nesting_deep', 'block_wrapper_heavy', 'editor_list_view']);

// The plugin's block theme scorecard measures the theme's static properties
// (Static_Site_Importer_Block_Theme_Scorecard); the loop decides. Each failing
// check is a finding `theme_scorecard_<check>`, owned by the layer the
// scorecard routes it to. A failing check is a blocker, except these, whose
// thresholds are provisional and noisy:
export const SCORECARD_ADVISORY = {
  // Its block count, raw HTML and depth limits restate the loop's own editor
  // checks.
  content_quality: 'restates the editor checks',
  // A provisional 3x ratio of shipped theme CSS to source CSS; the loop's
  // calibrated per-route theme_css_weight measures the CSS a route loads.
  proportionate_assets: 'provisional shipped-CSS ratio; theme_css_weight measures loaded CSS',
  // Limits from developer-built themes that most imports are far past: the
  // engine keeps one preset per source color and size. Reported on every pass.
  design_scale: 'one preset per source color and size is an engine-wide design choice, not a per-site defect',
  // Every engine marker, role and layout class in block content counts against
  // a limit of 0, and the engine's class vocabulary is one architectural change
  // (blocks-engine#7613), not a per-site fix: every corpus site but bizcasual
  // fails it. Measured and reported on every pass; a blocker again once that lands.
  class_naming: 'engine class vocabulary is one architectural change (blocks-engine#7613), not a per-site fix',
};
for (const check of Object.keys(SCORECARD_ADVISORY)) advisory.add(`theme_scorecard_${check}`);
export const severityOf = (check) => (advisory.has(check) ? 'advisory' : 'blocker');
const SCORECARD_OWNERS = { 'static-site-importer': 'static-site-importer', 'blocks-engine/php-transformer': 'blocks-engine' };

// What a measure lists: a number, a list's entries, or the entries of every
// list in a map (`{ route: [part, …] }`).
const listed = (actual) => (actual !== null && typeof actual === 'object' ? Object.values(actual).reduce((sum, entry) => sum + (Array.isArray(entry) ? entry.length : 1), 0) : actual);
// How far a check's measures sit past its thresholds (`<measure>_max` or
// `<measure>_min` beside a numeric `<measure>`, or a bare `<measure>: 0` for one
// that must be empty), as the loop's generic `evidence.measure`: a fix that only
// shrinks the excess (76 opaque classes to 44, or 13 pages with their own header
// to none, still failing) is incremental progress, not an unchanged blocker.
const scorecardMeasure = (measured, threshold) => {
  let value = 0, compared = 0;
  for (const [key, bound] of Object.entries(threshold || {})) {
    const [, name, side] = key.match(/^(.+)_(max|min)$/) || [, key, 'max'];
    const bare = name === key;
    if (bare && bound !== 0) continue;
    const actual = bare ? listed(measured?.[name]) : measured?.[name];
    if (typeof actual !== 'number' || typeof bound !== 'number') continue;
    compared++;
    value += Math.max(0, side === 'max' ? actual - bound : bound - actual);
  }
  return compared ? { value, limit: 0 } : null;
};

// Input types no core block holds faithfully: Blocks Engine keeps its generated
// `<ns>/authored-input` for them by policy (blocks-engine#6168, #6354), so they
// are reported as the advisory `non_core_block_no_core_equivalent`. A text-like
// field (text, email, search, tel, url, number, password or no type) lowers to
// core, so one left as authored-input is still a `non_core_block` blocker.
const NO_CORE_INPUT_TYPES = new Set(['checkbox', 'radio', 'date', 'time', 'datetime-local', 'month', 'week', 'color', 'range', 'file']);
const keptInput = (b, slug) => slug === 'authored-input' && NO_CORE_INPUT_TYPES.has(String(b.inputType || '').toLowerCase());

// Core has no block that pages through slides, so a carousel a visitor can page
// is advisory. One that shows every slide at once, or that nothing moves, is a
// row of content core blocks hold: it still blocks, as does one whose paging
// the editor walk did not record.
const CAROUSEL = 'authored-carousel';
const keptCarousel = (b, slug) => slug === CAROUSEL && b.carousel?.operable === true && b.carousel.slides > b.carousel.visible;

// A source select the importer wired to a product listing's query parameter
// (staticSiteImporterListingControl) sorts or filters it. Core has no such block,
// and WooCommerce unregisters `woocommerce/catalog-sorting` in the page editor,
// so a wired select is advisory. One wired to nothing does nothing and still blocks.
const LISTING_SELECT = 'authored-select';
const keptSelect = (b, slug) => slug === LISTING_SELECT && typeof b.listingParam === 'string' && b.listingParam !== '';

// core/button's label is text, so it cannot hold a button that is only an icon
// and copies the page address, prints or plays media (Blocks Engine's
// `buttonAction`). A labelled button, one without an action, and one the editor
// finds invalid still block.
const ACTION_BUTTON = 'copy-to-clipboard';
const ICON_ACTIONS = new Set(['copy-page-address', 'print', 'play-media']);
const keptAction = (b, slug) => slug === ACTION_BUTTON && b.valid === true && ICON_ACTIONS.has(b.iconAction);

// The parts of Blocks Engine's in-page collection filter
// (CollectionFilterBlockGenerator): core has no block that filters or searches
// the items already on a page, so a filter and its parts are advisory too. A
// part outside a `collection-filter` controls nothing and still blocks.
const COLLECTION_FILTER = 'collection-filter';
const COLLECTION_FILTER_PARTS = new Set(['field', 'choice', 'choices', 'empty', 'status'].map((part) => `${COLLECTION_FILTER}-${part}`));

// Core's Description List block is merged but experimental and in no WordPress
// release (WordPress/gutenberg#81728, stabilization in #88912), so the generated
// editable `description-list` is advisory (blocks-engine#8432). Make it a
// blocker again when a WordPress release ships the core block.
const DESCRIPTION_LIST = 'description-list';
const generatedSlug = (b) => (/^(ssi-[a-z0-9-]+|custom)\//.test(b.name) ? slugStem(b.name.split('/').pop()) : null);
const keptFilter = (b, slug, blocks) => {
  if (slug === COLLECTION_FILTER) return true;
  if (!COLLECTION_FILTER_PARTS.has(slug)) return false;
  for (let up = blocks[b.parent]; up; up = blocks[up.parent]) if (generatedSlug(up) === COLLECTION_FILTER) return true;
  return false;
};

// A route's generated (non-core) block findings from the editor's block walk,
// skipping slugs already reported as raw HTML companion blocks.
export function nonCoreBlockFindings(blocks, rawSlugs = new Set()) {
  const findings = [];
  const generated = blocks.map((b) => ({ b, slug: generatedSlug(b) })).filter(({ slug }) => slug !== null && !rawSlugs.has(slug));
  const blocking = new Map();
  const kept = new Map();
  const filter = new Map();
  let carousels = 0;
  let descriptionLists = 0;
  const selects = new Map();
  const actions = new Map();
  for (const { b, slug } of generated) {
    if (keptInput(b, slug)) {
      const type = String(b.inputType).toLowerCase();
      kept.set(type, (kept.get(type) || 0) + 1);
      continue;
    }
    if (keptCarousel(b, slug)) {
      carousels++;
      continue;
    }
    if (slug === DESCRIPTION_LIST) {
      descriptionLists++;
      continue;
    }
    if (keptSelect(b, slug)) {
      selects.set(b.listingParam, (selects.get(b.listingParam) || 0) + 1);
      continue;
    }
    if (keptAction(b, slug)) {
      actions.set(b.iconAction, (actions.get(b.iconAction) || 0) + 1);
      continue;
    }
    if (keptFilter(b, slug, blocks)) {
      filter.set(slug, (filter.get(slug) || 0) + 1);
      continue;
    }
    const subject = blockSubject(slug, blockShape(b));
    blocking.set(subject, (blocking.get(subject) || 0) + 1);
  }
  for (const [subject, count] of blocking) findings.push({ stage: 'editability', check: 'non_core_block', measurement: 'editor', owner_repo: 'blocks-engine', subject, evidence: { count, of: blocks.length } });
  if (kept.size) findings.push({ stage: 'editability', check: 'non_core_block_no_core_equivalent', measurement: 'editor', owner_repo: 'blocks-engine', subject: 'authored-input', evidence: { count: [...kept.values()].reduce((n, c) => n + c, 0), of: blocks.length, types: Object.fromEntries(kept) } });
  if (carousels) findings.push({ stage: 'editability', check: 'non_core_block_no_core_equivalent', measurement: 'editor', owner_repo: 'blocks-engine', subject: CAROUSEL, evidence: { count: carousels, of: blocks.length } });
  if (descriptionLists) findings.push({ stage: 'editability', check: 'non_core_block_no_core_equivalent', measurement: 'editor', owner_repo: 'blocks-engine', subject: DESCRIPTION_LIST, evidence: { count: descriptionLists, of: blocks.length } });
  if (selects.size) findings.push({ stage: 'editability', check: 'non_core_block_no_core_equivalent', measurement: 'editor', owner_repo: 'blocks-engine', subject: LISTING_SELECT, evidence: { count: [...selects.values()].reduce((n, c) => n + c, 0), of: blocks.length, params: Object.fromEntries(selects) } });
  if (actions.size) findings.push({ stage: 'editability', check: 'non_core_block_no_core_equivalent', measurement: 'editor', owner_repo: 'blocks-engine', subject: ACTION_BUTTON, evidence: { count: [...actions.values()].reduce((n, c) => n + c, 0), of: blocks.length, actions: Object.fromEntries(actions) } });
  if (filter.size) findings.push({ stage: 'editability', check: 'non_core_block_no_core_equivalent', measurement: 'editor', owner_repo: 'blocks-engine', subject: COLLECTION_FILTER, evidence: { count: [...filter.values()].reduce((n, c) => n + c, 0), of: blocks.length, parts: Object.fromEntries(filter) } });
  return findings;
}

// Invalid blocks in the template and template parts around the measured
// pages (editor.mjs's `templateBlocks`). The owner sees and edits them in
// the page editor's template preview and the Site Editor, where an invalid
// block shows "Attempt recovery" just as in post content. A part is one
// document however many routes show it: each occurrence names it
// (`parts/header.html`, `templates/front-page.html`) with no route, so the
// signature and count stay stable as routes come and go.
export function templateInvalidBlockFindings(pages) {
  const documents = new Map();
  for (const { route, templateBlocks = [] } of pages) {
    for (const document of new Set(templateBlocks.map((b) => b.document))) {
      if (!documents.has(document)) documents.set(document, { routes: [], blocks: templateBlocks.filter((b) => b.document === document) });
      documents.get(document).routes.push(route);
    }
  }
  const findings = [];
  for (const [document, { routes, blocks }] of documents) {
    const invalid = new Map();
    for (const b of blocks) if (!b.valid) invalid.set(b.name, (invalid.get(b.name) || 0) + 1);
    for (const [name, count] of invalid) findings.push({ stage: 'editability', check: 'editor_invalid_block', measurement: 'editor', owner_repo: 'blocks-engine', subject: name, evidence: { count, document, routes } });
  }
  return findings;
}

// A route's structural editability findings from the editor's block walk.
// Each records `evidence.measure` ({ value, limit }) beside its counts, so a
// fix that only lowers the depth or the wrapper ratio, with the route still
// failing, scores as progress (#3689): block_nesting_deep measures the max
// depth against QUALITY.depth, block_wrapper_heavy groups per leaf against
// QUALITY.groups_per_leaf.
//
// Depth leaves out the levels a block type requires (`required`, editor.mjs):
// core Tabs is one choice, though its panels cannot sit less than two levels
// inside it. A column still counts: columns are a layout the import chose.
export function blockStructureFindings(blocks) {
  const findings = [];
  const levels = [];
  for (const b of blocks) levels.push((levels[b.parent] ?? 0) + (b.required && b.name !== 'core/column' ? 0 : 1));
  const depth = Math.max(0, ...levels);
  if (depth > QUALITY.depth) findings.push({ stage: 'editability', check: 'block_nesting_deep', measurement: 'editor', owner_repo: 'blocks-engine', subject: 'block_depth', evidence: { depth, block_depth: Math.max(...blocks.map((b) => b.depth)), threshold: QUALITY.depth, measure: { value: depth, limit: QUALITY.depth } } });
  const weight = wrapperWeight(blocks);
  if (weight.heavy) findings.push({ stage: 'editability', check: 'block_wrapper_heavy', measurement: 'editor', owner_repo: 'blocks-engine', subject: 'block_wrappers', evidence: { ...weight, threshold: QUALITY.groups_per_leaf, measure: { value: weight.groups / Math.max(1, weight.leaves), limit: QUALITY.groups_per_leaf } } });
  return findings;
}

// The import report writes one finding packet per failing scorecard check
// (`finding_packets.packets[]`, type `block_theme_scorecard_check`); the
// check name is the packet's reason code after `block_theme_scorecard_`.
export const scorecardFindings = (importReport, site) => (importReport?.finding_packets?.packets || [])
  .filter((packet) => packet?.type === 'block_theme_scorecard_check')
  .flatMap((packet) => {
    const check = String(packet.observed?.reason_code || '').replace(/^block_theme_scorecard_/, '');
    let measured = packet.observed?.measured ?? null, pass_threshold = packet.expected?.pass_threshold ?? null;
    const corrected = check === 'template_economy' && remeasureTemplateEconomy(site, importReport.source_of_truth?.generated_theme?.slug, measured, pass_threshold);
    if (corrected) ({ measured, pass_threshold } = corrected);
    // The report's custom_templates_max bounds custom_template_count, not a
    // field named custom_templates. Keep the legacy measure for unverified packets.
    const measure = scorecardMeasure(corrected ? { ...measured, custom_templates: measured.custom_template_count } : measured, pass_threshold);
    if (corrected && measure?.value === 0) return [];
    return [{ stage: 'theme', check: `theme_scorecard_${check}`, owner_repo: SCORECARD_OWNERS[packet.owner] || packet.owner || 'blocks-engine', subject: check, evidence: { measured, pass_threshold, ...(measure ? { measure } : {}) } }];
  });

// The commerce scorecard (Static_Site_Importer_Commerce_Scorecard, in the
// WooCommerce module) writes one finding packet per failing check, type
// `commerce_scorecard_check`; each is a finding `commerce_scorecard_<check>`
// owned by SSI, which writes the store. Every commerce check is a blocker;
// operator_readiness (store setup, not import quality) is advisory.
export const commerceScorecardFindings = (importReport) => (importReport?.finding_packets?.packets || [])
  .filter((packet) => packet?.type === 'commerce_scorecard_check')
  .map((packet) => {
    const check = String(packet.observed?.reason_code || '').replace(/^commerce_scorecard_/, '');
    const measured = packet.observed?.measured ?? null, pass_threshold = packet.expected?.pass_threshold ?? null;
    const measure = scorecardMeasure(measured, pass_threshold);
    return { stage: 'commerce', check: `commerce_scorecard_${check}`, owner_repo: SCORECARD_OWNERS[packet.owner] || packet.owner || 'static-site-importer', subject: check, evidence: { measured, pass_threshold, ...(measure ? { measure } : {}) } };
  });
advisory.add('commerce_scorecard_operator_readiness');
const findReport = (dir) => {
  for (const entry of fs.existsSync(dir) ? fs.readdirSync(dir, { withFileTypes: true }) : []) {
    const full = path.join(dir, entry.name);
    if (entry.isFile() && entry.name === 'import-report.json') return full;
    if (entry.isDirectory()) { const found = findReport(full); if (found) return found; }
  }
  return null;
};

// Pending reasons that name the source side compare could not prove.
const SOURCE_UNREADY = /\bSource evidence unready\b/;
const SOURCE_PENDING = [SOURCE_UNOBSERVED, SOURCE_UNREADY];
const pendingReasons = (cell, pattern) => [...new Set((cell.pending || []).map((p) => String(p.reason || '')).filter((reason) => pattern.test(reason)))];

// A cell with failures but no measured state keeps its classes; a cell that
// failed without any failure string (pending or missing evidence) stays one
// unverified finding. Pass the width to distinguish distant pixel bands.
export const parityCellReports = (cell) => {
  const reports = parityClassReports(cell.scores, cell.width);
  // A cell with no frozen reference at all (the capture deferred it and
  // freezing it failed) measured nothing.
  if (!reports.length && cell.reference_missing && !cell.scores.length) return [{ measured: false, subject: 'reference_missing', evidence: { route: cell.route, reasons: [...new Set((cell.pending || []).map((p) => p.reason))] } }];
  // Compare visits the permalink where only that serves the page
  // (candidate-routes.mjs). A remaining 404 (including an intermittent
  // response on a loaded server) proves no parity and does not prove a page
  // was omitted.
  const missing = pendingReasons(cell, /\bHTTP 404\b/);
  if (missing.length) return [{ measured: false, subject: 'observation_404', evidence: { route: cell.route, reasons: missing } }];
  // A device profile the reference holds no entry for (visual.mjs
  // unfrozenProfiles) is a measurement: the capture lost that profile's
  // document, so compare has no source to score it against. That is the
  // capture's finding, counted under visual_parity's measurement (#4083).
  const lost = cell.unfrozen_profiles || [];
  const unfrozen = lost.length ? {
    stage: 'capture', check: 'capture_profile_unfrozen', measurement: 'visual_parity', owner_repo: compareClient.owner_repo, subject: 'profile_unfrozen',
    evidence: { route: cell.route, profiles: lost },
  } : null;
  // Any other unobserved source (an ambiguous observation, or one the
  // reference does hold) is unmeasured; the materializer cannot prove a cell
  // against nothing.
  const unobservedReasons = pendingReasons({ pending: (cell.pending || []).filter((p) => !lost.some(({ profile }) => profile === p.profile)) }, SOURCE_UNOBSERVED);
  const unobserved = unobservedReasons.length ? { measured: false, subject: 'source_unobserved', evidence: { route: cell.route, reasons: unobservedReasons } } : null;
  // A source replay compare could not make ready (images or fonts pending,
  // motion disagreeing with the capture, a reference over its budget) is a
  // measurement: compare proved the frozen source does not reproduce on that
  // profile. That is the capture's finding, owned by the compare client and
  // counted under visual_parity's measurement (sdnunca /about/@768, #3546).
  const unreadyReasons = pendingReasons(cell, SOURCE_UNREADY);
  const unready = unreadyReasons.length ? {
    stage: 'capture', check: 'capture_source_unready', measurement: 'visual_parity', owner_repo: compareClient.owner_repo, subject: 'source_unready',
    evidence: { route: cell.route, profiles: [...new Set((cell.pending || []).filter((p) => SOURCE_UNREADY.test(String(p.reason || ''))).map((p) => p.profile ?? null))], reasons: unreadyReasons },
  } : null;
  const source = [unfrozen, unobserved, unready].filter(Boolean);
  if (!reports.length && source.length) return source;
  // A cell the frozen reference never froze (the capture held the route but
  // its reference scope has no cell for it at this width) is a measurement:
  // compare had no source observation to score the import against. That is
  // the capture's finding, owned by the compare client and counted under
  // visual_parity's measurement (a blog whose reference lists posts it never
  // froze, #3536).
  if (!reports.length && cell.reference_unscoped && !cell.scores.length && !(cell.pending || []).length) {
    return [{ stage: 'capture', check: 'capture_reference_unscoped', measurement: 'visual_parity', owner_repo: compareClient.owner_repo, subject: 'reference_unscoped', evidence: { route: cell.route, width: cell.width } }];
  }
  if (!reports.length && (!cell.verified || cell.scores.some((s) => !s.pass))) return [{ measured: false, subject: 'no_score', evidence: cell }];
  // A cell where one profile scored (with failures) and another is still
  // pending keeps its classes. A pending profile whose source side compare
  // could not prove carries that structural reason; only pending evidence
  // nothing explains is the cell's pending_scores.
  const unexplained = (cell.pending || []).filter((p) => !SOURCE_PENDING.some((pattern) => pattern.test(String(p.reason || ''))));
  if (!cell.verified && unexplained.length) reports.push({ measured: false, subject: 'pending_scores', evidence: unexplained });
  return [...reports, ...source];
};

// The routes a capture holds, as the paths compare scores them: the capture
// receipt lists every captured page, whether the source serves a directory
// (`website/about/index.html` → `/about/`) or a file (`website/about.html` →
// `/about.html`).
const readReceipt = (captureRoot) => JSON.parse(fs.readFileSync(path.join(captureRoot, 'capture-receipt.json'), 'utf8'));
const portableRoutes = (routes) => [...new Set(routes.map(({ path: file }) => receiptRoute(file)))].sort();
export const captureRoutes = (captureRoot) => portableRoutes(readReceipt(captureRoot).routes || []);

const diagnosticRoutes = (receipt, ...codes) => (receipt.discoveryDiagnostics || []).filter(({ code }) => codes.includes(code));
const derivedKeys = (receipt) => new Set(diagnosticRoutes(receipt, 'route_template_derived').map(({ url }) => sourceKey(url)));
const missingRouteCodes = new Set([
  'route_capture_failed', 'route_capture_pending', 'route_capture_skipped_budget', 'route_capture_timeout',
  'route_export_failed', 'route_path_collision', 'route_path_unsafe', 'route_exceeds_total_budget',
]);
// A route the source itself answers 404 (a dead sitemap or link entry) is not
// a page the import can hold: it is a source limit, reported as an advisory.
const absentRoutes = (receipt) => diagnosticRoutes(receipt, 'route_not_found');

export function captureCoverageFindings(receipt, templateReport) {
  const { summary, captureOptions, templateGroups } = receipt;
  const derived = derivedKeys(receipt);
  const missing = (receipt.discoveryDiagnostics || []).filter(({ code }) => missingRouteCodes.has(code));
  const missingKeys = new Set(missing.map(({ url }) => sourceKey(url)));
  const held = new Set((receipt.routes || []).filter(({ url }) => url).map(({ url }) => sourceKey(url)));
  // A member the capture recorded as a redirect alias is held as its canonical route.
  const canonicalOf = new Map((receipt.duplicateRoutes || []).filter(({ url, canonicalUrl }) => url && canonicalUrl)
    .map(({ url, canonicalUrl }) => [sourceKey(url), sourceKey(canonicalUrl)]));
  const groups = templateReport?.groups || [];
  const groupByMember = new Map(groups.flatMap((group) => group.members.map((url) => [sourceKey(url), group])));
  // The receipt's selection counts describe admission, not successful capture.
  const represented = new Set(groups.filter(({ members }) => members.some((url) => {
    const key = canonicalOf.get(sourceKey(url)) ?? sourceKey(url);
    return held.has(key) && !derived.has(key) && !missingKeys.has(key);
  })).map(({ id }) => id));
  const unmatched = [], uncompared = [];
  const omissions = diagnosticRoutes(receipt, 'route_omitted_by_budget', 'route_omitted_by_template_sampling');
  for (const [status, rows] of [['derived', diagnosticRoutes(receipt, 'route_template_derived')], ['omitted', omissions]]) {
    for (const { url, code, reason } of rows) {
      const key = sourceKey(url);
      const group = groupByMember.get(key);
      const heldKey = canonicalOf.get(key) ?? key;
      const detail = { url, template_group: group?.id ?? null, status };
      if (group && represented.has(group.id) && !missingKeys.has(key) && !missingKeys.has(heldKey) && (status === 'derived' ? held.has(heldKey) : captureOptions?.templateClusters === true)) uncompared.push(detail);
      else unmatched.push({ ...detail, code, reason });
    }
  }
  const findings = [];
  const add = (check, subject, evidence) => findings.push({ stage: 'capture', check, owner_repo: compareClient.owner_repo, subject, evidence });
  const omitted = uncompared.filter(({ status }) => status === 'omitted').length;
  const derivedCount = uncompared.length - omitted;
  if (uncompared.length) add('capture_routes_uncompared', 'template_coverage', { routes_derived: derivedCount, routes_omitted: omitted, routes: uncompared });
  const routesOmitted = Math.max(omissions.length, Number(summary?.routesOmitted) || 0) - omitted;
  const uncovered = groups.filter(({ id }) => !represented.has(id)).map(({ id }) => id);
  const groupsOmitted = Math.max(uncovered.length, templateGroups?.selection?.groupsOmitted || 0);
  if (routesOmitted || groupsOmitted || unmatched.length || (summary?.routesDerived || 0) > derived.size) {
    add('capture_routes_omitted', 'route_budget', {
      routes_omitted: routesOmitted, groups_unrepresented: groupsOmitted, template_groups: uncovered,
      route_limit: captureOptions?.routeLimit ?? null, time_budget_ms: captureOptions?.timeBudgetMs ?? null, routes: unmatched,
    });
  }
  if (missing.length || summary?.routesFailed > 0) {
    add('capture_routes_missing', 'source_routes', { routes_failed: summary?.routesFailed ?? 0, routes: missing });
  }
  const absent = absentRoutes(receipt);
  if (absent.length) add('capture_routes_absent', 'source_routes', { routes: absent });
  // A popup or choice group the capture lacks: the import ships its control
  // without it. Advisory, because a dead source control reads the same.
  const interactions = diagnosticRoutes(receipt, 'interaction_unreplayable').map(({ url, reason }) => ({ url, reason }));
  if (interactions.length) add('capture_interactions_incomplete', 'source_interactions', { interactions });
  return findings;
}

// Routes the compare declares (its capture's reference) that the capture's
// portable site does not hold. Those pages were never imported, so scoring the
// import would silently shrink the site instead of measuring it. The compare also
// declares linked routes the capture never meant to export: one the source
// answers 404, or a sampled-out member of a captured template. Those are already
// reported (captureCoverageFindings' `coverage`), so they are not lost. Any other
// omission stays unexported unless it was declared only in the discovery
// inventory and is already a template-sampling blocker. Match omissions by
// full URL: an omitted query variant must not hide a lost page.
const routeKey = (route, url) => new URL(route, url).pathname.replace(/(.)\/$/, '$1');
export const unexportedRoutes = (held, parity, url, coverage = [], reference = null) => {
  const reported = (name) => coverage.filter(({ check }) => check === name).flatMap(({ evidence }) => evidence.routes);
  const keys = new Set([...held, ...reported('capture_routes_absent').map((r) => r.url)].map((route) => routeKey(route, url)));
  const sampled = new Set(reported('capture_routes_uncompared').filter(({ status }) => status === 'omitted').map((r) => sourceKey(r.url)));
  const discoveryOnly = new Set();
  const keyOf = (route) => sourceKey(new URL(route, url));
  if (Array.isArray(reference?.scope?.sourceUrls) && Array.isArray(reference.scope.cells) && Array.isArray(reference.entries)) {
    // Compare emits pending rows from the broad source URL inventory, which
    // includes links never selected for capture. The cells and entries are
    // the narrower frozen compare scope. Don't treat an admitted cell as an
    // omission, even if the receipt also records a sampling diagnostic.
    const inventory = new Set(reference.scope.sourceUrls.map(keyOf));
    const frozen = new Set([...reference.scope.cells, ...reference.entries].map((row) => row.sourceUrl ?? row.route).filter(Boolean).map(keyOf));
    const failed = new Set(reported('capture_routes_missing').map((r) => keyOf(r.url)));
    for (const { url: omitted, code } of reported('capture_routes_omitted')) {
      if (code !== 'route_omitted_by_template_sampling') continue;
      const key = keyOf(omitted);
      if (inventory.has(key) && !frozen.has(key) && !failed.has(key)) discoveryOnly.add(key);
    }
  }
  const declared = [...(parity?.scores || []), ...(parity?.pending || []).filter(({ route }) => !discoveryOnly.has(keyOf(route)))].map((s) => s.route);
  return [...new Set(declared.filter((route) => !keys.has(routeKey(route, url)) && !sampled.has(keyOf(route))))].sort();
};

// Form controls a page renders, counted by tag and type: the exported page
// renumbers ids, but a field the source rendered is a control either way.
// Dialog and listbox panels the capture injected (hidden, observed states such
// as a cookie preference panel or a picker's popup with its search field, which
// the source only renders once its trigger is clicked) are not part of the page
// at rest the reference froze. Neither is a closed native <dialog> (no `open`
// attribute) on either side: it doesn't render, and the capture moves its
// resting tree into a capture dialog panel. Likewise, skip ARIA dialogs
// marked closed and tab panels with the HTML hidden attribute on either side.
// Script, style and noscript bodies parse as text and template contents sit
// outside childNodes, so the walk never counts their markup.
// An export that ships one document per device shows only one of them at
// runtime; the walk skips other device documents and responsive-assembly
// wrappers hidden at the reference profile and width. An assembly without a
// phone or middle document shows its desktop document at every width. A document
// reconciled from several devices marks elements shown on one device only or
// hidden on some; the walk skips those the reference profile is not shown.
const INTERACTION_PANELS = ['data-blocks-engine-capture-dialog-panel', 'data-blocks-engine-capture-listbox-panel'];
const assemblyDocument = (node) => {
  if (node.tagName !== 'div' || !node.attrs.some(({ name }) => name === 'data-blocks-engine-capture-document-scope')) return null;
  const classes = node.attrs.find(({ name }) => name === 'class')?.value.split(/[\t\n\f\r ]+/) || [];
  return ['desktop', 'mobile', 'middle'].find((device) => classes.includes(`data-blocks-engine-capture-${device}-document`)) ?? null;
};
const assemblyDocuments = (node, found = new Set()) => {
  const device = assemblyDocument(node);
  if (device) found.add(device);
  for (const child of node.childNodes || []) assemblyDocuments(child, found);
  return found;
};
// A field one device draws as a native select can ship as another device's
// scripted dropdown, with the choices the capture recorded for it. The dropdown
// stands in for the select that takes its name from the same caption.
const captionOf = (node) => node.attrs?.find(({ name }) => name === 'aria-labelledby')?.value.trim();
const selectCaptions = (node) => [...(node.tagName === 'select' && captionOf(node) ? [captionOf(node)] : []), ...(node.childNodes || []).flatMap(selectCaptions)];
const recordsChoices = (node, trigger) => {
  const attr = (name) => node.attrs?.find((a) => a.name === name)?.value;
  return (attr('data-blocks-engine-capture-listbox-panel') === trigger && hasOption(node)) || (node.childNodes || []).some((child) => recordsChoices(child, trigger));
};
const hasOption = (node) => node.attrs?.some(({ name, value }) => name === 'role' && value === 'option') || (node.childNodes || []).some(hasOption);
const formControls = (html, shown = null, entry = null, selects = []) => {
  const document = parse(html);
  const device = entry && (entry.profile ?? entry.device ?? 'desktop');
  let shownAssembly = null;
  if (entry) {
    const shipped = assemblyDocuments(document);
    if (device === 'mobile' && shipped.has('mobile')) shownAssembly = 'mobile';
    else shownAssembly = entry.viewport < 1024 && shipped.has('middle') ? 'middle' : 'desktop';
  }
  const counts = new Map();
  const visit = (node) => {
    const attrs = Object.fromEntries((node.attrs || []).map(({ name, value }) => [name, value]));
    if (INTERACTION_PANELS.some((name) => name in attrs)) return;
    if (node.tagName === 'dialog' && !('open' in attrs)) return;
    if (attrs.role === 'dialog' && attrs['aria-hidden'] === 'true') return;
    if (attrs.role === 'tabpanel' && 'hidden' in attrs) return;
    if (shown && 'data-blocks-engine-capture-device-document' in attrs && attrs['data-blocks-engine-capture-device-document'] !== shown) return;
    if (device && (attrs['data-blocks-engine-capture-device-only'] ?? device) !== device) return;
    if (device && attrs['data-blocks-engine-capture-device-hide']?.split(/\s+/).includes(device)) return;
    const assembly = shownAssembly && assemblyDocument(node);
    if (assembly && assembly !== shownAssembly) return;
    const trigger = attrs['data-blocks-engine-capture-listbox-trigger'];
    if (attrs.role === 'combobox' && node.tagName !== 'input' && trigger !== undefined && selects.includes(captionOf(node)) && recordsChoices(document, trigger)) counts.set('select', (counts.get('select') || 0) + 1);
    if (['input', 'select', 'textarea'].includes(node.tagName)) {
      const type = (attrs.type || '').trim().toLowerCase();
      if (type !== 'hidden') {
        const key = `${node.tagName}${type ? `[type=${type}]` : ''}`;
        counts.set(key, (counts.get(key) || 0) + 1);
      }
    }
    for (const child of node.childNodes || []) visit(child);
  };
  visit(document);
  return counts;
};

// Reference cells whose frozen document and the exported page disagree on the
// form controls they render, or whose images the source painted from a file
// the export does not reference (a per-viewport server rendition it dropped). Compare scores the import of the export against
// the reference screenshot, so on such a cell the copy is measured against a
// page it was never given: an import that moves closer to the export can score
// worse. The capture owns the disagreement (one render for the reference,
// another for the export, e.g. a field an async load renders late).
const imageFiles = (html) => [...html.matchAll(/<img\b[^>]*>/gi)].flatMap(([tag]) => [tag.match(/\ssrc="([^"]+)"/)?.[1], ...(tag.match(/\ssrcset="([^"]+)"/)?.[1] || '').split(',').map((c) => c.trim().split(/\s+/)[0])]).filter(Boolean).map((u) => u.replace(/&amp;/g, '&'));
const fileHash = (file) => createHash('sha1').update(fs.readFileSync(file)).digest('hex');
// Reference images whose captured bytes (through the export's resource
// manifest) match no image file the exported page references.
const missingRenditions = (captureRoot, referenceHtml, exportedHtml) => {
  const manifest = path.join(captureRoot, 'website', 'manifest.json');
  if (!fs.existsSync(manifest)) return [];
  const resources = JSON.parse(fs.readFileSync(manifest, 'utf8')).resources || {};
  const local = (u) => u.startsWith('/') && path.join(captureRoot, 'website', decodeURIComponent(u.split(/[?#]/)[0]));
  const have = new Set(imageFiles(exportedHtml).map(local).filter((f) => f && fs.existsSync(f)).map(fileHash));
  const missing = [];
  for (const [tag] of referenceHtml.matchAll(/<img\b[^>]*>/gi)) {
    const src = tag.match(/\ssrc="([^"]+)"/)?.[1]?.replace(/&amp;/g, '&');
    const captured = src && resources[src]?.path && path.join(captureRoot, resources[src].path);
    if (captured && fs.existsSync(captured) && !have.has(fileHash(captured)) && !missing.includes(src)) missing.push(src);
  }
  return missing;
};
// The device document an export shows a capture profile: its visibility
// stylesheet maps each selected device to the document it displays (a device
// without its own document falls back, e.g. tablet to desktop), and a device it
// does not map gets the document shown with no selection.
const shownDeviceDocument = (html, device) => {
  const shown = new Map([...html.matchAll(/html\[data-blocks-engine-capture-selected-document="([^"]+)"\]\s+\[data-blocks-engine-capture-device-document="([^"]+)"\]\{display:contents/g)].map(([, selected, document]) => [selected, document]));
  return shown.get(device) ?? html.match(/html:not\(\[data-blocks-engine-capture-selected-document\]\)\s+\[data-blocks-engine-capture-device-document="([^"]+)"\]/)?.[1] ?? null;
};
export const referenceDrift = (captureRoot, url) => {
  const file = path.join(captureRoot, 'fidelity-reference.json');
  if (!fs.existsSync(file)) return [];
  const held = new Map(captureRoutes(captureRoot).map((route) => [routeKey(route, url), route]));
  const found = [];
  const website = path.join(captureRoot, 'website');
  for (const entry of JSON.parse(fs.readFileSync(file, 'utf8')).entries || []) {
    const route = held.get(routeKey(entry.route || '/', url));
    const reference = entry.document?.path && path.join(captureRoot, entry.document.path);
    const exported = route && routeDocument(website, route);
    if (!reference || !exported || !fs.existsSync(reference)) continue;
    const referenceHtml = fs.readFileSync(reference, 'utf8'), exportedHtml = readCaptureHtml(website, exported);
    const want = formControls(referenceHtml), have = formControls(exportedHtml, shownDeviceDocument(exportedHtml, entry.profile ?? entry.device), entry, selectCaptions(parse(referenceHtml)));
    const diff = (a, b) => Object.fromEntries([...a].filter(([key, n]) => n > (b.get(key) || 0)).map(([key, n]) => [key, n - (b.get(key) || 0)]));
    const missing = diff(want, have), extra = diff(have, want);
    if (Object.keys(missing).length || Object.keys(extra).length) found.push({ route, width: entry.viewport, subject: 'form_controls', evidence: { reference: entry.document.path, missing, extra } });
    const renditions = missingRenditions(captureRoot, referenceHtml, exportedHtml);
    if (renditions.length) found.push({ route, width: entry.viewport, subject: 'image_renditions', evidence: { reference: entry.document.path, missing: renditions } });
  }
  return found;
};

// Routes whose source serves phones a different document than desktops
// (`responsiveVariants`). A route that ships both documents (`variants > 1`)
// holds two copies of its content, so editing one leaves the other stale: a
// blocker. A route reconciled into one document that still ships elements or
// components per viewport is advisory. A route with no mobile document, or one
// that collapsed equivalent, reports nothing.
export const sourceDeviceDocuments = (captureRoot) => {
  const receipt = JSON.parse(fs.readFileSync(path.join(captureRoot, 'capture-receipt.json'), 'utf8'));
  const found = [];
  for (const { path: file, responsiveVariants: rv } of receipt.routes || []) {
    if (!rv || typeof rv !== 'object' || !file) continue;
    const evidence = { outcome: rv.outcome ?? null, variants: Number(rv.variants) || 1, matchedNodes: Number(rv.matchedNodes) || 0, desktopOnlyElements: Number(rv.desktopOnlyElements) || 0, mobileOnlyElements: Number(rv.mobileOnlyElements) || 0, divergedComponents: Number(rv.divergedComponents) || 0, css: rv.css ?? null };
    const route = receiptRoute(file);
    if (evidence.variants > 1) found.push({ route, severity: 'blocker', subject: 'dual_document', evidence });
    else if (evidence.divergedComponents || evidence.desktopOnlyElements || evidence.mobileOnlyElements) found.push({ route, severity: 'advisory', subject: 'viewport_divergence', evidence });
  }
  return found.sort((a, b) => a.route.localeCompare(b.route));
};

// Routes the capture folded into another page although they render different
// text: a folded route never reaches `website/`, so the import cannot make it
// and no other check sees it. Query renditions fold by design and are skipped.
const pageText = (file) => fs.readFileSync(file, 'utf8').replace(/<(script|style|noscript|template)\b[\s\S]*?<\/\1>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
export const foldedRoutes = (captureRoot) => {
  const receipt = JSON.parse(fs.readFileSync(path.join(captureRoot, 'capture-receipt.json'), 'utf8'));
  const manifestPath = path.join(captureRoot, 'screenshots', 'manifest.json');
  const entries = fs.existsSync(manifestPath) ? JSON.parse(fs.readFileSync(manifestPath, 'utf8')).entries || {} : {};
  const text = (url) => entries[url]?.html && fs.existsSync(path.join(captureRoot, entries[url].html)) ? pageText(path.join(captureRoot, entries[url].html)) : null;
  return (receipt.duplicateRoutes || []).filter(({ url, canonicalUrl }) => {
    if (new URL(url).search) return false;
    const alias = text(url), canonical = text(canonicalUrl);
    return alias !== null && canonical !== null && alias !== canonical;
  }).map(({ url, canonicalUrl }) => ({ route: new URL(url).pathname, canonical: new URL(canonicalUrl).pathname }));
};

// Report confirmed duplicates by owner. Route-level capture evidence is a
// cross-reference, not proof that a particular duplicate came from capture.
// Keys whose copies could not be matched are listed in the check's coverage:
// a page's own text can repeat a template's, which is no gap in the check.
export const duplicatedContentFindings = (result, route, findings = []) => {
  const base = { stage: 'editability', check: 'block_duplicated_content', subject: 'duplicated_content' };
  if (!result) return [];
  if (result.error) return [{ ...base, measured: false, evidence: result.error }];
  const { duplicates } = result;
  const device = findings.filter((f) => f.check === 'source_device_documents' && f.occurrences.some((o) => o.route == null || o.route === route)).map((f) => f.signature);
  return ['blocks-engine', compareClient.owner_repo].flatMap((owner_repo) => {
    const owned = duplicates.filter((d) => d.copies.some((c) => c.capture_device_only) === (owner_repo === compareClient.owner_repo));
    return owned.length ? [{ ...base, owner_repo, evidence: { count: owned.length, duplicates: owned, ...(device.length ? { source_device_documents: device } : {}) } }] : [];
  });
};

// Compare exits 1 when it has findings, and also when it stops on SIGTERM: a
// compare spawnSync killed at its budget returns status 1 with an ETIMEDOUT
// error and no report. The spawn error is the cause, never the missing report.
export function compareResult(run, reportPath, { timeoutMs, elapsedMs }) {
  const base = { status: run.status, signal: run.signal ?? null };
  if (run.error) {
    const cause = run.error.code === 'ETIMEDOUT' ? 'compare_timeout' : 'compare_spawn_error';
    return { failure: { ...base, cause, code: run.error.code ?? null, timeout_ms: timeoutMs, elapsed_ms: elapsedMs, error: `${cause}: ${run.error.message} (budget ${Math.round(timeoutMs / 60_000)} min, ran ${Math.round(elapsedMs / 60_000)} min)` } };
  }
  if (![0, 1].includes(run.status)) return { failure: { ...base, cause: 'compare_exit', error: `compare_exit_${run.status ?? run.signal}` } };
  try {
    return { parity: JSON.parse(fs.readFileSync(reportPath, 'utf8')) };
  } catch (error) {
    return { failure: { ...base, cause: 'compare_report_unreadable', error: error.message } };
  }
}

// The optional capture-side measurement must never turn a scored import into
// an unmeasured one. Keep any failure to run it beside that cell's scores.
export function observeCaptureParity(cells, { capture, clientEntry, out, timeoutMs }) {
  const failing = cells.filter((cell) => parityCellReports(cell).some((report) => report.measured !== false && !report.stage));
  if (!failing.length) return;
  const scopeFile = path.resolve(out, 'capture-attribution-scope.json');
  const resultFile = path.join(capture, 'compare', 'capture-attribution.json');
  try {
    fs.writeFileSync(scopeFile, JSON.stringify([{ cells: failing.map(({ route, width, scores }) => ({ route, width,
      views: scores.filter((score) => score.failures?.length).map(({ profile, state }) => ({ profile, state })),
    })) }]));
    // Compare already prepared the installed client's browser. Do not run
    // browser setup again just to read observations on a cache hit.
    const script = fileURLToPath(new URL('./scoped-compare.mjs', import.meta.url));
    const entry = fs.realpathSync(clientEntry);
    const date = isUploadCapture(capture) ? UPLOAD_DATE : '';
    const preload = date ? ['--import', new URL('./upload-clock.mjs', import.meta.url).href] : [];
    const run = spawnSync(process.execPath, [...preload, script, entry, path.resolve(capture), '--capture', scopeFile, sourceObservationsDir()], {
      encoding: 'utf8', maxBuffer: 64 << 20, timeout: timeoutMs,
      env: { ...process.env, IMPORT_LOOP_CLIENT_ENTRY: entry, IMPORT_LOOP_UPLOAD_DATE: date },
    });
    fs.writeFileSync(path.join(out, 'capture-attribution.log'), `${run.stdout || ''}\n${run.stderr || ''}`);
    if (run.error || run.status !== 0) throw new Error(run.error?.code ?? `Capture stage exited with ${run.signal ?? run.status}`);
    const { results } = JSON.parse(fs.readFileSync(resultFile, 'utf8'));
    const observedCells = new Map(results.map((result) => [`${result.route}@${result.width}`, result]));
    for (const cell of failing) {
      const observed = observedCells.get(`${cell.route}@${cell.width}`);
      cell.scores = cell.scores.map((score) => {
        const match = observed?.scores?.filter((other) => sameView(score, other));
        if (match?.length !== 1 || !Array.isArray(match[0].failures) || (!match[0].pass && !match[0].failures.length)) return score;
        return { ...score, capture_failures: match[0].pass ? [] : match[0].failures };
      });
      if (observed?.error || cell.scores.some((score) => score.failures?.length && !score.capture_failures)) cell.capture_attribution_error = observed?.error || 'Missing capture score for a failing view';
    }
  } catch (error) {
    for (const cell of failing) cell.capture_attribution_error = error.message;
  }
}

function readPrevious(file) {
  try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch (error) { throw new Error(`evaluate_before_unreadable: ${file}: ${error.message}`); }
}

// `serve`: how the site is kept served (whileServed); false leaves that to the caller.
// `measureSolved`: also measure what only `solved` needs, which visits the live
// source. For evaluate.mjs alone: a gate decides on findings.
export async function checkImport(args, { serve = true, clientEntry, freezeReference = false, measureSolved = false } = {}) {
  for (const key of ['url', 'wp-url', 'site', 'source', 'out', 'wp-cli']) if (!args[key]) throw new Error(`evaluate_argument_missing: --${key}`);
  const url = canonicalSiteUrl(args.url);
  if (!url) throw new Error('evaluate_argument_invalid: --url');
  const getClient = (pkg) => {
    if (!clientEntry) {
      const prefix = fs.mkdtempSync(path.join(path.resolve(args.out), 'capture-client-'));
      clientEntry = installClient(pkg, prefix);
    }
    return clientEntry;
  };
  const measure = () => measureImport({ ...args, url }, getClient, freezeReference, measureSolved);
  return serve ? whileServed(args, measure, serve) : measure();
}

async function measureImport(args, getClient, freezeReference, measureSolved) {
  // Read the previous pass before measuring: a missing or unreadable --before
  // must stop evaluation now, not discard hours of measurement at the end.
  const previous = args.before ? readPrevious(args.before) : { findings: [], visual: [] };
  fs.mkdirSync(args.out, { recursive: true });
  const captureRoot = captureDir(args.source, args.url);
  // The release the capture was taken with, from its receipt: compare with the same one.
  const provenance = captureProvenance(captureRoot);
  // A client candidate (gates/client-candidate.sh) compares with its own package.
  const clientPackage = (args['client-package'] === null ? null : process.env.IMPORT_LOOP_CLIENT_PACKAGE) || provenance.package;
  // Freeze Studio's deferred reference in the kept capture. If freezing fails,
  // compare retries on its working copy using the same installed client.
  const stage = path.join(captureRoot, 'reference-stage.json');
  if (freezeReference && fs.existsSync(stage) && JSON.parse(fs.readFileSync(stage, 'utf8')).status === 'pending') {
    const [program, ...argv] = forCapture(captureRoot, clientCommand(getClient(clientPackage), 'reference', captureRoot));
    const frozen = spawnSync(program, argv, { stdio: ['ignore', 2, 2], timeout: 60 * 60_000 });
    assertClientBrowser(frozen, null, captureRoot);
    if (frozen.status !== 0) console.error(`evaluate: freezing the deferred reference of ${captureRoot} failed (${frozen.error?.message || `exit ${frozen.status}`}); compare retries it`);
  }
  // `check-scope` selects the work: entries of `{ cells, check?, signature? }`.
  // `cells` are routes and widths (a cell without a route is the whole site),
  // `visualCells` can override those cells for visual comparison only,
  // `check` is a finding's measurement (measurementOf; without one, every
  // check) and `signature` keeps only that measured finding. A probe runs only
  // when an entry selects a check it measures.
  const resolveScope = typeof args['check-scope'] === 'function' ? args['check-scope'] : null;
  let scope = resolveScope ? null : args['check-scope'];
  const VISUAL = ['visual_parity', 'capture_route_unexported'];
  const selects = (s, checks) => s.check == null || checks.includes(s.check);
  const cellsFor = (s, check) => VISUAL.includes(check) ? s.visualCells ?? s.cells : s.cells;
  // Without a check: whether the scope selects every check.
  const runs = (...checks) => !scope || scope.some((s) => selects(s, checks));
  // Whether these checks run on the whole site, as without a scope.
  const wholeSite = (...checks) => !scope || scope.some((s) => selects(s, checks) && s.cells.some((c) => routeOf(c) == null));
  const matchesCell = (c, route, sourceRoute, width) => routeOf(c) == null || (c.source_route != null ? c.source_route === sourceRoute : (c.route === route || c.route === sourceRoute)) && (c.width == null || width == null || c.width === width);
  const scopedCell = (route, sourceRoute, width, finding) => !scope || scope.some((s) => (!finding || selects(s, [measurementOf(finding)])) && cellsFor(s, finding && measurementOf(finding)).some((c) => matchesCell(c, route, sourceRoute, width)));
  // Visual cells are scoped only by an exact route and width: the scoped
  // compare (scoped-compare.mjs) scores exactly those, so a whole-route
  // finding (no width) never puts unscored visual cells in scope. The whole
  // site runs the full compare.
  const scopedVisual = (route, width) => wholeSite(...VISUAL) || scope.some((s) => selects(s, VISUAL) && cellsFor(s, 'visual_parity').some((c) => routeOf(c) === route && c.width != null && c.width === width));
  const receipt = readReceipt(captureRoot);
  const derived = derivedKeys(receipt);
  const derivedRoutes = portableRoutes((receipt.routes || []).filter(({ url }) => url && derived.has(sourceKey(url))));
  const allRoutes = captureRoutes(captureRoot).filter((route) => !derivedRoutes.includes(route));
  if (!allRoutes.length) throw new Error('capture_has_no_routes');
  let routes = allRoutes.filter((route) => !scope || scope.some((s) => s.cells.some((c) => routeOf(c) === route || routeOf(c) == null)));
  const findings = new Map();
  const coverage = [];
  const measuredCheck = (check) => coverage.push({ check, status: 'measured' });
  const checkAttempts = {};
  const retries = [];
  // Wall time per stage, so a slow evaluation names its stage.
  const timings = {};
  let mark = Date.now();
  let deferred = resolveScope ? [] : null;
  const report = (entry) => {
    if (deferred) { deferred.push(entry); return; }
    let { stage, check, owner_repo, subject, evidence, route = null, source_route = route, width = null, severity = null, measured = true, measurement = check, attempts } = entry;
    if (!measured) owner_repo = 'static-site-importer';
    const signature = findingSignature(stage, check, owner_repo, subject);
    if (scope && !scope.some((s) => selects(s, [measurementOf({ check, measurement })]) && (!measured || s.signature == null || s.signature === signature)
      && (route == null || cellsFor(s, measurementOf({ check, measurement })).some((c) => matchesCell(c, route, source_route, width))))) return;
    const finding = findings.get(signature) || { signature, severity: severity || (measured ? severityOf(check) : 'blocker'), stage, check, owner_repo, subject, evidence, occurrences: [] };
    if (attempts) finding.attempts = attempts;
    if (measurement !== check) finding.measurement = measurement;
    if (!measured) Object.assign(finding, { measured: false, owner_path: 'lab/import-loop' });
    finding.occurrences.push({ route, ...(route == null ? {} : { source_route }), width, evidence });
    findings.set(signature, finding);
  };
  // Both evaluate and the tools gate come through checkImport. Run each failed
  // probe once more, serially after the first sweep. Do not publish partial
  // findings or coverage from an attempt that throws. `measures` are the checks
  // the probe measures; when the scope selects none of them it does not run,
  // unless other probes depend on what it reads (`needed`): then it runs once.
  const runCheck = async (target, timing, probe, { browser = false, firstError, measures = [target.check], needed = false } = {}) => {
    const selected = runs(...measures);
    if (!selected && !needed) return;
    const failure = (error) => {
      if (browser) rethrowMissingBrowser(error);
      return { error: error?.message ?? String(error) };
    };
    const attempts = firstError ? [failure(firstError)] : [];
    const attempt = async () => {
      const entries = [], covered = [];
      try {
        await probe((entry) => entries.push(entry), (entry) => covered.push(entry), attempts.length === 0);
      } catch (error) {
        attempts.push(failure(error));
        return false;
      }
      attempts.push({ measured: covered.some((entry) => entry.check === target.check && entry.status === 'measured') });
      for (const entry of entries) report(attempts.length === 2 ? { ...entry, attempts } : entry);
      coverage.push(...covered);
      return true;
    };
    if ((!firstError && await attempt()) || !selected) return;
    retries.push(async () => {
      const started = Date.now();
      if (!await attempt()) report({ ...target, measured: false, evidence: attempts[1].error, attempts });
      timings[timing] += Date.now() - started;
      checkAttempts[target.check] = attempts;
    });
  };
  // DLA records counts in the receipt and the member URLs in its group report.
  const groupFile = path.join(captureRoot, 'template-groups.json');
  const templateReport = receipt.templateGroups?.report === 'template-groups.json' && fs.existsSync(groupFile)
    ? JSON.parse(fs.readFileSync(groupFile, 'utf8')) : null;
  const captureCoverage = captureCoverageFindings(receipt, templateReport);
  for (const finding of captureCoverage) report(finding);
  const opened = importedUploadMode(args.site);
  if (opened) {
    const check = 'upload_capture';
    coverage.push({ check, status: 'measured', opened });
    if (['incomplete', 'failed'].includes(opened)) report({ stage: 'capture', check, owner_repo: compareClient.owner_repo, subject: opened, evidence: { opened, fallback: 'supplied files' } });
  }
  for (const folded of foldedRoutes(captureRoot)) report({ stage: 'capture', check: 'route_folded', owner_repo: compareClient.owner_repo, subject: 'route_folded', evidence: folded, route: folded.route });
  for (const { route, severity, subject, evidence } of sourceDeviceDocuments(captureRoot)) report({ stage: 'capture', check: 'source_device_documents', owner_repo: compareClient.owner_repo, subject, evidence, route, severity });

  let sourceRoutes = new Map();
  // The source routes of the posts the owner metadata check read.
  let ownerRoutes = [];
  let viewports = new Map();
  // Block slugs the import report names as raw HTML: the editor check leaves
  // them to that finding, whether or not the scope reports it.
  const rawSlugs = new Set();
  const withSourceRoute = (finding) => ({ ...finding, source_route: sourceRoutes.get(finding.route) ?? finding.route });
  const reportFile = findReport(path.join(args.site, 'wp-content', 'static-site-importer'));
  let importReport;
  if (!reportFile) report({ stage: 'import', check: 'import_report', measured: false, subject: 'import-report.json', evidence: 'No import-report.json in the imported site' });
  else {
    const imported = importReport = JSON.parse(fs.readFileSync(reportFile, 'utf8'));
    measuredCheck('import_report');
    const receiptFile = path.join(path.dirname(reportFile), 'materialization-receipt.json');
    const receipt = fs.existsSync(receiptFile) ? JSON.parse(fs.readFileSync(receiptFile, 'utf8')) : imported.materialization_receipt;
    // Native archive permalinks come from the receipt, even if WP-CLI cannot
    // supply a snapshot of the materialized posts. Both evaluation and
    // acceptance use this mapping to fetch the actual imported routes.
    sourceRoutes = importedSourceRoutes([], {}, receipt);
    viewports = fixedViewports(receipt, path.join(captureRoot, 'website'));
    // Owner-facing metadata (site-metadata.mjs): Site Title and Tagline, each
    // captured route's page title and slug, and Media Library ownership of
    // page images, read from the WordPress the import wrote.
    await runCheck({ stage: 'owner_metadata', check: 'owner_metadata', subject: 'wordpress_snapshot' }, 'import_report', (report, cover, firstAttempt) => {
      const desired = imported.source_of_truth?.desired?.pages || [];
      const snapshot = wordpressSnapshot(wordpressRunner(args.site, args['wp-cli']), desired.map((p) => p.materialized_post_id).filter(Boolean));
      const snapshotRoutes = importedSourceRoutes(desired, snapshot, receipt);
      const identity = receipt?.completed?.site_identity || imported.materialization_receipt?.completed?.site_identity;
      const planPages = sitePlanPages(args.site, imported.materialization_receipt?.plan_identity || receipt?.plan_identity);
      for (const { check, owner_repo, subject, evidence, route = null } of [...siteIdentityFindings(captureRoot, snapshot, identity), ...pageIdentityFindings(captureRoot, desired, planPages, snapshot), ...mediaLibraryFindings(desired, snapshot, args['wp-url'])]) report({ stage: 'owner_metadata', check, measurement: 'owner_metadata', owner_repo, subject, evidence, route });
      // Once other checks have run against the receipt's route mapping, do
      // not replace it with a mapping from the retry.
      if (firstAttempt) sourceRoutes = snapshotRoutes;
      ownerRoutes = [...importedSourceRoutes(desired, snapshot).values()];
      cover({ check: 'owner_metadata', status: 'measured' });
    }, { needed: true });
    for (const finding of scorecardFindings(imported, args.site)) report({ ...finding, measurement: 'import_report' });
    for (const finding of commerceScorecardFindings(imported)) report({ ...finding, measurement: 'import_report' });
    for (const finding of coreHtmlFindings(imported, routes)) report({ ...finding, measurement: 'import_report' });
    const metrics = imported.design_system?.metrics || {};
    if (metrics.restyle_coverage < 0.5) report({ stage: 'theme', check: 'restyle_coverage_low', measurement: 'import_report', owner_repo: 'blocks-engine', subject: 'restyle_coverage', evidence: metrics });
    // Each diagnostic is one actual occurrence; do not multiply a site-wide
    // count by every route when the report has no route attribution.
    for (const d of imported.diagnostics || []) if (d.type === 'raw_html_companion_block') {
      const slug = slugStem(String(d.context?.block_name || '').split('/').pop() || 'unknown');
      rawSlugs.add(slug);
      report({ stage: 'editability', check: 'raw_html_companion_block_count', measurement: 'import_report', owner_repo: 'blocks-engine', subject: slug, evidence: { document: d.source_path, selector: d.selector } });
    }
  }

  timings.import_report = Date.now() - mark; mark = Date.now();
  const importedRoutes = new Map([...sourceRoutes].map(([route, sourceRoute]) => [sourceRoute, route]));
  // Read by a scope resolver and by later evaluations of the whole result;
  // a scope of named checks has neither.
  const servedDigests = runs() ? await routeDigests(args['wp-url'], routes, importedRoutes) : null;
  const byUrl = new Map((receipt.routes || []).filter(({ url }) => url).map(({ url, path: file }) => [sourceKey(url), receiptRoute(file)]));
  const routeForUrl = (url) => byUrl.get(sourceKey(url));
  const captureDigest = fileDigest(path.join(captureRoot, 'capture-receipt.json'));
  let renderedDigests = !scope && !resolveScope ? await renderRoutes(args['wp-url'], routes, WIDTHS, importedRoutes) : null;
  if (resolveScope) {
    scope = await resolveScope({ digests: servedDigests, routes, derivedRoutes, templateReport, routeForUrl, captureDigest,
      render: async (selected, widths) => (renderedDigests = await renderRoutes(args['wp-url'], selected, widths, importedRoutes)) });
    routes = allRoutes.filter((route) => scopedCell(route, route));
    const entries = deferred;
    deferred = null;
    for (const entry of entries) report(entry);
  }
  timings.served_digests = Date.now() - mark; mark = Date.now();

  // Compare writes artifacts into the capture: never mutate a gate input or
  // reuse stale evidence from another run. The same pinned release checks both.
  const capture = path.join(args.out, 'parity-capture');
  fs.rmSync(capture, { recursive: true, force: true });
  if (runs(...VISUAL)) fs.cpSync(captureRoot, capture, { recursive: true, dereference: true });
  const wholeVisual = wholeSite(...VISUAL);
  // A source test can widen the release comparison after its own cells have
  // already run. Keep that parity report and score only the remaining cells.
  const reuse = args['reuse-visual'];
  const priorCapture = reuse && path.join(reuse, 'parity-capture');
  const priorReport = priorCapture && path.join(priorCapture, 'compare', 'materialization', 'report.json');
  const priorParity = priorReport && fs.existsSync(priorReport) ? JSON.parse(fs.readFileSync(priorReport, 'utf8')) : null;
  const cellKey = (cell) => `${routeOf(cell)}@${cell.width}`;
  const priorScope = priorParity ? JSON.parse(fs.readFileSync(path.join(reuse, 'check-scope.json'), 'utf8')) : [];
  const already = new Set(priorScope.flatMap(({ cells }) => cells).map(cellKey));
  const remaining = () => allRoutes.flatMap((route) => WIDTHS.map((width) => ({ route, width }))).filter((cell) => !already.has(cellKey(cell)));
  const visualScope = wholeVisual ? (priorParity ? [{ cells: remaining() }] : null)
    : scope.filter((s) => selects(s, VISUAL)).map((s) => ({ ...s, cells: cellsFor(s, 'visual_parity') }));
  const hasVisualScope = !visualScope || visualScope.some((s) => s.cells.some((c) => routeOf(c) != null && c.width != null));
  const visualRoutes = wholeVisual || !scope.some((s) => s.visualCells) ? routes : allRoutes.filter((route) => visualScope.some((s) => s.cells.some((c) => routeOf(c) === route && c.width != null)));
  const clientEntry = hasVisualScope || priorParity ? getClient(clientPackage) : null;
  const priorReference = priorCapture && path.join(priorCapture, 'fidelity-reference.json');
  if (priorParity && fs.existsSync(priorReference)) fs.copyFileSync(priorReference, path.join(capture, 'fidelity-reference.json'));
  const { command, reportPath, timeoutMs } = compareInvocation(capture, args['wp-url'], clientEntry);
  // Pixel evidence must also come from this invocation, not the copied capture.
  fs.rmSync(path.join(capture, 'compare'), { recursive: true, force: true });
  let compareCommand = hasVisualScope ? command : [];
  if (visualScope && hasVisualScope) {
    const scopeFile = path.resolve(args.out, 'check-scope.json');
    fs.writeFileSync(scopeFile, JSON.stringify(visualScope));
    compareCommand = forCapture(capture, clientCommand(clientEntry, '--scoped-compare', path.resolve(capture), args['wp-url'], scopeFile, ...[sourceObservationsFor(clientEntry)].filter(Boolean)));
  }
  // Pages WordPress serves only at their permalink, not at the capture route
  // compare visits. The map stays in the findings: the capture route's 404 is
  // recorded even though the page is measured.
  const compareRoutes = hasVisualScope ? await servedCandidates(args['wp-url'], visualRoutes, importedRoutes) : {};
  const servedLayouts = path.resolve(args.out, 'served-layouts.json');
  fs.rmSync(servedLayouts, { force: true });
  const loginRecord = path.resolve(args.out, 'login-forms.json');
  fs.rmSync(loginRecord, { force: true });
  const website = path.resolve(captureRoot, 'website');
  const loginRoutes = hasVisualScope ? loginFormRoutes(website, visualRoutes) : [];
  if (hasVisualScope && (Object.keys(compareRoutes).length || viewports.size || loginRoutes.length)) {
    const routesFile = path.resolve(args.out, 'compare-routes.json');
    fs.writeFileSync(routesFile, JSON.stringify({
      routes: compareRoutes, source: args.url, record: servedLayouts,
      viewports: Object.fromEntries([...viewports].map(([route, viewport]) => [new URL(route, args['wp-url']).href, viewport])),
      forms: Object.fromEntries(loginRoutes.map((route) => [new URL(route, args['wp-url']).href, route])), website, formRecord: loginRecord,
    }));
    compareCommand = withCandidateRoutes(compareCommand, routesFile);
  }
  timings.setup = Date.now() - mark; mark = Date.now();
  const run = hasVisualScope ? spawnSync(compareCommand[0], compareCommand.slice(1), { encoding: 'utf8', maxBuffer: 64 << 20, timeout: timeoutMs }) : { status: 0, stdout: '', stderr: '' };
  const compareLog = path.join(args.out, 'compare.log');
  fs.writeFileSync(compareLog, `${run.stdout || ''}\n${run.stderr || ''}`);
  logSourceObservations(run.stderr);
  const compared = hasVisualScope ? compareResult(run, reportPath, { timeoutMs, elapsedMs: Date.now() - mark }) : { parity: { scores: [], pending: [] } };
  const parity = priorParity && compared.parity ? {
    scores: [...(priorParity.scores ?? []), ...(compared.parity.scores ?? [])],
    pending: [...(priorParity.pending ?? []), ...(compared.parity.pending ?? [])],
  } : compared.parity;
  assertClientBrowser(run, parity, compareLog);
  if (runs('editor', 'editor_breakage', PER_DEVICE, 'block_duplicated_content', 'theme_checks', 'authoring_parity', LISTING_CHECK, 'commerce_scorecard_purchase_flow', 'tabs_do_not_switch', 'popup_does_not_open', 'control_does_nothing')) installChromium();
  if (compared.failure) report({ stage: 'materialization', check: 'visual_parity', measured: false, subject: 'compare', evidence: { command: compareCommand, ...compared.failure } });
  // The reference compare scored against is the copy's: a capture that
  // deferred its reference (Studio) has it frozen by evaluate.mjs or, failing
  // that, by compare's first run in the copy.
  // A cell whose frozen reference drifted from the exported page compares the
  // import with a page it was not given: its pixel scores measure the capture,
  // which this drift finding owns, not the materializer.
  const measured = visualCells(capture, visualRoutes, parity, args.url);
  const drift = referenceDrift(capture, args.url).filter(({ route }) => !measured.gated.includes(route));
  const drifted = new Set(drift.map(({ route, width }) => `${route}@${width}`));
  for (const { route, width, subject, evidence } of drift) report({ stage: 'capture', check: 'capture_reference_drift', owner_repo: compareClient.owner_repo, subject, evidence, route, width });
  const unexported = !wholeVisual ? [] : unexportedRoutes(captureRoutes(captureRoot), parity, args.url, captureCoverage, measured.reference);
  if (parity && !unexported.length && wholeVisual) measuredCheck('capture_route_unexported');
  if (!wholeVisual && args.inherit) coverage.push(...(args.inherit.coverage || []).filter(({ check }) => check === 'capture_route_unexported'));
  if (unexported.length) report({ stage: 'capture', check: 'capture_route_unexported', measured: false, subject: 'portable_site', evidence: { routes: unexported, held: captureRoutes(captureRoot).length } });
  // A capture freezes reference evidence for a sample of its routes (the
  // capture's --reference-sample; default 1, the homepage, as Studio
  // captures). An unsampled route has no reference, so its cells are never
  // measured: each is a blocker, never inferred from the sampled ones. A
  // sampled route without scores fails too.
  // The earlier scores already include focus-pixel filtering and source
  // attribution, which use artifacts in the earlier comparison's directory.
  const priorVisual = new Map((priorParity ? readPrevious(path.join(reuse, 'findings.json')).visual : []).map((cell) => [cellKey(cell), cell]));
  const visual = measured.cells.filter(c => scopedVisual(c.route, c.width)).map((cell) => {
    const old = priorVisual.get(cellKey(cell));
    if (!old) return cell;
    const { parity_signatures, ...fullCell } = old;
    return fullCell;
  });
  if (wholeVisual) for (const route of measured.gated) report({ stage: 'capture', check: 'capture_route_gated', measurement: 'visual_parity', owner_repo: compareClient.owner_repo, subject: 'members_only', severity: 'advisory', evidence: { route, reason: 'The source shows only its login here, so the page was imported as an owner note and not compared' }, route });
  for (const { route, width } of measured.unsampled) {
    if (scopedVisual(route, width)) report({ stage: 'capture', check: 'visual_parity', measured: false, subject: 'reference_sample', evidence: { route, width, reference_sample: measured.reference?.scope?.referenceSample ?? null }, route, width });
  }

  if (visual.length && visual.every((cell) => cell.verified && !drifted.has(`${cell.route}@${cell.width}`))) measuredCheck('visual_parity');
  if (measured.reference) {
    const identity = createHash('sha256').update(JSON.stringify([receipt, measured.reference])).digest('hex');
    for (const cell of visual) cell.capture_identity = identity;
  }
  observeCaptureParity(visual.filter((cell) => !priorVisual.has(cellKey(cell)) && !drifted.has(cellKey(cell))), { capture, clientEntry, out: args.out, timeoutMs });
  timings.visual_parity = Date.now() - mark; mark = Date.now();
  // Compare scores are keyed by the frozen reference route, not by the
  // WordPress permalink that the page predicates need for frontend probes.
  for (const cell of visual) {
    if (drifted.has(`${cell.route}@${cell.width}`)) continue;
    const route = importedRoutes.get(cell.route) ?? cell.route;
    if (scope) {
      const selected = scope.filter((s) => selects(s, ['visual_parity']) && s.cells.some((c) => matchesCell(c, route, cell.route, cell.width)));
      if (selected.every((s) => s.signature != null)) cell.parity_signatures = selected.map((s) => s.signature);
    }
    for (const partial of parityCellReports(cell)) report({ stage: 'materialization', check: 'visual_parity', ...partial, route, source_route: cell.route, width: cell.width });
  }
  // Phone cells compared with the source's fixed-width viewport
  // (candidate-routes.mjs): the viewport itself is one advisory, with the
  // layout visitors are served. Everything else at that width was still scored.
  const layouts = [priorParity && path.join(reuse, 'served-layouts.json'), servedLayouts]
    .filter((file) => file && fs.existsSync(file)).flatMap((file) => JSON.parse(fs.readFileSync(file, 'utf8')));
  for (const cell of visual) {
    const layout = layouts.find(({ asked, width }) => width === cell.width && asked === new URL(cell.route, args['wp-url']).href);
    if (layout) report({
      stage: 'materialization', check: 'source_fixed_viewport', measurement: 'visual_parity', owner_repo: 'static-site-importer', subject: 'fixed_viewport',
      evidence: { source_viewport: viewports.get(cell.route).content, served_layout_width: layout.layout_width, served_scroll_width: layout.scroll_width },
      route: importedRoutes.get(cell.route) ?? cell.route, source_route: cell.route, width: cell.width,
    });
  }
  // How a login form was compared (login-form.mjs): accepted as WordPress's
  // own, or as served, with the reason. Kept on the cell, so it is inherited with it.
  const loginForms = fs.existsSync(loginRecord) ? JSON.parse(fs.readFileSync(loginRecord, 'utf8')) : [];
  for (const cell of visual) {
    const decisions = loginForms.filter(({ route, width }) => route === cell.route && width === cell.width);
    if (decisions.length) cell.wordpress_login_form = decisions;
  }
  // Performance (performance.mjs): each route's page weight against its
  // captured source page, and the import against the hosted importer's budgets.
  const performance = { routes: {}, import: null };
  await runCheck({ stage: 'performance', check: 'page_weight', subject: 'page_weight' }, 'performance', async (report, cover) => {
    const weight = await pageWeightFindings({ wpUrl: args['wp-url'], captureRoot, site: args.site, routes, importedRoutes });
    performance.routes = weight.routes;
    for (const finding of weight.findings) report(finding);
    if (!weight.findings.some((f) => f.measured === false)) cover({ check: 'page_weight', status: 'measured' });
  });
  const time = importTimeFindings(args.site);
  performance.import = time.time;
  for (const finding of time.findings) report(finding);
  // A run from an importer before #3824 skips page_compile and peak_memory
  // (noted in performance.import.skipped); they are not measured, nor unmeasured.
  if (time.time) {
    measuredCheck('import_wall');
    measuredCheck('compose_step');
    if (time.time.run.step_timings.materialize.length) measuredCheck('materialize_step');
    if (time.time.page_compile && !time.findings.some((f) => f.check === 'page_compile' && f.measured === false)) measuredCheck('page_compile');
    if (time.time.peak_memory_bytes) measuredCheck('peak_memory');
  }
  timings.performance = Date.now() - mark; mark = Date.now();
  const editorNotApplicable = [];
  const editorInputs = [args['wp-url'], args.site, args['wp-cli']];
  const editorChecks = ['editor', 'block_duplicated_content', 'theme_checks'];
  const editorScope = [scope?.filter((s) => selects(s, editorChecks)).flatMap((s) => s.cells), WIDTHS, captureRoot, derivedRoutes, sourceRoutes];
  await runCheck({ stage: 'editability', check: 'editor', subject: 'block_editor' }, 'editor', async (report, cover) => {
    let themeFailure;
    const reportEditor = (finding) => {
      report(withSourceRoute({ measurement: finding.stage === 'theme' ? 'theme_checks' : 'editor', ...finding }));
    };
    const inspect = runs('editor', 'block_duplicated_content');
    const pages = await editorPages(...editorInputs, reportEditor, ...editorScope, {
      inspect, theme: runs('theme_checks'),
      needsWrapperMeasurement: (blocks) => blockStructureFindings(blocks).length > 0,
      onThemeError: (error, routes) => { themeFailure = { error, routes }; },
    });
    if (inspect && pages.length) cover({ check: 'editor', status: 'measured' });
    else if (inspect && wholeSite('editor', 'block_duplicated_content')) report({ stage: 'editability', check: 'editor', measured: false, subject: 'block_editor', evidence: 'No published pages to inspect' });
    else if (inspect) cover({ check: 'editor', status: 'unmeasured', reason: 'No published page among the selected cells at 1440px' });
    if (!themeFailure && runs('theme_checks')) cover({ check: 'theme_checks', status: 'measured' });
    const tally = (list, key) => list.reduce((m, b) => m.set(key(b), (m.get(key(b)) || 0) + 1), new Map());
    for (const { route, blocks, duplicates, wrapperRedundancy, not_applicable: skipped } of inspect ? pages : []) {
      const sourceRoute = sourceRoutes.get(route) ?? route;
      const cell = { route, source_route: sourceRoute, width: 1440 };
      // A WooCommerce page with only WooCommerce's content, or a page whose
      // saved content holds no text, has no text of its own to probe
      // (editor.mjs notApplicableProbes): listed with its reason,
      // as authoring parity lists WooCommerce rows in its evidence. Not a
      // coverage entry: coverage is per check, and the checks are measured
      // on the other pages.
      if (skipped) editorNotApplicable.push({ route, source_route: sourceRoute, ...skipped });
      for (const [name, count] of tally(blocks.filter((b) => !b.valid), (b) => b.name)) report({ stage: 'editability', check: 'editor_invalid_block', measurement: 'editor', owner_repo: 'blocks-engine', subject: name, evidence: { count }, ...cell });
      for (const finding of nonCoreBlockFindings(blocks, rawSlugs)) report({ ...finding, ...cell });
      for (const finding of blockStructureFindings(blocks)) {
        const sample = wrapperRedundancy ?? { error: 'no browser result recorded' };
        const counts = finding.check === 'block_wrapper_heavy'
          ? { redundant_groups: sample.redundant_groups ?? null, unrendered_groups: sample.unrendered_groups ?? null, unmatched_groups: sample.unmatched_groups ?? null } : {};
        report({ ...finding, ...cell, evidence: { ...finding.evidence, ...counts, wrapper_redundancy: sample } });
      }
      const repeated = repeatedStructures(blocks);
      if (repeated.length) report({ stage: 'editability', check: 'block_repeated_structure', measurement: 'editor', owner_repo: 'blocks-engine', subject: 'repeated_structure', evidence: repeated, ...cell });
      for (const finding of duplicatedContentFindings(duplicates, sourceRoute, [...findings.values()])) report({ ...finding, ...cell });
    }
    if (inspect) for (const finding of templateInvalidBlockFindings(pages)) report(finding);
    if (inspect && pages.length && pages.every(({ duplicates }) => duplicates && !duplicates.error)) {
      const notJudged = pages.flatMap((page) => page.duplicates.unmeasured.map((key) => ({ route: page.route, ...key })));
      cover({ check: 'block_duplicated_content', status: 'measured', ...(notJudged.length ? { not_judged: notJudged } : {}) });
    }
    if (themeFailure) await runCheck({ stage: 'theme', check: 'theme_checks', subject: 'site_editor' }, 'editor', async (report, cover) => {
      await editorPages(...editorInputs, (finding) => report(withSourceRoute({ measurement: 'theme_checks', ...finding })), ...editorScope, { themeOnlyRoutes: themeFailure.routes });
      cover({ check: 'theme_checks', status: 'measured' });
    }, { browser: true, firstError: themeFailure.error });
  }, { browser: true, measures: editorChecks });

  timings.editor = Date.now() - mark; mark = Date.now();
  await runCheck({ stage: 'editability', check: 'editor_breakage', subject: 'editor_breakage' }, 'editor_breakage', async (report, cover) => {
    const selected = routes.filter((route) => scopedCell(route, route, null, { check: 'editor_breakage' }));
    if (!selected.length) return;
    const { findings: broken, notJudged, withoutEditor } = await editorBreakageFindings({ wpUrl: args['wp-url'], site: args.site, wpCli: args['wp-cli'], routes: selected, importedRoutes });
    for (const finding of broken) report(withSourceRoute({ stage: 'editability', measurement: 'editor_breakage', owner_repo: 'blocks-engine', ...finding }));
    // `solved` counts `not_judged` as unmeasured (solved.mjs), and not the rest.
    cover({ check: 'editor_breakage', status: 'measured', ...(notJudged.length ? { not_judged: notJudged } : {}), ...(withoutEditor.length ? { without_block_editor: withoutEditor } : {}) });
  }, { browser: true });
  timings.editor_breakage = Date.now() - mark; mark = Date.now();
  // Text stored once per device: an owner who edits the copy they see leaves
  // the others as they were. Pictures alone count for `solved` only.
  let perDevice = null;
  await runCheck({ stage: 'editability', check: PER_DEVICE, subject: PER_DEVICE }, PER_DEVICE, async (report, cover) => {
    const selected = routes.filter((route) => scopedCell(route, route, null, { check: PER_DEVICE }));
    if (!selected.length) return;
    perDevice = await contentStoredPerDevice({ wpUrl: args['wp-url'], site: args.site, wpCli: args['wp-cli'], importedRoutes, routes: selected });
    for (const { route, evidence } of perDevice.remaining.filter(({ evidence }) => evidence.texts)) report(withSourceRoute({ stage: 'editability', check: PER_DEVICE, measurement: PER_DEVICE, owner_repo: 'data-liberation-agent', subject: PER_DEVICE, route, evidence }));
    cover({ check: PER_DEVICE, status: 'measured' });
  }, { browser: true });
  timings[PER_DEVICE] = Date.now() - mark; mark = Date.now();
  let authoring = [], authoringRoutes;
  await runCheck({ stage: 'editability', check: 'authoring_parity', subject: 'authoring_parity' }, 'authoring_parity', async (report, cover) => {
    // It compares pages of the import with each other, so it needs no
    // reference and opens the derived pages of its scope too.
    const selected = [...routes, ...derivedRoutes.filter((route) => scopedCell(route, route, null, { check: 'authoring_parity' }))];
    authoringRoutes = wholeSite('authoring_parity') ? undefined : selected.map((route) => importedRoutes.get(route) ?? route);
    // Which layouts the import shares depends on all its pages, so a scope
    // narrows what is reported, not the pages that are read.
    const all = authoringRoutes?.length === 0 ? [] : await authoringParity(args.site, args['wp-cli']);
    if (!Array.isArray(all)) throw new Error('No authoring parity evidence');
    const rows = all.filter((row) => inAuthoringScope(row, args['wp-url'], authoringRoutes));
    // WooCommerce-assigned pages come back as not-applicable rows with their
    // reason; only compared clusters are measured or can fail.
    const compared = rows.filter(row => !notApplicable(row));
    const woocommercePages = rows.length - compared.length;
    if (!compared.length && wholeSite('authoring_parity')) {
      const reason = woocommercePages ? { woocommerce_pages: woocommercePages } : frontPageOnly(args.site, args['wp-cli']);
      if (!reason) throw new Error('No imported layout clusters');
      cover({ check: 'authoring_parity', status: 'not_applicable', reason });
    } else if (compared.length) {
      const notJudged = authoringNotJudged(compared, args['wp-url']);
      cover({ check: 'authoring_parity', status: 'measured', ...(notJudged.length ? { not_judged: notJudged } : {}) });
    } else cover({ check: 'authoring_parity', status: 'unmeasured', reason: 'No imported layout cluster on the selected routes' });
    for (const finding of authoringParityFindings(all, args['wp-url'], authoringRoutes)) report(withSourceRoute({ stage: 'editability', check: 'authoring_parity', owner_repo: 'blocks-engine', ...finding }));
    authoring = rows;
  }, { browser: true });
  timings.authoring_parity = Date.now() - mark; mark = Date.now();
  await runCheck({ stage: 'editability', check: LISTING_CHECK, subject: 'listing_probe' }, LISTING_CHECK, async (report, cover) => {
    const inScope = (route, sourceRoute) => scopedCell(route, sourceRoute, null, { check: LISTING_CHECK });
    const listing = await authoringListing(args.site, args['wp-cli'], {
      captureRoot, receipt, captureRoutes: new Set(allRoutes), sourceUrl: args.url, wpUrl: args['wp-url'], importedRoutes, importReport, inScope,
    });
    for (const finding of listing.findings) report(finding);
    cover({ check: LISTING_CHECK, status: listing.measured ? 'measured' : 'unmeasured', listings: listing.listings });
  }, { browser: true });
  timings[LISTING_CHECK] = Date.now() - mark; mark = Date.now();
  // Commerce scorecard purchase_flow (commerce.mjs): a shopper buys the first
  // purchasable, in-stock product priced above zero. Sites without
  // WooCommerce or such a product have no flow.
  let purchase = null;
  await runCheck({ stage: 'commerce', check: 'commerce_scorecard_purchase_flow', subject: 'purchase_flow' }, 'purchase_flow', async (report, cover) => {
    const flow = await purchaseFlow({ wpUrl: args['wp-url'], site: args.site, wpCli: args['wp-cli'] });
    if (flow.status === 'not_applicable') cover({ check: 'commerce_scorecard_purchase_flow', status: 'not_applicable', reason: flow.reason });
    else cover({ check: 'commerce_scorecard_purchase_flow', status: 'measured' });
    const finding = purchaseFlowFinding(flow);
    if (finding) report(finding);
    purchase = flow;
  }, { browser: true });
  timings.purchase_flow = Date.now() - mark; mark = Date.now();
  // Captured tabs (captured-tabs.mjs): compare sees each page only at rest,
  // so the source's tabs are clicked here.
  await runCheck({ stage: 'materialization', check: 'tabs_do_not_switch', subject: 'captured_tabs' }, 'captured_tabs', async (report, cover) => {
    const tabs = await capturedTabsFindings({ wpUrl: args['wp-url'], captureRoot, receipt, routes, routeForUrl, importedRoutes });
    for (const finding of tabs.findings) report(finding);
    if (tabs.measured) cover({ check: 'tabs_do_not_switch', status: 'measured', ...(tabs.notJudged.length ? { not_judged: tabs.notJudged } : {}) });
  }, { browser: true });
  timings.captured_tabs = Date.now() - mark; mark = Date.now();
  // Captured popups and menus (captured-popups.mjs), clicked for the same reason.
  await runCheck({ stage: 'materialization', check: 'popup_does_not_open', subject: 'captured_popups' }, 'captured_popups', async (report, cover) => {
    const inScope = (route, sourceRoute, width) => scopedCell(route, sourceRoute, width, { check: 'popup_does_not_open' });
    const popups = await capturedPopupsFindings({ wpUrl: args['wp-url'], captureRoot, routes, importedRoutes, inScope });
    for (const finding of popups.findings) report(finding);
    if (popups.measured) cover({ check: 'popup_does_not_open', status: 'measured', ...popups.coverage });
  }, { browser: true });
  timings.captured_popups = Date.now() - mark; mark = Date.now();
  // The buttons neither of them judges (dead-controls.mjs), pressed to see that
  // something happens.
  await runCheck({ stage: 'materialization', check: 'control_does_nothing', subject: 'imported_controls' }, 'dead_controls', async (report, cover) => {
    const inScope = (route, sourceRoute, width) => scopedCell(route, sourceRoute, width, { check: 'control_does_nothing' });
    const controls = await deadControlsFindings({ wpUrl: args['wp-url'], captureRoot, routes, routeForUrl, importedRoutes, inScope });
    for (const finding of controls.findings) report(finding);
    if (controls.measured) cover({ check: 'control_does_nothing', status: 'measured', ...controls.coverage });
  }, { browser: true });
  timings.dead_controls = Date.now() - mark; mark = Date.now();
  // Content still loaded from the source platform (source-platform.mjs). It
  // needs no reference, so it reads the derived pages the import holds too.
  const heldDerived = () => derivedRoutes.filter((route) => importedRoutes.has(route) || ownerRoutes.includes(route));
  let platformRoutes = [];
  await runCheck({ stage: 'materialization', check: 'content_on_source_platform', subject: 'source_platform' }, 'source_platform', async (report, cover) => {
    const selected = [...routes, ...heldDerived().filter((route) => scopedCell(route, route, null, { check: 'content_on_source_platform' }))];
    const platform = await sourcePlatformFindings({ url: args.url, wpUrl: args['wp-url'], captureRoot, receipt, routes: selected, importedRoutes });
    for (const finding of platform.findings) report(finding);
    if (platform.measured) cover({ check: 'content_on_source_platform', status: 'measured', ...platform.coverage });
    platformRoutes = selected;
  });
  timings.source_platform = Date.now() - mark;
  for (const retry of retries) await retry();
  mark = Date.now();
  // Measured for `solved` only (solved.mjs): never a finding. A failure is
  // tried once more, as the checks above are, and then listed as unmeasured.
  // While a finding blocks, `solved` cannot pass and nothing is measured for
  // it, unless `--measure-solved always` asks for it.
  const forSolved = { remaining: [], unmeasured: [], measured: [] }, captureLosses = [];
  const blocked = args['measure-solved'] !== 'always' && [...findings.values()].some(({ severity }) => severity === 'blocker');
  const notMeasured = !measureSolved ? 'measured by evaluate.mjs only' : blocked ? 'not measured while blockers remain' : null;
  const served = { wpUrl: args['wp-url'], captureRoot, importedRoutes }, live = liveSource(args.url);
  const wordpress = { site: args.site, wpCli: args['wp-cli'] };
  for (const [check, measure] of [
    // Measured above, where text is a finding already.
    [PER_DEVICE, async () => { if (!perDevice) throw new Error('not measured'); return { ...perDevice, remaining: perDevice.remaining.filter(({ evidence }) => !evidence.texts) }; }],
    ['exact_visual', (selected) => exactVisual({ ...served, routes: selected, live })],
    ['open_state_visual', (selected) => openStateVisual({ ...served, routes: selected, routeForUrl, live })],
    ['editor_visual', (selected) => editorVisual({ ...served, ...wordpress, routes: selected })],
  ]) {
    const selected = routes.filter((route) => scopedCell(route, route, null, { check }));
    if (!selected.length) continue;
    if (notMeasured && !(check === PER_DEVICE && perDevice)) { forSolved.unmeasured.push({ check, reason: notMeasured }); continue; }
    mark = Date.now();
    try {
      const { remaining, unmeasured, captureLosses: lost = [] } = await measure(selected).catch(() => measure(selected));
      captureLosses.push(...lost);
      forSolved.remaining.push(...remaining);
      forSolved.unmeasured.push(...unmeasured);
      forSolved.measured.push(check);
    } catch (error) { forSolved.unmeasured.push({ check, reason: String(error.message || error).split('\n')[0] }); }
    if (check !== PER_DEVICE) timings[check] = Date.now() - mark;
  }

  // The derived pages the import holds, each with the checks that measured it
  // (progress.mjs derivedPage). The receipt check reads every captured page.
  const authored = new Set(authoring.filter((row) => !notApplicable(row)).flatMap((row) => [row, ...(row.siblings || [])]).filter(({ sibling }) => sibling && onAuthoringRoute(sibling, args['wp-url'], authoringRoutes))
    .map(({ sibling }) => new URL(sibling, args['wp-url']).pathname).map((route) => sourceRoutes.get(route) ?? route));
  const derivedPages = heldDerived().map((route) => ({ route,
    checks: ['source_device_documents', ...(ownerRoutes.includes(route) ? ['owner_metadata'] : []), ...(authored.has(route) ? ['authoring_parity'] : []), ...(platformRoutes.includes(route) ? ['content_on_source_platform'] : [])] }));

  const measuredList = [...findings.values()].sort((a, b) => a.signature.localeCompare(b.signature));

  // `host`: pixel scores are comparable only between evaluations on one host;
  // an acceptance gate elsewhere re-measures its base beside the candidate.
  let result = { ...(opened ? { opened } : {}), timings_ms: timings, ...(retries.length ? { check_attempts: checkAttempts } : {}), authoring_parity_evidence: authoring, editor_not_applicable: editorNotApplicable, purchase_flow_evidence: purchase, schema: 'import-loop/findings/v2', capture_digest: captureDigest, rendered_digests: renderedDigests, host: os.hostname(), url: args.url, site: args.site, wp_url: args['wp-url'], routes: [...new Set([...routes, ...visualRoutes])], derived_routes: derivedPages, widths: WIDTHS, import_report: reportFile, performance, verdict: measuredList.some((f) => f.severity === 'blocker') ? 'findings' : 'accepted', solved: null, capture_losses: captureLosses, findings: measuredList, coverage, visual, parity_command: compareCommand, compare_routes: compareRoutes, served_digests: servedDigests };
  // A scoped evaluation knows nothing of the pages and checks it left out.
  if (scope && !args.inherit) forSolved.unmeasured.push({ check: 'evaluation', evidence: 'only the selected routes and checks were measured' });
  result.solved = solvedResult(measuredList, { ...forSolved, coverage });
  const measuredResult = result;
  if (args.inherit && scope) result = inheritRoutes(args.inherit, result, allRoutes, scopedCell, scopedVisual);
  result.wordpress_login_forms = result.visual.flatMap((cell) => cell.wordpress_login_form ?? []);
  const list = result.findings;
  result.progress = compareImports(previous, result).blockers;
  const findingsPath = path.join(args.out, 'findings.json');
  fs.writeFileSync(findingsPath, JSON.stringify(result, null, 2));
  const output = { verdict: result.verdict, solved: { pass: result.solved.pass, remaining: result.solved.remaining.length, unmeasured: result.solved.unmeasured.length }, solved_summary: solvedSummary(result.solved), finding_count: list.length, blocker_count: list.filter((f) => f.severity === 'blocker').length, blocker_signatures: list.filter((f) => f.severity === 'blocker').map((f) => `${f.signature}:${f.occurrences.reduce((n, o) => n + (o.evidence?.count ?? 1), 0)}${excess(f) ? `:${excess(f)}` : ''}`), findings_path: findingsPath, progress: result.progress, progress_summary: progressSummary(result.progress) };
  return { result, output, measuredResult };
}
