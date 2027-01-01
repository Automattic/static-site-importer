import test from 'node:test';
import { createHash } from 'node:crypto';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { scorecardFindings, severityOf } from '../checks.mjs';
import { compareImports } from '../progress.mjs';

// An import report the plugin's projection wrote for a theme failing two
// scorecard checks: theme_metadata (routed to SSI) and template_economy
// (routed to Blocks Engine).
const report = JSON.parse(fs.readFileSync(new URL('./fixtures/scorecard-import-report.json', import.meta.url), 'utf8'));

test('each failing scorecard check in the import report is a theme finding owned by its routed layer', () => {
  const findings = scorecardFindings(report);
  assert.deepEqual(findings.map(({ stage, check, owner_repo, subject }) => ({ stage, check, owner_repo, subject })), [
    { stage: 'theme', check: 'theme_scorecard_theme_metadata', owner_repo: 'static-site-importer', subject: 'theme_metadata' },
    { stage: 'theme', check: 'theme_scorecard_template_economy', owner_repo: 'blocks-engine', subject: 'template_economy' },
  ]);
  const economy = findings.find((f) => f.subject === 'template_economy');
  // The excess past each paired `<measure>_max` threshold is the generic measure: 126 repeated bytes past 0.
  assert.deepEqual(economy.evidence, { measured: report.block_theme_scorecard.checks.template_economy.measured, pass_threshold: report.block_theme_scorecard.checks.template_economy.pass_threshold, measure: { value: 126, limit: 0 } });
});

test('a fix that only shrinks a scorecard check\'s excess is incremental progress from a fifth less', () => {
  const at = (opaque, engine = 1135) => ({ severity: 'blocker', signature: 'naming', check: 'theme_scorecard_class_naming', occurrences: [{ route: null, width: null, evidence: scorecardFindings({ finding_packets: { packets: [{ type: 'block_theme_scorecard_check', owner: 'static-site-importer', observed: { reason_code: 'block_theme_scorecard_class_naming', measured: { engine_class_tokens: engine, opaque_class_tokens: opaque } }, expected: { pass_threshold: { engine_class_tokens_max: 0, opaque_class_tokens_max: 0 } } }] } })[0].evidence }] });
  const visual = [{ route: '/', width: 1280, verified: true, scores: [{ pass: true }] }];
  // Opaque classes 76 -> 44 alone are 3% of the check's excess; with fewer engine classes too, over a fifth.
  for (const [now, after, pass] of [[at(44), 1179, false], [at(44, 900), 944, true]]) {
    const result = compareImports({ findings: [at(76)], visual }, { findings: [now], visual }, 'naming', [{ route: null, width: null }]);
    assert.deepEqual([result.own, result.pass], [{ before: 1, after: 1, excess: { before: 1211, after } }, pass]);
  }
});

