import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import * as checks from '../checks.mjs';
import { findingSignature } from '../lib.mjs';
import { parityFailureClass, occurrences, compareImports } from '../progress.mjs';

const { parityCellReports } = checks;

// Failure strings exactly as the pinned scorer emitted them on sdnunca `/`
// (Automattic/static-site-importer#2955).
const failures = {
  title: 'title "My Site 1 | Home" !== source "Home | My Site 1"',
  link: 'nav 1 internal link(s) unsuccessful: /my-site-1 (HTTP 404; http-error)',
  anchor: 'nav 1 same-page anchor(s) missing: /about/index.html#about',
  motion: 'viewport animation lifecycle unproven: comp-mmc8rqph: authored paused CSS animation binding changed',
  textPosition: 'text position differs for 1 matched text run(s): "Home" source (1176,14), copy (1190,14)',
  textContent: 'text 887 chars !== source 863',
  imageGeometry: 'image geometry differs for 1 matched image(s)',
  backgroundGeometry: 'background geometry differs for 1 source background(s)',
  pageHeight: 'page height 3472px !== source 3359px (Δ113)',
  imageDecoding: 'images 1 visible image(s) pending or failed decoding',
  // Data Liberation 0.35.37 on agency `/` (#3081).
  pixelRegion: 'pixel region 144,768 96x96 (4 tiles)',
};

test('each scorer failure class names its own subject and owner', () => {
  assert.deepEqual(parityFailureClass(failures.title), { subject: 'title', owner_repo: 'static-site-importer' });
  for (const [text, subject] of [
    [failures.link, 'link'], [failures.anchor, 'link'], [failures.motion, 'motion'],
    [failures.textPosition, 'text_position'], [failures.textContent, 'text_content'],
    [failures.imageGeometry, 'image_geometry'], [failures.backgroundGeometry, 'background_geometry'],
    [failures.pageHeight, 'page_height'], [failures.imageDecoding, 'image_decoding'], [failures.pixelRegion, 'pixel_region'],
    [`${failures.pixelRegion} in core/cover`, 'pixel_region:core/cover'], [`${failures.pixelRegion} in img`, 'pixel_region:img'],
  ]) assert.deepEqual(parityFailureClass(text), { subject, owner_repo: 'blocks-engine' });
});

test('a frame the source shows and the import does not is a blocker, owned by the layer that lost it', () => {
  const missing = 'embed missing: source shows 320x240 at (0,900) from maps.example.com';
  const size = 'embed size differs: source 1440x450 at (0,1700) from maps.example.com, copy 1440x150 at (0,1700)';
  const uncaptured = 'captured embed missing: live page shows 1440x450 at (0,1700) from maps.example.com, the capture does not';
  const reports = parityCellReports(cell([score([missing, size, uncaptured])]));
  assert.deepEqual(reports.map((r) => [r.stage ?? 'materialization', r.check ?? 'visual_parity', r.owner_repo, r.subject, r.evidence.failures]), [
    ['materialization', 'visual_parity', 'blocks-engine', 'embed_missing', [missing]],
    ['materialization', 'visual_parity', 'blocks-engine', 'embed_size', [size]],
    ['capture', 'capture_visual_parity', 'data-liberation-agent', 'embed_missing', [uncaptured]],
  ]);
});

test('a class the table has not seen still gets its own stable subject', () => {
  const first = parityFailureClass('widget 3 colors differ from source');
  const same = parityFailureClass('widget 9 colors differ from source');
  const other = parityFailureClass('shadow radius differs from source');
  assert.equal(first.owner_repo, 'blocks-engine');
  assert.deepEqual([first.subject, first.subject === same.subject, first.subject !== other.subject], ['widget_colors_differ', true, true]);
});

// `verified` mirrors checks.mjs: measured evidence (scores, no pending), not
// passing — a failing score still measured the cell.
const cell = (scores, extra = {}) => ({ route: '/', width: 1440, scores, pending: [], verified: scores.length > 0, ...extra });
const score = (failures, pass = !failures.length) => ({ state: 'baseline', profile: 'desktop', failures, pass });

test('a pixel region spanning both an export difference and an import text shift is not a second blocker', () => {
  const region = 'pixel region 0,96 480x480 (38 tiles) in core/group';
  const exported = [
    'page height 1600px !== source 576px (Δ1024)',
    'pixel region 48,336 192x240 (17 tiles) in main',
  ];
  const move = (from, to) => `text position differs for 1 matched text run(s): "Opening hours" source (72,${from}), copy (96,${to})`;
  const moved = move(164, 226);
  const reports = (failures) => parityCellReports(cell([{ ...score(failures), capture_failures: exported }], { width: 480 }));
  const product = reports([moved]);
  assert.deepEqual(product.map((r) => [r.stage, r.subject]), [[undefined, 'first_divergence:text_position']]);
  assert.deepEqual(reports([moved, region]), product);

  // A later import shift does not disprove the capture's first divergence.
  const later = move(408, 462);
  const capture = (region) => ['capture', 'first_divergence:core/group', [region]];
  const materialization = (shift) => [undefined, 'first_divergence:text_position', [shift]];
  const summary = (reports) => reports.map((r) => [r.stage, r.subject, r.evidence.failures]);
  assert.deepEqual(summary(reports([region])), [capture(region)]);
  assert.deepEqual(summary(reports([later, region])), [materialization(later), capture(region)]);
  const repeated = 'pixel region 48,384 96x96 (4 tiles) in core/group';
  assert.deepEqual(summary(reports([moved, repeated])), [materialization(moved), capture(repeated)]);
});

test('a failing cell splits into one report per class with deduplicated counts', () => {
  const reports = parityCellReports(cell([
    score([failures.title, failures.link, failures.motion]),
    // The mobile profile repeats the same defects at the same route/width.
    { state: 'baseline', profile: 'mobile', failures: [failures.title, failures.motion], pass: false },
  ]));
  assert.deepEqual(reports.map((r) => [r.subject, r.owner_repo, r.evidence.count]), [
    ['title', 'static-site-importer', 1],
    ['link', 'blocks-engine', 1],
    ['motion', 'blocks-engine', 1],
  ]);
  assert.deepEqual(reports[0].evidence.failures, [failures.title]);
  assert.deepEqual(reports.find((r) => r.subject === 'motion').evidence.failures, [failures.motion]);
});