test('a check whose measures must be empty counts what they still list', () => {
  const at = (measured) => ({ severity: 'blocker', signature: 'shell', check: 'theme_scorecard_shared_shell', occurrences: [{ route: null, width: null, evidence: scorecardFindings({ finding_packets: { packets: [{ type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer', observed: { reason_code: 'block_theme_scorecard_shared_shell', measured }, expected: { pass_threshold: { templates_missing_shell: 0, duplicated_parts_by_route: 0, page_shell_landmarks: 0, retained_shell_areas: 0 } } }] } })[0].evidence }] });
  const visual = [{ route: '/', width: 1280, verified: true, scores: [{ pass: true }] }];
  const duplicated_parts_by_route = { 'a/index.html': ['part-1', 'part-2'], 'b/index.html': ['part-1'] };
  const was = at({ templates_missing_shell: ['single-post'], duplicated_parts_by_route, page_shell_landmarks: { 'index.html': ['header'], 'about/index.html': ['header', 'footer'] }, retained_shell_areas: 0, header_variants: 4 });
  // PHP writes an empty map as `[]`.
  const now = at({ templates_missing_shell: ['single-post', 'tag'], duplicated_parts_by_route, page_shell_landmarks: [], retained_shell_areas: 0, header_variants: 1 });
  const result = compareImports({ findings: [was], visual }, { findings: [now], visual }, 'shell', [{ route: null, width: null }]);
  assert.deepEqual([result.own, result.pass], [{ before: 1, after: 1, excess: { before: 7, after: 5 } }, true]);
});

test('scorecard findings are blockers except the provisional, noisy checks', () => {
  assert.equal(severityOf('theme_scorecard_template_economy'), 'blocker');
  assert.equal(severityOf('theme_scorecard_theme_metadata'), 'blocker');
  assert.equal(severityOf('theme_scorecard_content_quality'), 'advisory');
  assert.equal(severityOf('theme_scorecard_proportionate_assets'), 'advisory');
  assert.equal(severityOf('theme_scorecard_class_naming'), 'advisory');
  assert.equal(severityOf('theme_scorecard_design_scale'), 'advisory');
  assert.equal(severityOf('theme_scorecard_design_tokens'), 'blocker');
});

test('template economy counts shareable markup and interchangeable custom templates, not query internals or same-shaped frames', (t) => {
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'template-economy-'));
  t.after(() => fs.rmSync(site, { recursive: true, force: true }));
  const dir = path.join(site, 'wp-content/themes/orchard/templates');
  fs.mkdirSync(dir, { recursive: true });
  const paging = '<!-- wp:query-pagination --><!-- wp:query-pagination-next {"label":"More recipes"} /--><!-- /wp:query-pagination -->';
  const empty = '<!-- wp:query-no-results --><!-- wp:paragraph --><p>No recipes yet. Check back after the next harvest for new ideas from the farm kitchen.</p><!-- /wp:paragraph --><!-- /wp:query-no-results -->';
  const template = (frame, postType) => `<!-- wp:template-part {"slug":"${frame}"} /-->
<!-- wp:query {"query":{"postType":"${postType}"}} -->${paging}${empty}<!-- /wp:query -->`;
  const original = template('morning', 'breakfast');
  const alternate = template('evening', 'supper');
  const shared = `<!-- wp:paragraph --><p>${'Ask about seasonal specials at the farm stand. '.repeat(8)}</p><!-- /wp:paragraph -->`;
  const file = (name, markup) => fs.writeFileSync(path.join(dir, `${name}.html`), markup);
  const before = (bytes) => ({
    source_of_truth: { generated_theme: { slug: 'orchard' } },
    finding_packets: { packets: [{
      type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer',
      observed: { reason_code: 'block_theme_scorecard_template_economy', measured: {
        custom_template_count: 2, distinct_template_structures: 1,
        distinct_custom_template_structures: 1, repeated_block_markup_bytes: bytes,
      } },
      expected: { pass_threshold: { custom_templates_max: 1, repeated_block_markup_bytes_max: 0 } },
    }] },
  });
  file('menu-a', original);
  file('menu-b', alternate);
  const queryBytes = Buffer.byteLength(paging + empty);
  assert.deepEqual(scorecardFindings(before(queryBytes), site), []);

  file('menu-a', original + shared);
  file('menu-b', alternate + shared);
  const sharedBytes = Buffer.byteLength(shared);
  const [remaining] = scorecardFindings(before(queryBytes + sharedBytes), site);
  assert.equal(remaining.evidence.measured.repeated_block_markup_bytes, sharedBytes);
  assert.equal(remaining.evidence.pass_threshold.custom_templates_max, 2);
  assert.deepEqual(remaining.evidence.measure, { value: sharedBytes, limit: 0 });

  // A copied box that shows nothing is not counted, as in the scorecard.
  const nothing = '<!-- wp:group {"className":"gap"} --><div class="wp-block-group gap"></div><!-- /wp:group --><!-- wp:paragraph --><p><mark>\u200b&nbsp;</mark></p><!-- /wp:paragraph -->';
  file('menu-a', original + shared + nothing);
  file('menu-b', alternate + shared + nothing);
  assert.equal(scorecardFindings(before(queryBytes + sharedBytes), site)[0].evidence.measured.repeated_block_markup_bytes, sharedBytes);

  // Without matching files, the packet is still the only measurement.
  assert.deepEqual(scorecardFindings(before(queryBytes), site), scorecardFindings(before(queryBytes)));
  file('menu-a', original);
  file('menu-b', original);
  const wholeQueryBytes = Buffer.byteLength(original.split('\n')[1]);
  const [identical] = scorecardFindings(before(wholeQueryBytes), site);
  assert.equal(identical.evidence.measured.repeated_block_markup_bytes, wholeQueryBytes);
  assert.equal(identical.evidence.pass_threshold.custom_templates_max, 1);
  assert.deepEqual(identical.evidence.measure, { value: wholeQueryBytes + 1, limit: 0 });
});

test('template economy keeps inherited Query Loops and their enclosing layout in the template', (t) => {
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'template-economy-'));
  t.after(() => fs.rmSync(site, { recursive: true, force: true }));
  const dir = path.join(site, 'wp-content/themes/orchard/templates');
  fs.mkdirSync(dir, { recursive: true });
  const paragraph = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
  const group = (inner) => `<!-- wp:group --><div class="wp-block-group">${inner}</div><!-- /wp:group -->`;
  const shared = paragraph('Visit the farm stand on weekends. '.repeat(10));
  for (const inherit of [true, false]) {
    const query = `<!-- wp:query {"query":{"inherit":${inherit},"postType":"post"}} -->`
      + '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->'
      + '<!-- wp:query-pagination --><!-- wp:query-pagination-next /--><!-- /wp:query-pagination -->'
      + '<!-- /wp:query -->';
    const listing = group(group(query) + shared);
    for (const season of ['spring', 'autumn']) {
      fs.writeFileSync(path.join(dir, `category-${season}.html`), paragraph(`What's growing this ${season}`) + listing);
    }
    const [finding] = scorecardFindings({
      source_of_truth: { generated_theme: { slug: 'orchard' } },
      finding_packets: { packets: [{
        type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer',
        observed: { reason_code: 'block_theme_scorecard_template_economy', measured: {
          custom_template_count: 2, distinct_template_structures: 1,
          distinct_custom_template_structures: 1, repeated_block_markup_bytes: Buffer.byteLength(listing),
        } },
        expected: { pass_threshold: { custom_templates_max: 1, repeated_block_markup_bytes_max: 0 } },
      }] },
    }, site);
    const expected = Buffer.byteLength(inherit ? shared : listing);
    assert.equal(finding.evidence.measured.repeated_block_markup_bytes, expected);
    assert.deepEqual(finding.evidence.measure, { value: expected, limit: 0 });
  }
});

test('template economy ignores repeats that cannot pay for extraction, but still reports substantial repeats', (t) => {
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'template-economy-'));
  t.after(() => fs.rmSync(site, { recursive: true, force: true }));
  const dir = path.join(site, 'wp-content/themes/orchard/templates');
  fs.mkdirSync(dir, { recursive: true });
  const queryTitle = '<!-- wp:query-title {"type":"archive"} /-->';
  const paragraph = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
  // Two references plus the one-reference margin: a tie is not a saving.
  const marginal = paragraph('Weekly schedule: '.repeat(20).slice(0, 336 - Buffer.byteLength(paragraph(''))));
  const notice = paragraph('Bring a basket to the harvest festival. '.repeat(10));
  const markup = queryTitle + marginal + notice;
  const bytes = Buffer.byteLength(markup);
  const report = {
    source_of_truth: { generated_theme: { slug: 'orchard' } },
    finding_packets: { packets: [{
      type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer',
      observed: { reason_code: 'block_theme_scorecard_template_economy', measured: {
        custom_template_count: 0, distinct_template_structures: 1,
        distinct_custom_template_structures: 0, repeated_block_markup_bytes: bytes,
      } },
      expected: { pass_threshold: { custom_templates_max: 0, repeated_block_markup_bytes_max: 0 } },
    }] },
  };
  for (const template of ['author', 'index']) {
    fs.writeFileSync(path.join(dir, `${template}.html`), markup);
  }
  const [finding] = scorecardFindings(report, site);
  assert.equal(finding.evidence.measured.repeated_block_markup_bytes, Buffer.byteLength(notice));
  assert.deepEqual(finding.evidence.measure, { value: Buffer.byteLength(notice), limit: 0 });
});

test('template economy excludes paragraphs containing only hidden RichText selector carriers', (t) => {
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'template-economy-'));
  t.after(() => fs.rmSync(site, { recursive: true, force: true }));
  const dir = path.join(site, 'wp-content/themes/orchard/templates');
  fs.mkdirSync(dir, { recursive: true });
  const marker = '--blocks-engine-richtext-marker:blocks-engine-richtext-c123a456b789-0';
  const text = 'Please ask the desk about borrowing gardening tools. '.repeat(8);
  for (const { style, prefix = '', hiddenClass = false, counted } of [
    { style: `${marker};display:none`, counted: false },
    { style: marker, hiddenClass: true, counted: false },
    { style: `${marker};display:inline`, counted: true },
    { style: `${marker};display:none`, prefix: 'Tool library: ', counted: true },
    { style: 'display:none', counted: true },
    { style: `${marker};display:none;all:revert`, counted: true },
  ]) {
    const settings = hiddenClass ? ' {"className":"blocks-engine-hidden-richtext-marker"}' : '';
    const attributes = hiddenClass ? ' class="blocks-engine-hidden-richtext-marker"' : '';
    const paragraph = `<!-- wp:paragraph${settings} --><p${attributes}>${prefix}<mark style="${style}">${text}</mark></p><!-- /wp:paragraph -->`;
    for (const slug of ['author', 'index']) fs.writeFileSync(path.join(dir, `${slug}.html`), paragraph);
    const bytes = Buffer.byteLength(paragraph);
    const before = {
      source_of_truth: { generated_theme: { slug: 'orchard' } },
      finding_packets: { packets: [{
        type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer',
        observed: { reason_code: 'block_theme_scorecard_template_economy', measured: {
          custom_template_count: 0, distinct_template_structures: 1,
          distinct_custom_template_structures: 0, repeated_block_markup_bytes: bytes,
        } },
        expected: { pass_threshold: { custom_templates_max: 0, repeated_block_markup_bytes_max: 0 } },
      }] },
    };
    assert.deepEqual(scorecardFindings(before, site), counted ? scorecardFindings(before) : [], `${prefix}${style}`);
  }
});

test('template economy counts the same copies of current-item fields as the scorecard', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'template-economy-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const cases = JSON.parse(execFileSync('php', [fileURLToPath(new URL('../../../tests/fixtures/template-economy-cases.php', import.meta.url)), root], { encoding: 'utf8' }));
  assert.ok(Object.keys(cases).length > 10);
  for (const [name, { expected, check }] of Object.entries(cases)) {
    const packet = {
      type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer',
      observed: { reason_code: 'block_theme_scorecard_template_economy', measured: check.measured }, expected: { pass_threshold: check.pass_threshold },
    };
    const findings = scorecardFindings({ source_of_truth: { generated_theme: { slug: 'orchard' } }, finding_packets: { packets: [packet] } }, path.join(root, name));
    // No finding, or one for interchangeable templates only, reports no repeat.
    assert.equal(findings[0]?.evidence.measured.repeated_block_markup_bytes ?? 0, expected, name);
    // A recounted finding carries only the counts, not the list of copies.
    for (const finding of findings) assert.ok(!('current_item_copies' in finding.evidence.measured), name);
  }
});