test('capture parity attributes each failure in its own view', (t) => {
  const image = `${failures.pixelRegion} in img`;
  const tiles = 'pixel region 0,48 336x48 (7 tiles) in div';
  const larger = 'pixel region 144,768 144x96 (6 tiles) in img';
  const heading = (copy) => `text typography differs for 1 matched text run(s): "Demo heading" source 24px, copy ${copy}px`;
  const shift = [failures.pageHeight, failures.textPosition];
  const geometry = (details) => `image geometry differs for ${details.length} matched image(s): ${details.join('; ')}`;
  const bareImage = geometry(['demo-image source 170x113 at (519,2454), copy 170x113 at (519,2469)']);
  const exportedImages = geometry([
    'another-image source 80x64 at (0,100), copy 80x64 at (0,70)',
    'demo-image source 170x113 at (519,2678), copy 170x113 at (519,2454)',
  ]);
  // Compare reads the import's text and images against the exported page, and
  // only its pixels against the frozen source: a named import failure is a
  // difference the import made, even beside an export failure of the same element.
  const cases = [
    ['image', 768, 'mobile', [image], [image], [image], []],
    ...[768, 1440].map((width) => ['late widget', width, 'tablet', [heading(18), ...shift, tiles], [heading(20), ...shift], [tiles], [heading(18), ...shift]]),
    ['disjoint', 1440, 'tablet', [tiles], [image], [], [tiles]],
    ['mixed', 768, 'mobile', [image, tiles], [image], [image], [tiles]],
    ['contained', 768, 'mobile', [image], [larger], [image], []],
    ['larger', 768, 'mobile', [larger], [image], [], [larger]],
    ['other view', 768, 'mobile', [image], [image, ...shift], [], [image], true],
    ['text count', 768, 'mobile', [image, failures.textContent], [failures.textContent], [], [image, failures.textContent]],
    ['named defects', 768, 'mobile', [failures.motion, 'image geometry differs for 1 matched image(s): img:/demo.svg source 80x64 at (0,100), copy 120x50 at (20,70)'], [failures.motion, 'image geometry differs for 1 matched image(s): img:/demo.svg source 80x64 at (0,100), copy 60x50 at (0,70)'], [], null],
    ['image the export also moved', 768, 'mobile', [bareImage, image], [exportedImages, image], [image], [bareImage]],
    ['unavailable', 768, 'mobile', [image], null, [], [image]],
    ['passing', 1440, 'tablet', [], [], [], []],
  ];
  const [firstName, firstWidth, firstProfile, firstImport, firstExport] = cases[0];
  const first = cell([{ ...score(firstImport), profile: firstProfile, capture_failures: firstExport }], { width: firstWidth });
  assert.equal(parityCellReports(first)[0].owner_repo, 'data-liberation-agent', firstName);

  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-parity-'));
  const home = process.env.IMPORT_LOOP_STUDIO_HOME;
  process.env.IMPORT_LOOP_STUDIO_HOME = path.join(dir, 'home');
  t.after(() => {
    if (home === undefined) delete process.env.IMPORT_LOOP_STUDIO_HOME;
    else process.env.IMPORT_LOOP_STUDIO_HOME = home;
    fs.rmSync(dir, { recursive: true, force: true });
  });
  const routeOf = (i) => `/demo-${i}/`;
  const clientEntry = path.join(dir, 'cli.mjs');
  const calls = path.join(dir, 'calls.jsonl');
  fs.writeFileSync(clientEntry, '');
  fs.writeFileSync(path.join(dir, 'capture-receipt.json'), '{}');
  fs.writeFileSync(path.join(dir, 'capture-engine.bundle.mjs'), `
    import fs from 'node:fs';
    const fixture = ${JSON.stringify(Object.fromEntries(cases.map(([, viewport, profile, , exported, , , otherView], i) => [routeOf(i), exported && { route: routeOf(i), viewport, profile, state: otherView ? 'open' : 'baseline', pass: !exported.length, failures: exported }])))};
    export function checkFidelity({ stage, routes, widths }) {
      if (stage !== 'capture') throw new Error('Expected capture stage');
      fs.appendFileSync(${JSON.stringify(calls)}, JSON.stringify({ routes, widths }) + '\\n');
      return { scores: routes.flatMap((route) => {
        const view = fixture[route];
        if (!view || !widths.includes(view.viewport)) return [];
        return view.state === 'open' ? [view, { ...view, state: 'baseline', pass: true, failures: [] }] : [view];
      }) };
    }
  `);
  const evaluate = (indices) => {
    const cells = indices.map((i) => {
      const [, width, profile, imported, , , , otherView] = cases[i];
      const scores = [{ ...score(imported), profile }, ...(otherView ? [{ ...score([]), profile, state: 'open' }] : [])];
      return cell(scores, { route: routeOf(i), width });
    });
    checks.observeCaptureParity(cells, { capture: dir, clientEntry, out: dir, timeoutMs: 10_000 });
    return cells;
  };
  const all = cases.map((_, i) => i);
  evaluate([cases.length - 1]);
  assert.equal(fs.existsSync(calls), false);
  const measured = evaluate(all);
  for (const [i, [name, , , imported, , capture, product]] of cases.entries()) {
    const reports = parityCellReports(measured[i]);
    const owned = (repo) => reports.filter((r) => r.owner_repo === repo).flatMap((r) => r.evidence.failures).sort();
    assert.deepEqual(owned('data-liberation-agent'), [...(capture ?? imported)].sort(), name);
    assert.deepEqual(owned('blocks-engine'), [...(product ?? imported)].sort(), name);
    assert.ok(reports.filter((r) => r.owner_repo === 'data-liberation-agent').every((r) => r.stage === 'capture' && r.measurement === 'visual_parity'), name);
    assert.equal(measured[i].verified, true, name);
  }
  const unavailable = cases.length - 2;
  assert.ok(measured[unavailable].capture_attribution_error);
  const requested = () => fs.readFileSync(calls, 'utf8').trim().split('\n').flatMap((line) => {
    const { routes, widths } = JSON.parse(line);
    return routes.flatMap((route) => widths.map((width) => `${route}@${width}`));
  }).sort();
  const expected = all.slice(0, -1).map((i) => `${routeOf(i)}@${cases[i][1]}`).sort();
  assert.deepEqual(requested(), expected);
  // Unavailable results can be retried; successful observations are reused.
  assert.deepEqual(evaluate(all), measured);
  assert.deepEqual(requested(), [...expected, `${routeOf(unavailable)}@${cases[unavailable][1]}`].sort());

  const evaluation = (view) => ({ visual: [view], findings: parityCellReports(view).map(({ stage = 'materialization', check = 'visual_parity', owner_repo, subject, evidence }) => ({
    stage, check, owner_repo, subject, signature: findingSignature(stage, check, owner_repo, subject), severity: 'blocker',
    occurrences: [{ route: view.route, width: view.width, evidence }],
  })) });
  const view = measured[0];
  const legacy = evaluation({ ...view, scores: view.scores.map(({ capture_failures, ...score }) => score) });
  const current = evaluation(view);
  assert.deepEqual(compareImports(legacy, current).blockers.regressed, []);
  assert.deepEqual(compareImports(current, legacy).blockers.regressed, []);
  const worse = evaluation({ ...view, scores: [{ ...view.scores[0], failures: [image, tiles] }] });
  assert.deepEqual(compareImports(current, worse).visual_regressions, [`${view.route}@${view.width}`]);
});