test('shared shell counts a verified front-page header only when the content slot renders it', () => {
  const slug = 'orchard';
  const header = '<!-- wp:template-part {"slug":"masthead"} /-->';
  const footer = '<!-- wp:template-part {"slug":"colophon"} /-->';
  const content = `<!-- wp:group -->${header}<!-- /wp:group --><!-- wp:paragraph --><p>Pick up a seed packet.</p><!-- /wp:paragraph -->`;
  const snapshot = { slug, id: 24, content, parts: { masthead: 'header', colophon: 'footer' } };
  const report = {
    source_of_truth: { generated_theme: { slug }, desired: { pages: [{
      materialized_post_id: 24, content_hash: createHash('sha256').update(content).digest('hex'),
    }] } },
    finding_packets: { packets: [{
      type: 'block_theme_scorecard_check', owner: 'blocks-engine/php-transformer',
      observed: { reason_code: 'block_theme_scorecard_shared_shell', measured: {
        templates_missing_shell: ['front-page'], header_variants: 1, footer_variants: 1, retained_shell_areas: 0,
      } },
      expected: { pass_threshold: { templates_missing_shell: 0, retained_shell_areas: 0 } },
    }] },
  };
  const check = (template, overrides) => scorecardFindings(report, undefined, () => ({ ...snapshot, template, ...overrides }));
  const slot = '<!-- wp:post-content /-->';
  const saved = scorecardFindings(report);
  assert.deepEqual(check(footer), saved, 'a part in unrendered content does not count');
  assert.deepEqual(check(slot + footer, { id: 25 }), saved, 'the page must belong to the saved import');
  assert.deepEqual(check(slot + footer, { content: `${content}\n` }), saved, 'an edited page cannot verify the old report');
  assert.deepEqual(check(slot + footer, { parts: { colophon: 'footer' } }), saved, 'a dangling reference does not count');
  assert.deepEqual(check(slot + footer), []);
  const measured = report.finding_packets.packets[0].observed.measured;
  measured.templates_missing_shell.push('single');
  measured.retained_shell_areas = 1;
  const [remaining] = check(slot + footer);
  assert.deepEqual(remaining.evidence.measured, { ...measured, templates_missing_shell: ['single'] });
  assert.deepEqual(remaining.evidence.measure, { value: 2, limit: 0 });
});

test('a report without scorecard findings reports none', () => {
  assert.deepEqual(scorecardFindings({ finding_packets: { packets: [{ type: 'core_html_block' }] } }), []);
  assert.deepEqual(scorecardFindings({}), []);
});