test('a passing verified cell reports nothing; a failed state without strings stays unverified', () => {
  assert.deepEqual(parityCellReports(cell([score([])])), []);
  const blind = parityCellReports(cell([], { verified: false }));
  assert.deepEqual(blind.map((r) => [r.measured, r.evidence]), [[false, cell([], { verified: false })]]);
  // Pending evidence fails closed, and a failing state with no failure strings
  // still fails.
  assert.deepEqual(parityCellReports(cell([], { pending: [{ state: 'baseline' }] })).map((r) => r.measured), [false]);
  assert.deepEqual(parityCellReports(cell([{ state: 'baseline', profile: 'desktop', failures: [], pass: false }])).map((r) => r.measured), [false]);
});

test('a compare navigation 404 is unmeasured, even when another profile scored', () => {
  const reason = 'Error: Observation HTTP 404: http://127.0.0.1:52543/privacy-policy/';
  for (const scores of [[], [score([failures.link])]]) {
    const reports = parityCellReports(cell(scores, { route: '/privacy-policy/', pending: [{ state: 'baseline', reason }, { state: 'baseline', reason }] }));
    assert.deepEqual(reports, [{ measured: false, subject: 'observation_404', evidence: { route: '/privacy-policy/', reasons: [reason] } }]);
  }
});

test('a cell whose source was never observed is unmeasured', () => {
  const reason = 'Error: Source observation missing or ambiguous';
  const reports = parityCellReports(cell([], { route: '/menu/', pending: [{ state: 'baseline', reason }, { state: 'baseline', reason }] }));
  assert.deepEqual(reports, [{ measured: false, subject: 'source_unobserved', evidence: { route: '/menu/', reasons: [reason] } }]);
});

// Compare proved the source replay does not reproduce the frozen capture: a
// measured capture finding for the compare client, under visual_parity's
// measurement, not an unmeasured gap.
const unready = (route, profiles, reasons) => ({
  stage: 'capture', check: 'capture_source_unready', measurement: 'visual_parity', owner_repo: 'data-liberation-agent', subject: 'source_unready',
  evidence: { route, profiles, reasons },
});

test('a cell compare could not make ready on the source is the capture\'s measured finding', () => {
  const reason = 'Error: Source evidence unready: source images pending or failed, source fonts pending or failed';
  const reports = parityCellReports(cell([], { route: '/menu/', pending: [{ state: 'baseline', profile: 'desktop', reason }, { state: 'baseline', profile: 'mobile', reason }] }));
  assert.deepEqual(reports, [unready('/menu/', ['desktop', 'mobile'], [reason])]);
  assert.equal(reports.some((r) => r.measured === false), false);
});

test('a scored profile beside a source-unready profile measures the cell (sdnunca /about/@768, #3545, #3546)', () => {
  const reason = 'Error: Source evidence unready: source motion disagrees with capture';
  const region = 'pixel region 0,144 96x576 (24 tiles) in div';
  const pending = { stage: 'materialization', route: '/about/', viewport: 768, state: 'baseline', profile: 'mobile', reason };
  const reports = parityCellReports(cell([score([region])], { route: '/about/', width: 768, pending: [pending], verified: false }));
  assert.deepEqual(reports.map((r) => [r.subject, r.measured ?? true]), [['first_divergence:div', true], ['source_unready', true]]);
  assert.deepEqual(reports[1], unready('/about/', ['mobile'], [reason]));
  // Pending evidence nothing explains still fails closed as pending_scores.
  const other = { ...pending, reason: 'Error: compare crashed' };
  const mixed = parityCellReports(cell([score([region])], { route: '/about/', width: 768, pending: [pending, other], verified: false }));
  assert.deepEqual(mixed.map((r) => r.subject), ['first_divergence:div', 'pending_scores', 'source_unready']);
  assert.deepEqual(mixed[1].evidence, [other]);
});

test('a cell\'s pixel-level failures are one finding at the first divergence; element failures stay separate (a home page at 1440, #3607)', () => {
  const header = 'pixel region 0,96 1440x48 (30 tiles) in header';
  const regions = [failures.pageHeight, 'pixel region 0,2400 1440x96 (60 tiles) in footer', header, 'pixel region 0,1200 96x48 (2 tiles) in div'];
  const reports = parityCellReports(cell([score([failures.textContent, ...regions, failures.imageGeometry]), { ...score([failures.textPosition]), profile: 'mobile' }]));
  assert.deepEqual(reports.map((r) => [r.subject, r.evidence.count]), [['text_content', 1], ['first_divergence:text_position', 5], ['image_geometry', 1]]);
  const [, grouped] = reports;
  assert.deepEqual(grouped.evidence.first_divergence, { y: 14, subject: 'text_position', failure: failures.textPosition });
  assert.deepEqual(Object.keys(grouped.evidence.regions), ['page_height', 'pixel_region:footer', 'pixel_region:header', 'pixel_region:div', 'text_position']);
  // Without the text run, the earliest region keys the finding.
  assert.equal(parityCellReports(cell([score(regions)]))[0].subject, 'first_divergence:header');
});

test('a distant unchanged pixel band is not counted against the first divergence or reported as a regression after it clears', () => {
  const caption = 'pixel region 48,960 480x48 (10 tiles) in p';
  const carousel = [
    'pixel region 0,2880 720x240 (72 tiles) in section',
    'pixel region 96,3168 480x96 (16 tiles) in div',
    'pixel region 48,3312 48x48 (1 tiles) in div',
  ];
  const evaluation = (failures) => {
    const view = cell([score(failures)], { width: 720 });
    const findings = parityCellReports(view).map(({ subject, evidence }) => ({
      check: 'visual_parity', severity: 'blocker', signature: subject, subject,
      occurrences: [{ route: view.route, width: view.width, evidence }],
    }));
    return { findings, visual: [view] };
  };
  const before = evaluation([caption, ...carousel]);
  const fixed = evaluation(carousel);
  const own = 'first_divergence:p';
  assert.equal(occurrences(before.findings[0]), 1);
  assert.deepEqual(before.findings[0].occurrences[0].evidence.failures, [caption, ...carousel]);
  assert.equal(occurrences(fixed.findings[0]), 3);
  const progress = compareImports(before, fixed, own);
  assert.equal(progress.pass, true);
  assert.deepEqual(progress.blockers.regressed, []);
  // A new view showing the same rectangle is not a measured baseline match.
  const mobile = { ...fixed, visual: [{ ...fixed.visual[0], scores: [score([]), { ...score(carousel), profile: 'mobile' }] }] };
  assert.equal(compareImports(before, mobile, own).pass, false);
  // Even if total tile area drops, genuinely new failures must not be treated
  // as evidence that was already present below the fixed caption.
  const worse = evaluation([...carousel, 'pixel region 0,3408 48x48 (1 tiles) in section']);
  assert.equal(compareImports(before, worse, own).pass, false);
});

test('per-class signatures are distinct, so each class is measured on its own', () => {
  const signature = (subject, owner) => createHash('sha1').update(JSON.stringify(['materialization', 'visual_parity', owner, subject])).digest('hex').slice(0, 12);
  const subjects = parityCellReports(cell([score([failures.title, failures.link, failures.motion, failures.textPosition])]));
  assert.equal(new Set(subjects.map((r) => signature(r.subject, r.owner_repo))).size, subjects.length);
  assert.equal(signature('title', 'static-site-importer') !== signature('title', 'blocks-engine'), true);
});

const asFinding = (reports, signatureOf) => reports.map((r) => ({
  signature: signatureOf(r.subject),
  severity: 'blocker',
  check: 'visual_parity',
  owner_repo: r.owner_repo,
  subject: r.subject,
  occurrences: [{ route: '/', width: 1440, evidence: r.evidence }],
}));

test('fixing the title class moves only its own count (sdnunca / shape)', () => {
  const signatureOf = (subject) => createHash('sha1').update(JSON.stringify(['materialization', 'visual_parity', subject === 'title' ? 'static-site-importer' : 'blocks-engine', subject])).digest('hex').slice(0, 12);
  const motionFailures = Array.from({ length: 3 }, (_, n) => `viewport animation lifecycle unproven: comp-${n}: authored paused CSS animation binding changed`);
  const before = asFinding(parityCellReports(cell([score([failures.title, failures.link, ...motionFailures])])), signatureOf);
  const afterReports = parityCellReports(cell([score([failures.link, ...motionFailures])]));
  const after = asFinding(afterReports, signatureOf);
  const wrap = (findings) => ({ findings, visual: [cell([score([failures.link, ...motionFailures])])] });
  const title = signatureOf('title');
  const progress = compareImports({ findings: before, visual: [cell([score([failures.title, failures.link, ...motionFailures])])] }, wrap(after), title);
  // The title finding is gone entirely, nothing else grew, and no parity
  // failure appeared or was lost: the fix registers as progress.
  assert.deepEqual([progress.pass, progress.own], [true, { before: 1, after: 0 }]);
  assert.deepEqual(progress.blockers.regressed, []);
  const motion = signatureOf('motion');
  const stuck = compareImports({ findings: before, visual: [] }, { findings: after, visual: [] }, motion);
  assert.deepEqual([stuck.pass, stuck.own], [false, { before: 3, after: 3 }]);
  assert.equal(occurrences(after.find((f) => f.signature === motion)), 3);
});

test('pixel regions regress by tile area, not by the block each is labelled with (base44-imb /booking/school-catering/@390)', () => {
  const region = (tiles, block) => `pixel region 0,0 48x48 (${tiles} tiles) in ${block}`;
  const before = [failures.pageHeight, failures.textPosition, region(150, 'core/group'), region(27, 'core/group'), region(5, 'core/paragraph')];
  const regressed = (after) => compareImports({ findings: [], visual: [cell([score(before)])] }, { findings: [], visual: [cell([score(after)])] }).visual_regressions.length > 0;
  for (const [after, expected] of [
    // The page reaches its source height: the bottom regions now fall below every block.
    [[region(114, 'core/group'), region(62, 'page')], false],
    [[region(130, 'core/group'), region(62, 'page')], true],
    [[failures.pageHeight, failures.pageHeight, region(10, 'core/group')], true],
  ]) assert.equal(regressed(after), expected, JSON.stringify(after));
});
