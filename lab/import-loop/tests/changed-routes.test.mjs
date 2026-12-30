// Exercise acceptance scope with real HTTP responses and frozen compare cells.
// A tiny fixture site (tests/fixtures/changed-routes) is served locally, once as
// the base import and once as each candidate, on different ports with fresh
// nonces and cache-busting tokens on every request.
import assert from 'node:assert/strict';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { compareScope, inheritRoutes, servedDigests } from '../changed-routes.mjs';
import { renderedDigests } from '../rendered-digests.mjs';
import { parityCellReports, WIDTHS } from '../checks.mjs';
import { exceptionDisposition } from '../decide.mjs';
import { cellsAtHead, checkHeads, collateralAtHead, collateralResult, findingSignature, nearMiss, ownNotCounted, printedVerdict, refusalFeedback } from '../lib.mjs';
import { acceptanceConfirmation, acceptanceVerdict, refusalIsFinal, regressionLines, stoppedVerdict, trunkConfirmation, unmeasuredLines } from '../acceptance.mjs';
import { importedSourceRoutes } from '../site-metadata.mjs';
import { compareImports } from '../progress.mjs';
import { cookGateEffects } from '../triage-gate.mjs';

const fixtures = new URL('./fixtures/changed-routes/', import.meta.url).pathname;
const tag = '/blog/tags/cam%C3%A9ra/';
const routes = ['/', '/about/', tag, '/contact/'];
const receipt = { skipped_targets: [{ wordpress_route: '/tag/camera/', source_path: 'website/blog/tags/cam%C3%A9ra/index.html' }] };
const mapping = new Map([...importedSourceRoutes([], {}, receipt)].map(([permalink, route]) => [route, permalink]));

// Serves `site` with `overlay` files on top.
async function serve(t, { overlay = null } = {}) {
  const server = http.createServer((request, response) => {
    const pathname = new URL(request.url, 'http://x').pathname;
    const file = [overlay, 'site'].filter(Boolean).map((dir) => path.join(fixtures, dir, pathname.endsWith('/') ? `${pathname}index.html` : pathname)).find((f) => fs.existsSync(f));
    if (!file) { response.writeHead(404).end('not found'); return; }
    const origin = `http://${request.headers.host}`;
    let body = fs.readFileSync(file);
    if (file.endsWith('.html')) {
      body = body.toString('utf8').replaceAll('__ORIGIN_JSON__', origin.replace(/\//g, '\\/')).replaceAll('__ORIGIN__', origin)
        .replaceAll('__NONCE__', randomBytes(5).toString('hex')).replaceAll('__TIME__', String(Date.now() + Math.random()).replace('.', ''))
        .replaceAll('__JWT__', randomBytes(16).toString('base64url'));
    }
    response.writeHead(200, { 'content-type': file.endsWith('.css') ? 'text/css' : file.endsWith('.js') ? 'text/javascript' : 'text/html' }).end(body);
  });
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  t.after(() => server.close());
  return `http://127.0.0.1:${server.address().port}/`;
}

// Compare cells and the findings measureImport reports for them (checks.mjs).
const cell = (route, width, failures = []) => ({ route, width, scores: [{ state: 'baseline', profile: 'desktop', viewport: width, pass: !failures.length, failures }], pending: [], verified: true });
const cells = (failing) => routes.flatMap((route) => WIDTHS.map((width) => cell(route, width, failing[`${route}@${width}`] || [])));
function measure(visual) {
  const findings = new Map();
  for (const c of visual) {
    for (const partial of parityCellReports(c)) {
      const owner = partial.owner_repo;
      const signature = findingSignature('materialization', 'visual_parity', owner, partial.subject);
      const finding = findings.get(signature) || { signature, severity: 'blocker', stage: 'materialization', check: 'visual_parity', owner_repo: owner, subject: partial.subject, evidence: partial.evidence, occurrences: [] };
      finding.occurrences.push({ route: c.route, source_route: c.route, width: c.width, evidence: partial.evidence });
      findings.set(signature, finding);
    }
  }
  return [...findings.values()];
}
const textFailure = 'text 3173 chars !== source 3175';
const pixelFailure = 'pixel region 0,100 1440x200 (4 tiles) in core/group';
const own = findingSignature('materialization', 'visual_parity', 'blocks-engine', 'text_content');
const evaluation = (visual, extra = {}) => ({ routes, visual, findings: measure(visual), coverage: [], ...extra });

test('Cook acceptance scopes shared changes and accepts local proof without a site-wide drop', async (t) => {
  const served_digests = await servedDigests(await serve(t), routes, mapping);
  assert.ok(Object.values(served_digests.routes).every(Boolean));
  const groups = { groups: [{ representative: '/', members: ['/', '/contact/'] }, { representative: '/not-held/', members: ['/about/', tag] }] };
  const findingCells = [{ route: '/contact/', width: 390 }];
  const about = { '/about/@1440': [textFailure, textFailure] };
  const base = evaluation(cells({ ...about, '/contact/@390': [textFailure], [`${tag}@768`]: [pixelFailure] }), { served_digests });
  const local = await servedDigests(await serve(t, { overlay: 'one-route' }), routes, mapping);
  const shared = await servedDigests(await serve(t, { overlay: 'site-wide' }), routes, mapping);
  assert.notEqual(shared.site, served_digests.site);
  assert.deepEqual(shared.routes, served_digests.routes, 'shared asset bytes must not change every local digest');
  const digests = { ...shared, routes: local.routes };
  const scope = compareScope(base, digests, routes, groups, findingCells, WIDTHS, (route) => route);
  assert.deepEqual(scope.finding_cells, findingCells);
  assert.deepEqual(scope.changed_routes, ['/about/']);
  assert.deepEqual(scope.sampled_routes, ['/', '/about/']);
  assert.deepEqual(scope.inherited_routes, [tag]);
  assert.equal(scope.cells.length, 7);
  assert.equal(scope.reason, 'site_inputs_changed');
  const measuredCell = (route, source, width) => scope.cells.some((c) => c.route === source && (width == null || c.width === width));
  for (const { label, defects, missing, repro, countUnchanged, pass } of [
    { label: 'own cells pass while another route keeps the same finding and count', defects: {}, countUnchanged: true, pass: true },
    { label: 'reducer proves a fix masked on the import', defects: { ...about, '/contact/@390': [textFailure] }, repro: { before: 0, after: 1 }, pass: true },
    { label: 'own cell unmeasured despite green repro', defects: about, missing: '/contact/', repro: { before: 0, after: 1 }, pass: false },
    { label: 'sample regresses', defects: { ...about, '/@768': [pixelFailure] }, pass: false },
    { label: 'changed route regresses', defects: { ...about, '/about/@768': [pixelFailure] }, pass: false },
  ]) {
    const measured = evaluation(cells(defects).filter((c) => measuredCell(c.route, c.route, c.width) && c.route !== missing));
    const weight = (occurrences) => ({ signature: 'weight', check: 'page_weight', severity: 'blocker', occurrences });
    const was = countUnchanged ? { ...base, findings: [weight([{ route: '/contact/' }, { route: '/about/' }])] } : base;
    if (countUnchanged) measured.findings = [weight([{ route: '/about/', evidence: { count: 2 } }])];
    const selected = countUnchanged ? { ...scope, finding_cells: [{ route: '/contact/' }] } : scope;
    const merged = inheritRoutes(was, measured, routes, measuredCell, (route, width) => measuredCell(route, route, width));
    assert.equal(merged.visual.find((c) => c.route === tag && c.width === 768), was.visual.find((c) => c.route === tag && c.width === 768));
    const verdict = acceptanceVerdict(was, measured, merged, countUnchanged ? 'weight' : own, selected, repro);
    assert.equal(verdict.pass, pass, label);
    if (countUnchanged) assert.deepEqual(verdict.own_site, { before: 2, after: 2, delta: 0 });
  }
});

test('acceptance compares only visibly changed cells plus the finding and bounded sample', async (t) => {
  const held = ['/', '/finding/', '/one/', '/two/', '/three/', '/four/'];
  const imported = new Map([['/', '/permalink/']]);
  const ownCells = [{ route: '/finding/', width: 390 }];
  const groups = { groups: held.slice(2).map((route) => ({ representative: route })) };
  async function site({ renamed = false, text = 'Demo', target = '/read/', color = 'red', pseudo = 'first', shared = false, fail = false, fadeIn = false } = {}) {
    const server = http.createServer((request, response) => {
      const origin = `http://${request.headers.host}`;
      const name = renamed ? 'renamed' : 'original';
      if (request.url === '/shared.css') return response.writeHead(200, { 'content-type': 'text/css' }).end(`.local::before { content: '${shared ? 'shared change' : 'first'}' }`);
      if (request.url === '/' || (fail && request.url === '/permalink/')) return response.writeHead(404).end();
      const local = request.url === '/permalink/';
      response.writeHead(200, { 'content-type': 'text/html' }).end(`<!doctype html>
        <link rel="stylesheet" href="/shared.css"><style>
        .${name}:not(.local)::before { content: 'first' }
        ${local && pseudo !== 'first' ? `.local::before { content: '${pseudo}' }` : ''}
        @media (min-width: 700px) { .${name} { color: ${local ? color : 'red'} } }
        </style><a class="${name}${local ? ' local' : ''}" href="${origin}${local ? target : '/read/'}?redirect_to=${encodeURIComponent(origin)}&amp;_wpnonce=${randomBytes(5).toString('hex')}">${local ? text : 'Demo'}</a>
        ${local && fadeIn ? `<script>document.querySelector('a').animate([{ opacity: 0 }, { opacity: 1 }], { delay: 750, duration: 150, fill: 'backwards' });</script>` : ''}`);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    t.after(() => { server.close(); server.closeAllConnections(); });
    const url = `http://127.0.0.1:${server.address().port}/`;

    return { url, served_digests: await servedDigests(url, held, imported), rendered_digests: await renderedDigests(url, held, WIDTHS, imported) };
  }
  const base = { routes: held, ...await site() };
  assert.ok(held.every((route) => WIDTHS.every((width) => /^[a-f0-9]{64}$/.test(base.rendered_digests[route][width]))));
  for (const { label, options, changed, sampled = [], missing } of [
    { label: 'class rename', options: { renamed: true }, changed: [] },
    { label: 'delayed fade-in settles to the finished state', options: { fadeIn: true }, changed: [] },
    { label: 'one declaration at two widths', options: { color: 'blue' }, changed: [768, 1440] },
    { label: 'own text', options: { text: 'Edited' }, changed: WIDTHS },
    { label: 'link target', options: { target: '/other/' }, changed: WIDTHS },
    { label: 'pseudo-element', options: { pseudo: 'second' }, changed: WIDTHS },
    { label: 'shared input changes one render without changing local digests', options: { shared: true }, changed: WIDTHS, sampled: held.slice(2, 5) },
    { label: 'missing digest', options: { renamed: true }, missing: true, changed: [390] },
    { label: 'failed render', options: { fail: true }, changed: WIDTHS },
  ]) {
    const candidate = await site(options);
    if (options.fadeIn) {
      const second = await renderedDigests(candidate.url, ['/'], WIDTHS, imported);
      assert.deepEqual(second['/'], candidate.rendered_digests['/'], 'both reads of the fade-in agree');
      assert.deepEqual(second['/'], base.rendered_digests['/'], label);
    }
    if (missing) delete candidate.rendered_digests['/'][390];
    const select = (client = false, capture = false) => compareScope(base, candidate.served_digests, held, groups, ownCells, WIDTHS, (route) => route, client, [], candidate.rendered_digests, capture);
    const scope = select();
    assert.deepEqual(scope.rendered_changed_routes, changed.length ? ['/'] : [], label);
    assert.deepEqual(scope.sampled_routes, sampled, label);
    if (options.shared) assert.deepEqual(scope.changed_routes, [], label);
    assert.deepEqual(scope.visual_cells, [...ownCells, ...changed.map((width) => ({ route: '/', width })),
      ...sampled.flatMap((route) => WIDTHS.map((width) => ({ route, width })))], label);
    if (options.renamed) assert.equal(scope.cells.length, held.length * WIDTHS.length, 'nonvisual checks keep their scope');
    if (options.shared) {
      assert.equal(scope.cells.length, ownCells.length + 4 * WIDTHS.length, 'nonvisual template sample is not capped');
      for (const full of [select(true), select(false, true)]) assert.equal(full.visual_cells.length, held.length * WIDTHS.length, full.reason);
    }
    const state = (visual) => evaluation(visual, { routes: held });
    const previous = state(held.flatMap((route) => WIDTHS.map((width) => cell(route, width))));
    const measured = state(scope.visual_cells.map(({ route, width }) => cell(route, width)));
    const measuredVisual = (route, width) => scope.visual_cells.some((c) => c.route === route && c.width === width);
    const inherited = inheritRoutes(previous, measured, held, () => true, measuredVisual);
    assert.equal(inherited.visual.find((c) => c.route === '/' && c.width === 390),
      (changed.includes(390) ? measured : previous).visual.find((c) => c.route === '/' && c.width === 390), label);
    assert.deepEqual(acceptanceConfirmation(previous, measured, own, scope).visual, [], label);
  }
});

test('acceptance confirms only first-pass flags with a paired scoped measurement', () => {
  const selected = [{ route: '/about/', width: 1440 }, { route: '/contact/', width: 390 }, { route: '/', width: 768 }];
  const scope = { cells: selected, finding_cells: [selected[1]] };
  const editor = { signature: 'controls', check: 'editor_block_controls', measurement: 'editor', severity: 'blocker' };
  const state = ({ ownFails = false, visualFails = false, gap = false } = {}) => evaluation([
    cell('/about/', 1440), cell('/contact/', 390, ownFails ? [textFailure] : []),
    ...(gap ? [] : [cell('/', 768, visualFails ? [pixelFailure] : [])]),
  ], { coverage: [{ check: 'editor', status: 'measured' }] });
  const controls = (evaluation, count) => {
    if (count) evaluation.findings.push({ ...editor, occurrences: [{ route: '/wp-about/', source_route: '/about/', width: 1440, evidence: { count } }] });
    return evaluation;
  };
  const before = controls(state({ ownFails: true }), 2);
  const after = controls(state({ gap: true }), 4);
  const confirmation = acceptanceConfirmation(before, after, own, scope);
  assert.deepEqual(confirmation.cells, [selected[0], selected[2]]);
  for (const { label, count, visualFails, gap, regressions, noise, unmeasured, pass } of [
    { label: 'flags reproduce', count: 5, visualFails: true, regressions: ['controls'], noise: 0, unmeasured: [], pass: false },
    { label: 'flags do not reproduce', count: 3, regressions: [], noise: 2, unmeasured: [], pass: true },
    { label: 'paired visual gap is not a regression or noise', count: 3, gap: true, regressions: [], noise: 1, unmeasured: ['/@768'], pass: false },
  ]) {
    const pair = { ...confirmation, before: controls(state(), 3), after: controls(state({ visualFails, gap }), count) };
    const verdict = acceptanceVerdict(before, after, after, own, scope, null, before, pair);
    assert.deepEqual(verdict.blockers.regressed.map((f) => f.signature), regressions, label);
    assert.deepEqual(verdict.visual_regressions, visualFails ? ['/@768'] : [], label);
    assert.deepEqual(verdict.visual_unmeasured, unmeasured, label);
    assert.equal(verdict.noise.length, noise, label);
    assert.ok(verdict.noise.every((flag) => flag.first && flag.paired), label);
    assert.equal(verdict.pass, pass, label);
  }
});

// An authoring finding on two compared pages and one derived page, which the
// capture holds without a browser reference.
test('a finding on a derived page is judged by its own check, and only where that check opened the page', () => {
  const derived = '/post/derived/', failing = ['/about/', '/contact/', derived];
  const at = (route) => ({ route: `/wp${route}`, source_route: route, width: null });
  // `checks`: what measured the derived page; null when the import does not hold it.
  const state = (parity, { checks = ['authoring_parity'], theme = 0, field = true, gap = false } = {}) => evaluation(cells({}), {
    findings: [
      { signature: 'parity', check: 'authoring_parity', severity: 'blocker', occurrences: parity.map(at) },
      { signature: 'theme', check: 'theme_checks', severity: 'blocker', occurrences: Array.from({ length: theme }, () => ({ route: null, width: null })) },
      ...(gap ? [{ signature: 'gap', check: 'authoring_parity', measured: false, severity: 'blocker', subject: 'authoring_parity', occurrences: [{ route: null, width: null, evidence: 'Timeout' }] }] : []),
    ].filter((f) => f.occurrences.length),
    coverage: ['theme_checks', ...(gap ? [] : ['authoring_parity'])].map((check) => ({ check, status: 'measured' })),
    ...(field ? { derived_routes: checks ? [{ route: derived, checks }] : [] } : {}),
  });
  const same = { schema: 'import-loop/served-digests/v3', site: 'same', routes: Object.fromEntries(routes.map((route) => [route, 'same'])) };
  const unopened = `import-loop-gate unmeasured side=candidate measurement=authoring_parity cells=${derived}@* reason="The check did not open this derived page"`;
  const lostPage = `import-loop-gate unmeasured side=candidate measurement=route cells=${derived}@* reason="The import does not hold this route"`;
  const flag = { theme: 1 };
  for (const { label, before = state(failing), after, retry, trunk, skipped = null, pass, count, unmeasured, removed = 3, lines = [] } of [
    { label: 'all fixed', after: state([]), pass: true, count: 0, unmeasured: false },
    { label: 'all fixed, another flag open on trunk', after: state([], flag), retry: state([], flag), trunk: state(failing, flag), pass: true, count: 0, unmeasured: false },
    { label: 'all fixed, against a trunk evaluated before derived pages were recorded', before: state(failing, { field: false }), after: state([], flag), retry: state([], flag), trunk: state(failing, flag), pass: true, count: 0, unmeasured: false },
    { label: 'a retry opens the page', after: state([], { checks: [], gap: true }), retry: state([]), trunk: null, skipped: 'all_cleared', pass: true, count: 0, unmeasured: false, removed: 0 },
    { label: 'a retry opens the page, against a trunk without the field', before: state(failing, { field: false }), after: state([], { checks: [], gap: true }), retry: state([]), trunk: state(failing), pass: true, count: 0, unmeasured: false, removed: 0 },
    { label: 'a retry does not open the page', after: state([], { checks: [], gap: true }), retry: state([], { checks: [] }), trunk: null, skipped: 'candidate_unmeasured', pass: false, count: 0, unmeasured: true, removed: 0 },
    { label: 'the derived page still fails', after: state([derived]), pass: true, count: 1, unmeasured: false, removed: 2 },
    { label: 'the derived page and another still fail', after: state(failing), pass: false, count: 3, unmeasured: false, removed: 0 },
    { label: 'the derived page was not opened', after: state([], { checks: ['owner_metadata'] }), pass: false, count: 0, unmeasured: true, removed: 2, lines: [unopened] },
    { label: 'the derived page is lost', after: state([], { checks: null }), pass: false, count: 0, unmeasured: true, removed: 2, lines: [lostPage] },
    { label: 'an evaluation without the field holds no derived page', after: state([], { field: false }), pass: false, count: 0, unmeasured: true, removed: 2, lines: [lostPage] },
  ]) {
    const scope = compareScope({ ...before, served_digests: same }, same, routes, null, failing.map(at), WIDTHS, (route) => route, false, [derived]);
    assert.deepEqual(scope.cells.filter((c) => c.source_route === derived || c.route === derived), [at(derived)], `${label}: no visual or editor cell`);
    assert.equal(scope.cells.filter((c) => c.width != null).length, 2 * WIDTHS.length, label);
    const flags = acceptanceConfirmation(before, after, 'parity', scope);
    assert.equal(flags.cells.length > 0, retry !== undefined, `${label}: needs a retry`);
    if (retry) assert.equal(trunkConfirmation(before, scope, flags, retry).skipped, skipped, label);
    const verdict = acceptanceVerdict(before, after, after, 'parity', scope, null, before, retry ? { ...flags, before: trunk, after: retry } : null);
    assert.deepEqual([verdict.pass, verdict.own.after, verdict.own_unmeasured, verdict.visual_unmeasured], [pass, count, unmeasured, []], label);
    // Between passes, too, an occurrence there compares only where both sides measured it.
    const cleared = compareImports(before, after).blockers.removed.find((f) => f.signature === 'parity');
    assert.equal(cleared ? cleared.before - cleared.after : 0, removed, label);
    if (!retry) assert.deepEqual(unmeasuredLines([{ side: 'candidate', state: after, cells: scope.cells }], verdict, 'authoring_parity'), lines, label);
  }
  // Too little improved, with the derived page unopened or not: refused, and the page is named unmeasured.
  for (const [checks, unmeasured] of [[['authoring_parity'], false], [[], true]]) {
    const now = state(['/about/', '/contact/', derived].filter((route) => checks.length || route !== derived).concat('/about/'), { checks });
    const stopped = stoppedVerdict(state(failing), now, now, 'parity', { finding_cells: failing.map(at), cells: failing.map(at) });
    assert.deepEqual([stopped.pass, stopped.own_unmeasured], [false, unmeasured]);
  }
  // Out of scope, a finding on a derived page the import holds is kept, not dropped.
  const [kept] = inheritRoutes(state(failing), state([]), routes, () => false, () => false).findings;
  assert.deepEqual(kept.occurrences, failing.map(at));
});

// What a measurement of a site that stopped answering holds.
const lost = { ...evaluation(['/', '/contact/'].map((route) => ({ ...cell(route, 390), scores: [], verified: false }))), routes: ['/', '/contact/'] };

// Runs gates/accept.mjs with recorded measurements in place of the browser
// checks, and `bash` (the trunk re-import) and `node` (the predicate) logged.
// The stand-in checks serve the site as the real ones do (whileServed), in the
// gate and in the process that measures the pass's site.
// The finding's own check (`own`) sees what `after` does unless it is given.
// A list holds a measurement's successive runs; "outage" is one during which
// the site stops, so it loses every page.
async function runAccept(t, { before, measurements, cells, repro, wpCli = 'false', zip, signature = own, baseSite, candidate, client }) {
  // The imports the gate is given answer; a stopped one is a case of its own.
  const served = await passSite(t);
  candidate ??= served;
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'accept-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const file = (name, content, mode) => { const to = path.join(dir, name); fs.mkdirSync(path.dirname(to), { recursive: true }); fs.writeFileSync(to, content, { mode }); return to; };
  const log = file('calls.log', '');
  file('bin/bash', `#!/bin/sh
if [ "\${1##*/}" = merge-onto.sh ]; then
  exec /bin/bash "$@"
elif [ "\${1##*/}" = client-candidate.sh ]; then
  echo "client $2 $3 $4 \${5##*/} \${6##*/} \${7##*/}" >> ${log}
  mkdir -p "$5" "$7"
  printf '%s' '{"producer":{"package":"@demo/client@1.0.0"}}' > "$5/capture-receipt.json"
  ${client?.fail ? 'exit 1' : ':'}
else
  echo reimport >> ${log}
fi
echo ${served.url}
`, 0o755);
  file('bin/node', `#!/bin/sh\necho predicate >> ${log}\nexit "$(basename "$2")"\n`, 0o755);
  // macOS has no flock: a stand-in that runs the command without the lock.
  if (spawnSync('flock', ['--version']).error) file('bin/flock', '#!/bin/sh\n[ "$1" = --version ] && exit\nshift 2\nexec "$@"\n', 0o755);
  if (client) {
    file('trunk/capture.txt', client.proof === 'green' ? 'present' : 'omitted');
    file('merged/capture.txt', 'present');
    if (client.proof) {
      file('merged/capture.test.ts', 'present');
      file('merged-own-tests', 'capture.test.ts\0');
    }
    const git = (...args) => spawnSync('git', ['-C', path.join(dir, 'trunk'), '-c', 'user.name=t', '-c', 'user.email=t@t', ...args], { encoding: 'utf8' });
    for (const args of [['init', '-q'], ['add', '.'], ['commit', '-qm', 'base']]) assert.equal(git(...args).status, 0);
    // Stand in for npm/Vitest, but execute the same test input against each tree.
    const vitest = file('fixtures/vitest', `#!/bin/sh
side=\${PWD##*/}
side=\${side#regression-}
echo client-test >> ${log}
${client.failure === 'timeout' ? `[ "$side" = ${client.side} ] && exec ${process.execPath} -e 'setInterval(() => {}, 1000)'` : ':'}
${client.failure === 'signal' ? `[ "$side" = ${client.side} ] && kill -KILL "$$"` : ':'}
${client.proof === 'unloadable' ? '[ "$side" = base ] && exit 1' : ':'}
while [ "$1" != --outputFile ]; do shift; done
${process.execPath} -e '
  const fs = require("node:fs");
  const test = process.argv[2];
  const red = fs.readFileSync("capture.txt", "utf8") !== fs.readFileSync(test, "utf8");
  fs.writeFileSync(process.argv[1], JSON.stringify({ numFailedTests: Number(red), testResults: [{ name: require("node:path").resolve(test), assertionResults: [{ fullName: "captures the expected evidence", status: red ? "failed" : "passed" }] }] }));
  process.exitCode = Number(red);
' "$2" "$3"
`, 0o755);
    file('bin/npm', `#!/bin/sh
[ "$1" = ci ] || exit 2
${client.failure === 'install' ? `[ "\${PWD##*/}" = regression-${client.side} ] && exit 1` : ':'}
mkdir -p node_modules/.bin
cp "${vitest}" node_modules/.bin/vitest
`, 0o755);
  }
  const checks = file('checks.mjs', `import fs from 'node:fs';
import { basename, dirname, join } from 'node:path';
import { whileServed } from ${JSON.stringify(new URL('../studio.mjs', import.meta.url).href)};
export const WIDTHS = [390];
const measurements = ${JSON.stringify({ own: measurements.after, ...measurements })};
export const checkImport = (args, { serve = true } = {}) => whileServed(args, async () => {
  const phase = basename(args.out), scope = args['check-scope'], turns = join(dirname(args.site), 'turns.log');
  fs.appendFileSync(${JSON.stringify(log)}, phase + '\\n');
  if (${Boolean(client)}) {
    const trunk = ['confirm-before', 'release-before'].includes(phase);
    const capture = fs.realpathSync(join(args.source, fs.readdirSync(args.source)[0]));
    const receipt = JSON.parse(fs.readFileSync(join(capture, 'capture-receipt.json')));
    if (receipt.producer.package !== (trunk ? '@demo/client@1.0.0' : '@demo/client@2.0.0') || (trunk ? args['client-package'] !== null || capture !== join(${JSON.stringify(dir)}, 'base-site-capture') : args['client-package'] === null)) throw new Error('wrong source or package');
    if (phase === 'release-before' && args['reuse-visual'] !== join(dirname(args.out), 'confirm-before')) throw new Error('release did not reuse the scoped measurement');
  }
  const selected = typeof scope !== 'function' ? scope : await scope({ digests: { site: 'same', routes: {} }, routes: ['/', '/contact/'], templateReport: null, routeForUrl: (route) => route });
  if (fs.existsSync(turns)) {
    fs.appendFileSync(turns, 'start ' + process.pid + '\\n');
    await new Promise((resolve) => setTimeout(resolve, 500));
    fs.appendFileSync(turns, 'end ' + process.pid + '\\n');
  }
  fs.mkdirSync(args.out, { recursive: true });
  const runs = [measurements[phase]].flat(), nth = fs.readFileSync(${JSON.stringify(log)}, 'utf8').split('\\n').filter((line) => line === phase).length;
  let measured = runs[Math.min(nth, runs.length) - 1];
  if (measured === 'outage') {
    await fetch(args['wp-url'] + '/stop');
    measured = ${JSON.stringify(lost)};
  }
  fs.writeFileSync(join(args.out, 'findings.json'), JSON.stringify(measured));
  fs.writeFileSync(join(args.out, 'scope.json'), JSON.stringify(selected));
  return { measuredResult: measured, result: measured };
}, serve);`);
  const stub = file('stub.mjs', `import { registerHooks, syncBuiltinESMExports } from 'node:module';
${client?.failure === 'timeout' ? `
import child from 'node:child_process';
const spawn = child.spawn;
child.spawn = (command, args, options) => spawn(command, args,
  command.endsWith('/regression-${client.side}/node_modules/.bin/vitest') ? { ...options, timeout: 100 } : options);
syncBuiltinESMExports();
` : ''}
registerHooks({ resolve: (specifier, context, next) => ((specifier === '../checks.mjs' && context.parentURL?.endsWith('/gates/accept.mjs')) || (specifier.startsWith('file:') && specifier.endsWith('/lab/import-loop/checks.mjs'))
  ? { url: ${JSON.stringify(`file://${checks}`)}, shortCircuit: true } : next(specifier, context)) });`);
  const out = path.join(dir, 'out');
  const baseFindings = file('base.json', JSON.stringify(before));
  const argv = [new URL('../gates/accept.mjs', import.meta.url).pathname,
    '--base-findings', baseFindings, '--capture', path.dirname(file('capture/capture-receipt.json', JSON.stringify({ producer: { package: '@demo/client@2.0.0' } }))), '--url', 'https://example.com/',
    ...(client ? ['--base-capture', path.dirname(file('frozen/capture-receipt.json', JSON.stringify({ producer: { package: '@demo/client@1.0.0' } })))] : []),
    '--candidate-url', candidate.url, '--candidate-site', candidate.site, '--signature', signature, '--cells', JSON.stringify(cells), '--wp-cli', wpCli, '--out', out,
    '--prepare-base-transformer', path.join(dir, 'trunk'), '--prepare-base-site', path.join(dir, 'base-site'),
    ...(baseSite ? ['--base-site', path.join(dir, 'other-base'), '--base-url', served.url] : []),
    ...(client ? ['--client-repo', path.join(dir, 'trunk'), '--client-tests', path.join(dir, 'merged-own-tests'), '--candidate-tree', path.join(dir, 'merged'), '--candidate-spec', JSON.stringify({ slot: 'client', paths: ['.'] }), '--base-pin', 'HEAD'] : []),
    // The stand-in predicate exits with its transformer's name.
    ...(repro ? ['--repro', file('repro.json', JSON.stringify({ subject: 'text_content', check: 'visual_parity', cell: cells[0] })), '--base-transformer', `/${repro[0]}`, '--candidate-transformer', `/${repro[1]}`, ...(zip ? ['--ssi-zip', zip] : [])] : []),
  ];
  const env = { ...process.env, NODE_OPTIONS: `--import=${stub}`, PATH: `${path.join(dir, 'bin')}${path.delimiter}${process.env.PATH}`, IMPORT_LOOP_STUDIO_HOME: dir, ...(client ? { IMPORT_LOOP_CLIENT_PACKAGE: '@demo/client@2.0.0', IMPORT_LOOP_STUDIO: '/dev/null', IMPORT_LOOP_ACCEPTANCE_FINDINGS: baseFindings, SSI_ZIP: file('ssi.zip', '') } : {}) };
  const child = spawn(process.execPath, argv, { env });
  const run = { stdout: '', stderr: '' };
  for (const stream of ['stdout', 'stderr']) child[stream].on('data', (chunk) => { run[stream] += chunk; });
  run.status = await new Promise((resolve) => child.on('close', resolve));
  const verdict = path.join(out, 'acceptance.json');
  assert.ok(fs.existsSync(verdict) || /gate transport failed/.test(run.stderr), run.stderr);
  if (client) for (const name of ['base-site', 'base-site-capture']) assert.equal(fs.existsSync(path.join(dir, name)), false, `${name} was cleaned up`);
  const scopeOf = (name) => { const at = path.join(out, name, 'scope.json'); return fs.existsSync(at) ? JSON.parse(fs.readFileSync(at, 'utf8')) : null; };
  const trunkCells = scopeOf('confirm-before')?.flatMap((entry) => entry.cells.map((c) => `${c.route}@${c.width ?? '*'}`)) ?? null;
  const calls = () => fs.readFileSync(log, 'utf8').trim().split('\n');
  const initialCalls = calls();
  const cached = client?.repeat && spawnSync(process.execPath, [...argv, '--cache-only', '1'], { env, encoding: 'utf8', timeout: 60_000 });
  if (cached) {
    assert.match(cached.stdout, /homeboy-gate-verdict final/);
    file('merged/capture.txt', 'another patch');
    const miss = spawnSync(process.execPath, [...argv, '--cache-only', '1'], { env, encoding: 'utf8', timeout: 60_000 });
    assert.equal(miss.status, 3, 'a changed patch does not inherit the refusal');
  }
  return { run, trunkCells, ownScope: scopeOf('own'), retryScope: scopeOf('confirm-after'), releaseScope: scopeOf('release-before'),
    calls: initialCalls, reused: cached && { status: cached.status, calls: calls() }, result: fs.existsSync(verdict) ? JSON.parse(fs.readFileSync(verdict, 'utf8')) : null };
}

// A pass's own site: its server, and the Studio that starts and stops it.
async function passSite(t, { running = true, starts = true, status = 200 } = {}) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'accept-pass-'));
  const site = path.join(root, 'site'), log = path.join(root, 'studio.log'), studio = path.join(root, 'studio');
  fs.mkdirSync(site);
  fs.writeFileSync(path.join(site, 'wp-config.php'), '<?php');
  fs.writeFileSync(log, '');
  // Studio's commands return once the server is up or down.
  const server = http.createServer((request, response) => {
    if (request.url === '/stop') { response.end(); up = false; return; }
    if (request.url === '/start') { response.end(); up = true; return; }
    if (!up) { request.socket.destroy(); return; }
    response.writeHead(status).end('ok');
  });
  let up = running;
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const url = `http://127.0.0.1:${server.address().port}`;
  fs.writeFileSync(studio, `#!/bin/sh\necho "$1 $2" >> ${log}\n${starts ? '' : '[ "$2" = start ] && exit 3\n'}exec ${process.execPath} -e 'fetch(process.argv[1])' "${url}/$2"\n`, { mode: 0o755 });
  t.after(() => { server.closeAllConnections(); server.close(); fs.rmSync(root, { recursive: true, force: true }); });
  return { root, site, url, wpCli: `${studio} wp`, up: () => up, studio: () => fs.readFileSync(log, 'utf8').trim().split('\n').filter(Boolean) };
}

test('acceptance confirms on the pass\'s own trunk site, and imports trunk only without it', async (t) => {
  const contact = { route: '/contact/', width: 390 };
  const state = (failing = {}) => evaluation(['/', '/contact/'].map((route) => cell(route, 390, failing[route])), { routes: ['/', '/contact/'] });
  const red = state({ '/contact/': [textFailure] });
  // The difference is still there on the candidate retry, and trunk shows it too.
  const flaky = { '/': [pixelFailure] };
  const input = (pass, extra) => ({ cells: [contact], wpCli: pass.wpCli, before: { ...red, host: os.hostname(), site: pass.site, wp_url: pass.url, ...extra },
    measurements: { after: state(flaky), 'confirm-before': state({ ...flaky, '/contact/': [textFailure] }), 'confirm-after': state(flaky) } });
  const trunkLine = (run) => run.stdout.split('\n').filter((line) => line.includes('phase=confirmation_trunk ')).map((line) => line.replace(/seconds=\d+$/, 'seconds=N'));
  for (const { label, site = {}, extra, gone, reason, studio = [] } of [
    { label: 'a serving site is left running' },
    { label: 'a stopped site is started and stopped again', site: { running: false }, studio: ['site start', 'site stop'] },
    { label: 'a site that does not start', site: { running: false, starts: false }, studio: ['site start'], reason: 'site_not_serving' },
    { label: 'a site that answers with a server error', site: { status: 503 }, reason: 'site_not_serving' },
    { label: 'a site that is gone', gone: true, reason: 'site_missing' },
    { label: 'a pass from another host', extra: { host: 'the-controller' }, reason: 'other_host' },
  ]) await t.test(label, async (t) => {
    const pass = await passSite(t, site);
    if (gone) fs.rmSync(pass.site, { recursive: true });
    const { run, calls, result } = await runAccept(t, input(pass, extra));
    assert.deepEqual(calls, ['own', 'after', 'confirm-after', ...(reason ? ['reimport'] : []), 'confirm-before'], run.stderr);
    assert.equal(result.pass, true);
    assert.deepEqual(trunkLine(run), [`import-loop-gate phase=confirmation_trunk trunk=${reason ? `import reason=${reason}` : 'pass_site'} seconds=N`]);
    // The pass's site stays as it was: its files, and running or not.
    assert.deepEqual(gone ? [] : fs.readdirSync(pass.site), gone ? [] : ['wp-config.php']);
    assert.equal(pass.up(), site.running ?? true);
    assert.deepEqual(pass.studio(), studio);
  });

  await t.test('two confirmations on one pass take turns, and the wait fails neither', { skip: spawnSync('flock', ['--version']).error && 'no flock' }, async (t) => {
    const pass = await passSite(t, { running: false });
    const turns = path.join(pass.root, 'turns.log');
    fs.writeFileSync(turns, '');
    const runs = await Promise.all([1, 2].map(() => runAccept(t, input(pass))));
    assert.deepEqual(runs.map(({ run, result }) => [run.status, result.pass, trunkLine(run).length]), [[0, true, 1], [0, true, 1]]);
    assert.ok(runs.every(({ calls }) => !calls.includes('reimport')));
    const [first, second, third, fourth] = fs.readFileSync(turns, 'utf8').trim().split('\n').map((line) => line.split(' '));
    assert.deepEqual([first[0], second, third[0], fourth], ['start', ['end', first[1]], 'start', ['end', third[1]]]);
    assert.deepEqual(pass.studio(), ['site start', 'site stop', 'site start', 'site stop']);
  });
});

test('client acceptance attributes differences to the candidate only against the release re-export', async (t) => {
  const contact = { route: '/contact/', width: 390 };
  const state = ({ finding, extra } = {}) => evaluation([cell('/', 390, extra ? [pixelFailure] : []), cell('/contact/', 390, finding ? [textFailure] : []), cell('/about/', 390)], { routes: ['/', '/contact/', '/about/'] });
  const pass = await passSite(t);
  for (const { label, extra = true, base, fail, otherHost, unfixed, proof, exit, regressions = [], shared } of [
    { label: 'both re-exports show the difference', base: { finding: true, extra: true }, exit: 0 },
    { label: 'only the candidate shows the difference', base: { finding: true }, exit: 1, regressions: ['/@390'] },
    { label: 'only the candidate clears the own finding, without running its test', extra: false, base: { finding: true }, proof: 'green', exit: 0 },
    { label: 'the unchanged client also clears the own finding', extra: false, base: {}, exit: 1, shared: true },
    { label: 'the release cannot re-export or import', fail: true, exit: 2 },
    { label: 'the pass ran on another host', otherHost: true, base: { finding: true, extra: true }, exit: 0 },
    { label: 'the candidate does not improve its own finding and its test passes on base', unfixed: true, proof: 'green', exit: 1 },
  ]) await t.test(label, async (t) => {
    const before = { ...state({ finding: true }), host: otherHost ? 'the-controller' : os.hostname(), site: pass.site, wp_url: pass.url };
    const after = state({ extra, finding: unfixed });
    const { run, calls, trunkCells, ownScope, retryScope, result } = await runAccept(t, { client: { fail, proof }, before, cells: [contact], wpCli: pass.wpCli,
      measurements: { after, 'confirm-after': after, 'confirm-before': state(base) } });
    const { exit: compared, report } = collateralResult(run);
    assert.equal(compared, exit, run.stdout + run.stderr);
    assert.deepEqual(calls.filter((call) => call.startsWith('client ')).map((call) => call.replace(/\S+\/frozen/, 'frozen')),
      unfixed ? [] : ['client @demo/client@1.0.0 https://example.com/ frozen base-site-capture trunk base-site']);
    if (fail) {
      assert.equal(result, null);
      assert.match(run.stderr, /Error: gate transport failed: base_client_reexport/);
      return;
    }
    assert.deepEqual(result.visual_regressions, regressions);
    assert.deepEqual(ownScope, [{ cells: [contact], check: 'visual_parity', signature: own }]);
    if (unfixed) {
      assert.deepEqual(calls, ['own', 'client-test', 'client-test']);
      assert.match(result.own_reason, /regression test/);
      return;
    }
    assert.match(run.stdout, /phase=confirmation_trunk trunk=base_client_reexport seconds=\d+/);
    if (otherHost) assert.match(run.stdout, /phase=base_reimport reason=other_host seconds=\d+/);
    assert.deepEqual(trunkCells, [...(extra ? ['/@390'] : []), '/contact/@390']);
    assert.deepEqual(retryScope?.map(({ cells }) => cells), extra ? [[{ route: '/', width: 390 }], [contact]] : undefined);
    assert.ok(!calls.includes('client-test'), 'a re-export proof needs no test');
    if (result.pass) assert.equal(result.own_proof, 'client_reexport');
    assert.equal(calls.includes('confirm-after'), extra);
    if (extra) assert.ok(calls.indexOf('confirm-after') < calls.indexOf('confirm-before'));
    assert.equal(result.pass, exit === 0);
    assert.equal(result.own_proved, !shared);
    if (shared) {
      const reason = 'the unchanged client also clears the finding when it re-exports the same capture';
      assert.match(result.own_reason, new RegExp(`${reason}; .*regression test`));
      assert.match(refusalFeedback({ url: 'https://example.com/pull/1', headRefOid: 'a1b2c3d4e5f6' }, report).join('\n'), new RegExp(reason));
    }
  });
});

test('client regression infrastructure failures stop acceptance without a verdict', async (t) => {
  const cells = [{ route: '/contact/', width: 390 }];
  const routes = ['/', '/contact/'];
  const red = evaluation([cell('/', 390), cell('/contact/', 390, [textFailure])], { routes });
  const green = evaluation(routes.map((route) => cell(route, 390)), { routes });
  for (const { side, failure, detail, shared } of [
    { side: 'base', failure: 'install', detail: 'npm ci exited 1' },
    { side: 'candidate', failure: 'install', detail: 'npm ci exited 1' },
    { side: 'base', failure: 'timeout', detail: 'vitest timed out' },
    { side: 'candidate', failure: 'timeout', detail: 'vitest timed out', shared: true },
    { side: 'base', failure: 'signal', detail: 'vitest killed by SIGKILL' },
  ]) await t.test(`${failure} on ${side}`, async (t) => {
    const after = shared ? green : red;
    const { run, result } = await runAccept(t, { before: { ...red, host: os.hostname() }, cells,
      client: { proof: 'red', failure, side }, measurements: { after, 'confirm-after': after, 'confirm-before': after } });
    assert.equal(run.status, 1, run.stdout + run.stderr);
    assert.equal(result, null, run.stdout + run.stderr);
    assert.match(run.stderr, new RegExp(`^Error: gate transport failed: client_regression_test: ${side} ${detail}$`, 'm'));
    assert.match(run.stdout, new RegExp(`phase=acceptance_stopped reason=client_regression_test side=${side}\\n`));
  });
});

test('client acceptance uses a red/green test when re-export cannot prove the fix', async (t) => {
  const routes = ['/', '/contact/', '/about/'];
  const green = evaluation(routes.map((route) => cell(route, 390)), { routes });
  const worse = { ...green, visual: green.visual.map((view) => view.route === '/' ? cell('/', 390, [pixelFailure]) : view) };
  const blind = { ...green, visual: green.visual.map((view) => view.route === '/contact/' ? { ...view, verified: false, scores: [] } : view) };
  for (const { label, proof, check = 'capture_routes_omitted', extra = green, release = green, prior = green, pass = false, repeat = false, persists = true } of [
    { label: 'both exports clear a visual finding but a test proves the fix', check: 'capture_reference_unscoped', proof: 'red', pass: true, persists: false },
    { label: 'a reference fault persists but a test proves the fix', check: 'capture_reference_unscoped', proof: 'red', pass: true },
    { label: 'an export fault persists but a test proves the fix', check: 'capture_route_unexported', proof: 'red', pass: true },
    { label: 'a source cell was already unready on the pass', check: 'capture_source_unready', proof: 'red', prior: blind, extra: blind, release: blind, pass: true },
    { label: 'there is no changed test' },
    { label: 'the changed test also passes on base', proof: 'green' },
    { label: 'the changed test cannot load on base', proof: 'unloadable' },
    { label: 'both exports clear without a test to distinguish them', repeat: true, persists: false },
    { label: 'a visual regression still refuses', check: 'capture_reference_unscoped', proof: 'red', extra: worse },
    { label: 'a regression visible only against the release still refuses', proof: 'red', extra: worse, prior: worse },
    { label: 'an unmeasured cell still refuses', proof: 'red', extra: lost },
    { label: 'an unmeasured release cell still refuses', proof: 'red', release: lost },
    { label: 'a lost page still refuses', proof: 'red', extra: { ...green, routes: ['/'], visual: [cell('/', 390)] } },
  ]) await t.test(label, async (t) => {
    const cells = check === 'capture_routes_omitted' ? [{ route: null, width: null }] : [{ route: '/contact/', width: 390 }];
    const finding = { signature: own, check, stage: 'capture', severity: 'blocker', occurrences: cells,
      ...(['capture_source_unready', 'capture_reference_unscoped'].includes(check) ? { measurement: 'visual_parity' } : {}) };
    const before = { ...prior, host: os.hostname(), findings: [finding] };
    const retained = (state) => persists ? { ...state, findings: [finding] } : state;
    const { run, result, calls, reused, trunkCells, retryScope, releaseScope } = await runAccept(t, { before, cells, client: { proof, repeat },
      measurements: { after: retained(extra), 'confirm-after': retained(extra), 'confirm-before': retained(release), 'release-before': retained(release) } });
    assert.equal(run.status, pass ? 0 : 1, run.stdout + run.stderr);
    assert.equal(result.pass, pass);
    if (pass) {
      assert.equal(result.own_proof, 'client_regression_test');
      assert.deepEqual(result.own_site, { before: 1, after: 1, delta: 0 });
      assert.equal(calls.filter((call) => call.startsWith('client ')).length, 1);
      const order = calls.filter((call) => ['own', 'after', 'client-test', 'confirm-before', 'release-before'].includes(call));
      assert.deepEqual(order, persists ? ['own', 'client-test', 'client-test', 'after', 'confirm-before']
        : ['own', 'after', 'confirm-before', 'client-test', 'client-test', 'release-before']);
      if (persists) assert.deepEqual(trunkCells, ['null@*']);
      else {
        assert.deepEqual(trunkCells, ['/contact/@390']);
        assert.deepEqual(releaseScope, [{ cells: [{ route: null, width: null }] }]);
      }
    }
    if (extra === worse && prior === green) {
      assert.deepEqual(retryScope?.map(({ cells }) => cells), [[{ route: '/', width: 390 }], cells]);
      assert.deepEqual(trunkCells, ['null@*']);
      assert.equal(result.client_regression, 'release_reexport');
    }
    if (!proof || proof === 'green' || proof === 'unloadable') assert.match(result.own_reason, /test.*fails on the base.*passes on the candidate/);
    if (proof === 'unloadable') assert.deepEqual(result.own_repro, { before: null, after: null });
    if (repeat) {
      assert.match(result.own_reason, /unchanged client also clears/);
      assert.deepEqual(reused, { status: 1, calls });
    }
  });
});

test('a site that stops answering is not evidence against the candidate', async (t) => {
  const contact = { route: '/contact/', width: 390 };
  const state = (failing = {}) => evaluation(['/', '/contact/'].map((route) => cell(route, 390, failing[route])), { routes: ['/', '/contact/'] });
  const red = state({ '/contact/': [textFailure] }), green = state();
  // `stopped`: the side whose site ended the gate. `exit`: what triage reads (2: not compared).
  for (const { label, site, measurements, trunk = false, calls, exit, stopped, restarts = 0 } of [
    { label: 'dies and comes back', measurements: { own: green, after: ['outage', green] }, calls: ['own', 'after', 'after'], exit: 0, restarts: 1 },
    { label: 'stays dead', site: { starts: false }, measurements: { own: 'outage' }, calls: ['own'], exit: 2, stopped: 'candidate', restarts: 1 },
    { label: 'dies again on the repeat', measurements: { own: 'outage' }, calls: ['own', 'own'], exit: 2, stopped: 'candidate', restarts: 2 },
    { label: 'answers 5xx', site: { status: 503 }, measurements: { own: lost, after: lost, 'confirm-after': lost }, calls: ['own', 'after', 'confirm-after'], exit: 1 },
    { label: 'trunk stays dead', trunk: true, measurements: { own: green, after: green, before: 'outage' }, calls: ['own', 'after', 'before'], exit: 2, stopped: 'trunk' },
  ]) await t.test(label, async (t) => {
    const candidate = await passSite(t, site);
    const { run, calls: ran, result } = await runAccept(t, { before: red, cells: [contact], candidate, wpCli: candidate.wpCli, baseSite: trunk, measurements });
    assert.deepEqual([ran, collateralResult(run).exit, result?.pass ?? null], [calls, exit, { 0: true, 1: false }[exit] ?? null], run.stderr);
    assert.equal(candidate.studio().filter((call) => call === 'site start').length, restarts);
    // The line Homeboy classifies as an environment failure (gate_environment_error).
    assert.equal(/^Error: gate transport failed: site_not_serving: /m.test(run.stderr), Boolean(stopped), run.stderr);
    assert.equal(run.stdout.includes(`phase=acceptance_stopped reason=site_not_serving side=${stopped}\n`), Boolean(stopped), run.stdout);
  });
});

test('acceptance decides the candidate\'s own finding first and stops when it did not improve', async (t) => {
  const home = { route: '/', width: 1440 }, contact = { route: '/contact/', width: 390 }, site = { route: null, width: null };
  const finding = (check, measurement, at, count = 1) => ({ signature: 'own', check, measurement, severity: 'blocker', occurrences: [at].flat().map((o) => ({ ...o, source_route: o.route, evidence: { count } })) });
  const gap = (measurement, at) => ({ ...finding(measurement, measurement, at), signature: 'gap', measured: false });
  const others = [{ signature: 'weight', check: 'page_weight', severity: 'blocker', occurrences: [{ route: '/' }] }];
  const coverage = ['import_report', 'visual_parity', 'editor', 'theme_checks', 'authoring_parity', 'page_weight'].map((check) => ({ check, status: 'measured' }));
  const state = (findings, failing = {}) => {
    const measured = evaluation([cell('/', 390, failing['/']), cell('/contact/', 390)], { routes: ['/', '/contact/'], coverage });
    return { ...measured, findings: [...measured.findings, ...findings] };
  };
  // The own check alone: nothing else was measured.
  const alone = (findings, visual = []) => ({ ...state(findings), visual, coverage: [] });
  const everywhere = ['/@390', '/contact/@390'], full = ['own', 'after'];
  // Every family's check runs alone. `scope`: the cells it opens.
  for (const { label, check, measurement = check, at, scope, visual } of [
    { label: 'visual', check: 'visual_parity', at: contact, scope: ['/contact/@390'], visual: [cell('/contact/', 390)] },
    { label: 'capture source', check: 'capture_source_unready', measurement: 'visual_parity', at: contact, scope: ['/contact/@390'], visual: [cell('/contact/', 390)] },
    { label: 'capture', check: 'capture_route_gated', at: { route: '/contact/', width: null }, scope: ['/contact/@*', '/contact/@390'] },
    { label: 'editor', check: 'editor_block_controls', measurement: 'editor', at: home, scope: ['/@1440'] },
    { label: 'site-wide editor', check: 'editor_invalid_block', measurement: 'editor', at: site, scope: everywhere },
    { label: 'theme', check: 'theme_css_weight', measurement: 'theme_checks', at: { route: '/', width: null }, scope: ['/@*', '/@390'] },
    { label: 'performance', check: 'page_weight', at: { route: '/contact/', width: null }, scope: ['/contact/@*', '/contact/@390'] },
    { label: 'site-wide performance', check: 'import_wall', at: site, scope: everywhere },
    { label: 'site-wide import report', check: 'theme_scorecard_template_economy', measurement: 'import_report', at: site, scope: everywhere },
    { label: 'authoring, which compares pages', check: 'authoring_parity', at: { route: '/contact/', width: null }, scope: [...everywhere, '/contact/@*'] },
  ]) await t.test(`${label}: unchanged, improved, fixed`, async (t) => {
    const before = state([finding(check, measurement, at, 3), ...others]);
    const input = { before, cells: [at], signature: 'own' };
    const refused = await runAccept(t, { ...input, measurements: { own: alone([finding(check, measurement, at, 3)], visual) } });
    assert.deepEqual([refused.calls, refused.run.status, refused.result.own, refused.result.own_proved], [['own'], 1, { before: 3, after: 3 }, false], refused.run.stderr);
    assert.deepEqual(refused.ownScope.map(({ cells: opened, ...entry }) => ({ ...entry, cells: opened.map((c) => `${c.route}@${c.width ?? '*'}`).sort() })), [{ check: measurement, signature: 'own', cells: [...scope].sort() }]);
    const skipped = [...new Set([...coverage.map((c) => c.check), 'page_weight'])].filter((name) => name !== measurement).sort();
    assert.equal(refused.result.skipped.reason, 'own_finding_not_proved');
    assert.deepEqual(refused.result.skipped.checks, skipped);
    assert.ok(refused.run.stdout.includes(`import-loop-gate phase=acceptance_stopped reason=own_finding_not_proved skipped=${skipped.join(',')} `), refused.run.stdout);
    // What was not measured is not reported as cleared or unchanged.
    assert.deepEqual(refused.result.blockers, { removed: [], regressed: [], unchanged: [], newly_measured: [] });
    const { exit, report } = collateralResult(refused.run);
    assert.equal(exit, 1);
    assert.match(refusalFeedback({ url: 'https://example.com/pull/1', headRefOid: 'a1b2c3d4e5f6' }, report).join('\n'), /count 3 occurrences before and 3 after[\s\S]*neither cleared nor unchanged/);
    assert.equal(nearMiss({ cells: [], collateral: report }), null);

    // Improved with occurrences left: the whole scope is measured before it passes.
    const fewer = finding(check, measurement, at, 2);
    const improved = await runAccept(t, { ...input, measurements: { own: alone([fewer], visual), after: state([fewer, ...others]) } });
    assert.deepEqual([improved.calls, improved.result.pass, improved.result.own], [full, true, { before: 3, after: 2 }], improved.run.stderr);

    const fixed = await runAccept(t, { ...input, measurements: { own: alone([], visual), after: state(others) } });
    assert.deepEqual([fixed.calls, fixed.result.pass, 'skipped' in fixed.result], [full, true, false], fixed.run.stderr);
  });

  const editor = finding('editor_block_controls', 'editor', home);
  const before = state([editor, ...others]);
  await t.test('fixed, with a regression elsewhere', async (t) => {
    const worse = state(others, { '/': [pixelFailure] });
    const { calls, result } = await runAccept(t, { before, cells: [home], signature: 'own', measurements: { own: alone([]), after: worse, 'confirm-after': worse, 'confirm-before': state(others) } });
    assert.deepEqual([calls, result.pass, result.own_proved, result.visual_regressions], [[...full, 'confirm-after', 'reimport', 'confirm-before'], false, true, ['/@390']]);
  });
  await t.test('unmeasured in its own cells', async (t) => {
    const { calls, result } = await runAccept(t, { before, cells: [home], signature: 'own', measurements: { own: alone([gap('editor', home)]), after: state(others) } });
    assert.deepEqual([calls, result.pass], [full, true]);
  });
  for (const [label, base] of [['not in the base', state(others)], ['unmeasured in the base', state([{ ...editor, measured: false }, ...others])]]) await t.test(`${label}: the whole scope`, async (t) => {
    const { calls, run } = await runAccept(t, { before: base, cells: [home], signature: 'own', measurements: { after: state(others), 'confirm-after': state(others), 'confirm-before': base } });
    assert.equal(calls[0], 'after');
    assert.match(run.stdout, /phase=acceptance_own_finding skipped=finding_\w+ scope=full/);
  });
  await t.test('a base from another host refuses only on this host\'s count', async (t) => {
    const { calls, result } = await runAccept(t, { before, cells: [home], signature: 'own', baseSite: true, measurements: { own: alone([editor]), 'own-before': alone([editor]) } });
    assert.deepEqual([calls, result.own], [['own', 'own-before'], { before: 1, after: 1 }]);
  });
  await t.test('a failed reduced page', async (t) => {
    const { calls, result, run } = await runAccept(t, { before, cells: [home], signature: 'own', repro: [0, 0], measurements: {} });
    assert.deepEqual([calls, result.own, result.own_repro, result.own_unmeasured], [['predicate', 'predicate'], { before: 1, after: null }, { before: 0, after: 0 }, true]);
    assert.ok(result.skipped.checks.includes('editor'));
    const refuted = { pr: 'pr', cells: [], collateral: collateralResult(run).report };
    assert.deepEqual([nearMiss(refuted), ownNotCounted(refuted)], [null, true]);
    // It may have improved its finding, so an exception does not close it.
    const [{ keep, close }] = exceptionDisposition([{ excepted: true, refuted, near: nearMiss(refuted), not_counted: ownNotCounted(refuted) }]);
    assert.deepEqual([keep, close], [false, false]);
  });
});

test('acceptance confirms other differences only while its own finding can still be proved', async (t) => {
  const contact = { route: '/contact/', width: 390 };
  const controls = (count) => ({ signature: 'controls', check: 'editor_block_controls', measurement: 'editor', severity: 'blocker', occurrences: [{ route: '/', source_route: '/', width: 390, evidence: { count } }] });
  // `red`: the views showing the own finding. `views`: those declared at 390px;
  // the reference declares both profiles at another width.
  const state = ({ red = [], gap = false, side = false, views = ['desktop'] } = {}) => {
    const at390 = (route, failing) => ({ ...cell(route, 390), declared_views: views.map((profile) => ({ profile, state: 'baseline' })), declared_elsewhere: ['desktop', 'mobile'],
      scores: views.map((profile) => ({ ...cell(route, 390, failing(profile)).scores[0], profile })) });
    const visual = [at390('/', (profile) => (side && profile === 'desktop' ? [pixelFailure] : [])), { ...at390('/contact/', (profile) => (red.includes(profile) ? [textFailure] : [])), verified: !gap }];
    const measured = evaluation(visual, { routes: ['/', '/contact/'], coverage: [{ check: 'editor', status: 'measured' }] });
    return { ...measured, findings: [...measured.findings, controls(side ? 4 : 2)] };
  };
  const cleared = ['own', 'after', 'confirm-after'];
  const confirmed = [...cleared, 'reimport', 'confirm-before'];
  const red = ['desktop'], both = ['desktop', 'mobile'], drops = ['/', '/contact/'];
  const clean = { 'confirm-before': state({ red }), 'confirm-after': state() };
  for (const { label, before = state({ red }), after, pair = clean, repro, calls, pass, regressed = [], visual = [], dropped = [], skipped = false, stopped = false, reason = '' } of [
    { label: 'own finding still in a measured cell', after: state({ red, side: true }), calls: ['own'], pass: false, stopped: true },
    { label: 'own finding cleared, differences do not reproduce', after: state({ side: true }), calls: cleared, pass: true },
    { label: 'own finding cleared, differences reproduce', after: state({ side: true }), pair: { ...clean, 'confirm-after': state({ side: true }) }, calls: confirmed, pass: false, regressed: ['controls'], visual: ['/@390'] },
    { label: 'own finding in a cell with a measurement gap', after: state({ red, gap: true }), calls: cleared, pass: true },
    { label: 'failed repro', after: state({ side: true }), repro: [0, 2], calls: ['predicate', 'predicate'], pass: false, stopped: true },
    { label: 'green repro with the finding still on the import', after: state({ red, side: true }), repro: [0, 1], calls: ['predicate', 'predicate', 'after', 'confirm-after'], pass: true },
    { label: 'own finding cleared, the only visual difference a dropped view', before: state({ red: both, views: both }), after: state(), calls: ['own', 'after'], pass: true, dropped: drops },
    { label: 'own finding still there beside a dropped view', before: state({ red: both, views: both }), after: state({ red, side: true }), calls: ['own'], pass: false, dropped: ['/contact/'], stopped: true },
    { label: 'own finding only in a dropped view, despite a green repro', before: state({ red: ['mobile'], views: both }), after: state({ side: true }), repro: [0, 1], calls: ['predicate', 'predicate', 'after'], pass: false, dropped: drops, skipped: true, reason: 'dropped the reference view that showed the finding' },
  ]) await t.test(label, async (t) => {
    const outcome = await runAccept(t, { before, measurements: { after, ...pair }, cells: [contact], repro });
    const { run, result } = outcome;
    assert.deepEqual(outcome.calls, calls);
    assert.equal(result.pass, pass);
    const regressions = result.blockers.regressed.filter((f) => f.signature === 'controls').map((f) => f.signature);
    assert.deepEqual([regressions, result.visual_regressions, result.visual_dropped.map((v) => v.route)], [regressed, visual, dropped]);
    assert.deepEqual([result.unconfirmed.blockers.map((f) => f.signature).includes('controls'), result.unconfirmed.visual], skipped ? [true, ['/@390']] : [false, []]);
    // Triage reads a refusal, and tells the next Cook what was confirmed.
    const { exit, report } = collateralResult(run);
    assert.equal(exit, pass ? 0 : 1);
    if (pass) return;
    const feedback = refusalFeedback({ url: 'https://example.com/pull/1', headRefOid: 'a1b2c3d4e5f6' }, report).join('\n');
    assert.ok(feedback.includes(reason), feedback);
    if (stopped) assert.match(feedback, /does not prove its fix[\s\S]*neither cleared nor unchanged/);
    else assert.match(feedback, skipped ? /does not prove its fix[\s\S]*not known regressions[\s\S]*"blockers_regressed":\[\]/ : /improves the finding but restyles/);
  });
});

test('head checks reuse only decided Cook acceptance on identical inputs', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'acceptance-reuse-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const clone = path.join(root, 'repo');
  fs.mkdirSync(path.join(clone, 'includes'), { recursive: true });
  const git = (...argv) => execFileSync('git', ['-C', clone, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', ...argv], { encoding: 'utf8' }).trim();
  const commit = (file, body) => { fs.writeFileSync(path.join(clone, file), body); git('add', '.'); git('commit', '-qm', body); return git('rev-parse', 'HEAD'); };
  git('init', '-qb', 'main');
  git('remote', 'add', 'origin', '.');
  const base = commit('includes/demo.php', 'base');
  const newerBase = commit('README.md', 'new base, identical candidate paths');
  git('checkout', '-qb', 'fix');
  const head = commit('includes/demo.php', 'fix');
  const newerHead = commit('includes/demo.php', 'updated fix');
  for (const [number, rev] of [[1, head], [2, newerHead]]) git('update-ref', `refs/pull/${number}/head`, rev);
  git('checkout', '-q', 'fix~1');

  const url = 'https://example.com/';
  const before = evaluation(WIDTHS.map((width) => cell('/', width, width === 390 ? [textFailure] : [])), { routes: ['/'], host: os.hostname() });
  const cleared = evaluation(WIDTHS.map((width) => cell('/', width)), { routes: ['/'] });
  const gap = { ...cleared, visual: cleared.visual.map((view) => ({ ...view, scores: [], verified: false })) };
  const item = { repo: 'static-site-importer', signature: own, check: 'visual_parity', issue_url: 'https://example.com/issues/1', cells: before.findings[0].occurrences };
  const candidateSpec = { slot: 'importer', paths: ['includes'] };
  const work = path.join(root, 'cook'), engine = path.join(root, 'engine'), studio = path.join(root, 'studio');
  for (const dir of [work, studio, path.join(engine, 'php-transformer')]) fs.mkdirSync(dir, { recursive: true });
  const calls = path.join(root, 'calls'), sample = path.join(root, 'sample.json');
  const cookTools = path.join(work, 'gate-tools'), tools = path.join(root, 'confirm-tools');
  const effects = (findings, reimport) => cookGateEffects({ here: new URL('../', import.meta.url).pathname, args: { work, findings }, bases: { [item.repo]: base }, reimport, result: { url }, studioInstall: studio, trunkTransformer: engine });
  effects(null, {}).stageTools();
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin);
  const bash = execFileSync('which', ['bash'], { encoding: 'utf8' }).trim();
  fs.writeFileSync(path.join(bin, 'bash'), `#!/bin/sh\ncase "$1" in
  */gates/client-candidate.sh) mkdir -p "$5"; echo '{}' > "$5/capture-receipt.json"; echo import >> '${calls}'; echo http://demo.local;;
  */gates/reimport.sh) echo import >> '${calls}'; echo http://demo.local;;
  *) exec '${bash}' "$@";;
esac\n`, { mode: 0o755 });
  const originalPath = process.env.PATH;
  process.env.PATH = `${bin}${path.delimiter}${originalPath}`;
  t.after(() => { process.env.PATH = originalPath; });
  fs.writeFileSync(path.join(cookTools, 'lab/import-loop/checks.mjs'), `import fs from 'node:fs';
export const WIDTHS = ${JSON.stringify(WIDTHS)};
export const captureRoutes = () => [];
export async function checkImport(args) {
  fs.appendFileSync(${JSON.stringify(calls)}, 'measure\\n');
  if (typeof args['check-scope'] === 'function') await args['check-scope']({ digests: { routes: {} }, routes: ['/'], routeForUrl: (route) => route });
  const result = JSON.parse(fs.readFileSync(${JSON.stringify(sample)}));
  return { result, measuredResult: result };
}`);
  fs.cpSync(cookTools, tools, { recursive: true, verbatimSymlinks: true });

  for (const [label, measured, hit, change, candidate = candidateSpec] of [
    ['pass', cleared, true], ['final refusal', before, true], ['non-final refusal', gap, false],
    ['head', cleared, false, ({ pr }) => Object.assign(pr, { number: 2, headRefOid: newerHead })],
    ['base', cleared, false, ({ at }) => { at.base = newerBase; }],
    ['findings', cleared, false, ({ at }) => fs.appendFileSync(at.base_findings, '\n')],
    ['capture', cleared, false, ({ at }) => fs.appendFileSync(path.join(at.reimport.capture, 'capture-receipt.json'), ' ')],
    ['release', cleared, false, ({ at }) => fs.appendFileSync(at.reimport.ssi_zip, 'changed')],
    ['unwritable store', cleared, false],
    ['unreadable verdict', cleared, false, ({ at }) => {
      const store = path.join(path.dirname(at.base_findings), 'acceptance-gate');
      fs.writeFileSync(path.join(store, fs.readdirSync(store)[0]), 'not JSON');
    }],
    ['client source', before, true, null, { slot: 'client', paths: ['.'] }],
    ['tools file', cleared, false, () => fs.appendFileSync(path.join(tools, 'lab/import-loop/checks.mjs'), '\n// changed tools\n')],
  ]) await t.test(label, async () => {
    const dir = fs.mkdtempSync(path.join(root, 'case-')), findings = path.join(dir, 'findings.json'), hydrated = path.join(dir, 'input');
    const reimport = { capture: path.join(dir, 'capture'), ssi_zip: path.join(dir, 'ssi.zip'), plugins: path.join(dir, 'plugins.json') };
    fs.mkdirSync(reimport.capture);
    fs.writeFileSync(path.join(reimport.capture, 'capture-receipt.json'), '{}');
    fs.writeFileSync(reimport.ssi_zip, 'release');
    fs.writeFileSync(reimport.plugins, '[]');
    fs.writeFileSync(findings, JSON.stringify(before));
    fs.copyFileSync(findings, hydrated);
    const inputs = path.join(dir, 'inputs');
    fs.mkdirSync(inputs);
    for (const input of [...Object.values(reimport), engine]) fs.cpSync(input, path.join(inputs, path.basename(input)), { recursive: true });
    if (label === 'unwritable store') fs.writeFileSync(path.join(dir, 'acceptance-gate'), 'not a directory');
    fs.writeFileSync(sample, JSON.stringify(measured));
    fs.writeFileSync(calls, '');
    const gate = effects(findings, reimport).acceptanceGate(item, { branch: 'main', candidate });
    const env = { ...process.env, ...Object.fromEntries((gate.gate_env || []).map((entry) => entry.split('='))), IMPORT_LOOP_BASE: hydrated,
      IMPORT_LOOP_TOOLS: cookTools, IMPORT_LOOP_STUDIO_CLI: studio, IMPORT_LOOP_CAPTURE: path.join(inputs, 'capture'), IMPORT_LOOP_SSI_ZIP: path.join(inputs, 'ssi.zip'),
      IMPORT_LOOP_TRANSFORMER: path.join(inputs, 'engine'), IMPORT_LOOP_BASE_PLUGINS: path.join(inputs, 'plugins.json') };
    const cook = spawnSync('bash', ['-c', 'exec bash "$1" 3>"$2"', 'gate', path.join(work, `${own}.accept.sh`), path.join(dir, 'phases')], { cwd: clone, env, encoding: 'utf8' });
    assert.equal(cook.status, measured === cleared ? 0 : 1, cook.stdout + cook.stderr);
    assert.equal(cook.stdout.includes('homeboy-gate-verdict final'), measured === before);
    assert.match(fs.readFileSync(calls, 'utf8'), /^import\nmeasure\n/);
    fs.writeFileSync(calls, '');
    const pr = { number: 1, headRefOid: head, url: 'https://example.com/pull/1' };
    const at = { base, clone, candidate, tools, work: dir, reimport, base_findings: findings, transformer: path.join(engine, 'php-transformer'), url };
    change?.({ at, pr });
    if (label === 'head') {
      let reads = 0;
      const stopped = await checkHeads([{ item, pr, at }, { item: { ...item, signature: 'peer' }, pr, at }], 2, {
        pollInterval: 25,
        readState: async () => { reads++; return { state: 'CLOSED' }; },
      });
      assert.equal(reads, 1, 'findings share one state read after the merge');
      assert.equal(stopped.get(pr.url)?.state, 'CLOSED');
      assert.equal(fs.readFileSync(calls, 'utf8'), '', 'preflight stopped both checks before the re-import');
    }
    if (label !== 'final refusal') await checkHeads([{ item, pr, at }], undefined, { readState: async () => ({ state: 'OPEN' }) });
    assert.deepEqual(cellsAtHead(item, pr, at).map(({ exit }) => exit), ['imported']);
    const outcome = collateralAtHead(item, pr, at);
    assert.match(fs.readFileSync(calls, 'utf8'), hit ? /^$/ : /^import\nmeasure\n/, 'work done by the head check');
    assert.equal(Boolean(outcome.reused), hit);
    assert.equal(outcome.exit, cook.status, outcome.report.join('\n'));
    assert.deepEqual(printedVerdict(outcome.report[0]), printedVerdict(cook.stdout));
    if (measured === before) assert.deepEqual(refusalFeedback(pr, outcome.report), refusalFeedback(pr, [cook.stdout]));
  });
});

test('a finding that improves passes with occurrences left, and only like for like', () => {
  const at = (route) => ({ route, source_route: route, width: 1440 });
  const scope = { cells: ['/', '/about/'].map(at), finding_cells: ['/', '/about/'].map(at) };
  // `counts`: the finding per route; `measure`: its excess; `site`: route-less
  // occurrences, each naming the imported routes that show it.
  const state = ({ counts = {}, measure, site = [], side = 0, gap = [], opened = ['/', '/about/'] }) => {
    const finding = (signature, occurrences, extra) => (occurrences.length ? [{ signature, check: 'editor_x', measurement: 'editor', severity: 'blocker', occurrences, ...extra }] : []);
    return { ...evaluation(opened.map((route) => cell(route, 1440)), { routes: opened, coverage: [{ check: 'editor', status: 'measured' }] }), findings: [
      ...finding('own', [...Object.entries(counts).map(([route, count]) => ({ ...at(route), evidence: { count, ...(measure ? { measure: { value: measure, limit: 90 } } : {}) } })),
        ...site.map((shown) => ({ route: null, width: null, evidence: { count: 1, routes: shown } }))]),
      ...finding('side', side ? [{ ...at('/'), evidence: { count: side } }] : []),
      ...finding('gap', gap.map(at), { measured: false }),
    ] };
  };
  const base = { counts: { '/': 5, '/about/': 3 }, side: 1 };
  for (const { label, before = base, after, retry, trunk = null, finding = scope.finding_cells, repro = null, pass, stopped = false, own: counted, says } of [
    { label: 'improved', after: { counts: { '/': 2, '/about/': 3 }, side: 1 }, pass: true, own: { before: 8, after: 5 } },
    { label: 'as many with less excess', before: { counts: { '/': 1 }, measure: 125 }, after: { counts: { '/': 1 }, measure: 100 }, pass: true, own: { before: 1, after: 1, excess: { before: 35, after: 10 } } },
    { label: 'a small improvement in occurrences', before: { counts: { '/': 641 } }, after: { counts: { '/': 562 } }, pass: false, stopped: true, says: /641 occurrences before and 562 after\. .*at least a fifth fewer occurrences \(at most 512\)/ },
    { label: 'exactly a fifth fewer occurrences', before: { counts: { '/': 10 } }, after: { counts: { '/': 8 } }, pass: true },
    { label: 'a small improvement in excess', before: { counts: { '/': 1 }, measure: 140 }, after: { counts: { '/': 1 }, measure: 131 }, pass: false, stopped: true, says: /50 before and 41 after\. .*at least a fifth less excess past their limits \(at most 40\)/ },
    { label: 'exactly a fifth less excess', before: { counts: { '/': 1 }, measure: 140 }, after: { counts: { '/': 1 }, measure: 130 }, pass: true },
    { label: 'a small improvement in the measured cells, with a gap in another', after: { counts: { '/': 7 }, gap: ['/about/'] }, pass: false, stopped: true },
    { label: 'cleared', before: { counts: { '/': 1 } }, after: {}, pass: true },
    { label: 'as many with more excess', before: { counts: { '/': 1 }, measure: 100 }, after: { counts: { '/': 1 }, measure: 125 }, pass: false, stopped: true },
    { label: 'improved with a confirmed regression', after: { counts: { '/': 2 }, side: 4 }, retry: { counts: { '/': 2 }, side: 4 }, trunk: base, pass: false },
    { label: 'improved, the regression does not reproduce', after: { counts: { '/': 2 }, side: 4 }, retry: { counts: { '/': 2 }, side: 1 }, pass: true },
    { label: 'unchanged', after: base, pass: false, stopped: true },
    { label: 'grown', after: { counts: { '/': 5, '/about/': 4 }, side: 1 }, pass: false, stopped: true },
    { label: 'unchanged, with a red reduced page', after: { counts: { '/': 2 } }, repro: { before: 0, after: 0 }, pass: false, stopped: true },
    { label: 'improved with an own cell never measured', after: { counts: { '/': 2 }, gap: ['/about/'] }, retry: { gap: ['/about/'] }, pass: false },
    { label: 'fewer only because an own cell is unmeasured, and its retry shows as many', after: { counts: { '/': 5 }, gap: ['/about/'] }, retry: { counts: { '/': 5, '/about/': 3 } }, pass: false, own: { before: 8, after: 8 } },
    { label: 'an own cell measured on the retry, improved', after: { counts: { '/': 5 }, gap: ['/about/'] }, retry: { counts: { '/': 5, '/about/': 1 } }, pass: true, own: { before: 8, after: 6 } },
    { label: 'grown even if the unmeasured cell were clear', after: { counts: { '/': 9 }, gap: ['/about/'] }, pass: false, stopped: true },
    { label: 'fewer route-less only on routes the candidate did not open', before: { site: [['/'], ['/contact/']], opened: ['/', '/about/', '/contact/'] }, after: { site: [['/']] }, finding: [{ route: null, width: null }], pass: false, stopped: true, own: { before: 1, after: 1 } },
    { label: 'fewer route-less on the routes it opened', before: { site: [['/'], ['/about/']] }, after: { site: [['/']] }, finding: [{ route: null, width: null }], pass: true, own: { before: 2, after: 1 } },
  ]) {
    const selected = { ...scope, finding_cells: finding };
    const [was, first] = [before, after].map(state);
    const flags = acceptanceConfirmation(was, first, 'own', selected, repro);
    assert.equal(stoppedVerdict(was, first, first, 'own', selected, repro) !== null, stopped, `${label}: stops`);
    if (!stopped) assert.equal(flags.cells.length > 0, Boolean(retry), `${label}: retried`);
    const pair = retry ? { ...flags, before: trunk && state(trunk), after: state(retry) } : null;
    const verdict = acceptanceVerdict(was, first, first, 'own', selected, repro, was, pair);
    assert.equal(verdict.pass, pass, label);
    if (counted) assert.deepEqual(verdict.own, counted, label);
    if (says) assert.match(refusalFeedback({ url: 'https://example.com/pull/1', headRefOid: 'a1b2c3d4e5f6' }, [JSON.stringify({ pass: verdict.pass, own: verdict.own, own_proved: verdict.own_proved })]).join('\n'), says, label);
  }
});

test('acceptance measures trunk again only for flags the candidate retry leaves open', async (t) => {
  const contact = { route: '/contact/', width: 390 };
  const title = ['title "a" !== "b"'], pixels = [pixelFailure], red = [textFailure], gap = 'gap';
  const controls = (counts) => ({ signature: 'controls', check: 'editor_block_controls', measurement: 'editor', severity: 'blocker',
    occurrences: Object.entries(counts).map(([route, count]) => ({ ...(route === 'site' ? { route: null, width: null } : { route, source_route: route, width: 1440 }), evidence: { count } })) });
  // Each cell's failures, or a gap; `editor` counts block controls per route.
  const state = ({ editor, ...failing } = {}) => {
    const visual = [...WIDTHS.map((width) => ['/', width]), ['/contact/', 390]].map(([route, width]) => {
      const now = failing[`${route}@${width}`];
      return now === gap ? { ...cell(route, width), scores: [], verified: false } : cell(route, width, now);
    });
    const measured = evaluation(visual, { routes: ['/', '/contact/'], widths: WIDTHS, coverage: [{ check: 'editor', status: 'measured' }] });
    return editor ? { ...measured, findings: [...measured.findings, controls(editor)] } : measured;
  };
  const own390 = { '/contact/@390': red };
  // `trunk`: the retry's cells on trunk, null when it is not run. `compared`:
  // the trunk measurement each cleared visual flag was compared with. A changed
  // cell raises two flags: its visual cell, and its blocker or check.
  for (const { label, before = own390, after, retry = {}, trunkRetry, trunk = null, line, pass, compared = {}, regressed = [], visual = [], unmeasured = [], unconfirmed = [], ownCount = 1 } of [
    { label: 'cleared', after: { '/@390': pixels }, line: 'confirmed_cells=1 trunk_cells=0 flags_cleared=2 flags_failed=0 flags_open=0 trunk_skipped=all_cleared', pass: true, compared: { '/@390': 'first' } },
    { label: 'settled as failed', after: { '/@390': gap }, retry: { '/@390': gap }, line: 'confirmed_cells=1 trunk_cells=0 flags_cleared=0 flags_failed=2 flags_open=0 trunk_skipped=candidate_unmeasured', pass: false, unmeasured: ['/@390'] },
    { label: 'open, and trunk does not show it', after: { '/@390': pixels }, retry: { '/@390': pixels }, trunkRetry: own390, trunk: ['/@390'], line: 'confirmed_cells=1 trunk_cells=1 flags_cleared=0 flags_failed=0 flags_open=2', pass: false, visual: ['/@390'] },
    { label: 'open, and trunk shows it too', after: { '/@390': pixels }, retry: { '/@390': pixels }, trunkRetry: { '/@390': pixels }, trunk: ['/@390'], pass: true, compared: { '/@390': 'retry' } },
    { label: 'open, and trunk cannot be measured', after: { '/@390': pixels }, retry: { '/@390': pixels }, trunkRetry: { '/@390': gap }, trunk: ['/@390'], pass: false, unmeasured: ['/@390'] },
    { label: 'cleared and open', after: { '/@390': title, '/@768': pixels, '/@1440': gap }, retry: { '/@768': pixels }, trunkRetry: { '/@768': pixels }, trunk: ['/@768'], line: 'confirmed_cells=3 trunk_cells=1 flags_cleared=4 flags_failed=0 flags_open=2', pass: true, compared: { '/@390': 'first', '/@768': 'retry', '/@1440': 'first' } },
    { label: 'cleared, failed and open', after: { '/@390': title, '/@768': pixels, '/@1440': gap }, retry: { '/@768': pixels, '/@1440': gap }, line: 'confirmed_cells=3 trunk_cells=0 flags_cleared=2 flags_failed=2 flags_open=2 trunk_skipped=candidate_unmeasured', pass: false, compared: { '/@390': 'first' }, unmeasured: ['/@1440'], unconfirmed: ['/@768'] },
    { label: 'an own cell trunk did not measure, proved by its retry', before: { '/@1440': red, '/contact/@390': gap }, after: {}, trunkRetry: own390, trunk: ['/contact/@390'], pass: true, compared: { '/contact/@390': 'retry' }, ownCount: 2 },
    { label: 'an own cell trunk cannot measure either time', before: { '/@1440': red, '/contact/@390': gap }, after: {}, trunkRetry: { '/contact/@390': gap }, trunk: ['/contact/@390'], pass: false, unmeasured: ['/contact/@390'] },
    { label: 'a route-less count from other routes does not hide a regression', before: { ...own390, editor: { '/': 1, site: 1 } }, after: { editor: { '/': 2, site: 1 } }, retry: { editor: { '/': 2 } }, trunkRetry: { editor: { '/': 1 } }, trunk: ['/@1440'], pass: false, regressed: ['controls'] },
    { label: 'a route-less editor regression needs trunk on the same routes', before: { ...own390, editor: { site: 2 } }, after: { editor: { site: 3 } }, retry: { editor: { site: 2 } }, trunkRetry: { editor: { site: 1 } }, trunk: ['/@*', '/contact/@*'], pass: false, regressed: ['controls'] },
  ]) await t.test(label, async (t) => {
    const cells = [contact, ...(before['/@1440'] ? [{ route: '/', width: 1440 }] : [])];
    const { run, calls, trunkCells, result } = await runAccept(t, { before: state(before), cells, measurements: { after: state(after), 'confirm-after': state(retry), 'confirm-before': state(trunkRetry) } });
    assert.deepEqual([calls, trunkCells], [['own', 'after', 'confirm-after', ...(trunk ? ['reimport', 'confirm-before'] : [])], trunk]);
    if (line) assert.ok(run.stdout.includes(`import-loop-gate phase=confirmation_candidate ${line}\n`), run.stdout);
    for (const [side, failing] of Object.entries({ candidate: after, candidate_retry: retry, trunk: before, ...(trunk ? { trunk_retry: trunkRetry } : {}) })) {
      const lost = Object.keys(failing).filter((key) => failing[key] === gap);
      const named = run.stdout.split('\n').filter((l) => l.startsWith(`import-loop-gate unmeasured side=${side} `) && !l.endsWith('"No visual cell recorded"')); // the fixture records /contact/ at 390px only
      assert.deepEqual(named, lost.length ? [`import-loop-gate unmeasured side=${side} measurement=visual_parity cells=${lost.join(',')} reason="no_score"`] : [], side);
    }
    const worse = run.stdout.split('\n').flatMap((l) => l.match(/^import-loop-gate worse kind=visual status=(\w+) compared=(\S+) cell=(\S+) /)?.slice(1).join(' ') ?? []);
    assert.deepEqual(worse, [...visual.map((key) => `regressed trunk_retry,candidate_retry ${key}`), ...unconfirmed.map((key) => `unconfirmed trunk,candidate_retry ${key}`)]);
    assert.equal(JSON.parse(run.stdout.trim().split('\n').at(-1)).pass, pass, 'the verdict stays the last line');
    assert.equal(run.stdout.split('\n').includes('homeboy-gate-verdict final'), regressed.length + visual.length > 0);
    assert.equal(result.pass, pass);
    assert.equal(result.own.before, ownCount);
    assert.deepEqual(Object.fromEntries(result.noise.filter((flag) => flag.cell).map((flag) => [`${flag.cell.route}@${flag.cell.width}`, flag.trunk])), compared);
    assert.ok([...result.noise, ...result.confirmation_unmeasured].every((flag) => flag.first && flag.paired && flag.trunk));
    assert.deepEqual([result.visual_regressions, result.visual_unmeasured, result.unconfirmed.visual], [visual, unmeasured, unconfirmed]);
    assert.equal(result.unconfirmed.blockers.length, unconfirmed.length);
    if (regressed.length || !visual.length) assert.deepEqual(result.blockers.regressed.map((f) => f.signature), regressed);
    if (pass) return;
    const feedback = refusalFeedback({ url: 'https://example.com/pull/1', headRefOid: 'a1b2c3d4e5f6' }, collateralResult(run).report).join('\n');
    assert.match(feedback, regressed.length || visual.length ? /but restyles/ : /could not measure every flagged cell[\s\S]*not known regressions/);
  });
});

test('a refusal is final only when it rests on something measured', () => {
  const at = (route) => ({ route, width: 390 });
  const scope = { cells: ['/', '/about/', '/contact/'].map(at), finding_cells: [at('/contact/')] };
  const red = [textFailure], gap = 'gap', redGap = 'red, not verified';
  const state = (failing = {}) => evaluation(scope.cells.map(({ route }) => {
    const now = failing[route];
    return now === gap ? { ...cell(route, 390), scores: [], verified: false } : now === redGap ? { ...cell(route, 390, red), verified: false }
      : now?.includes('unverified') ? { ...cell(route, 390, now.filter((failure) => failure !== 'unverified')), verified: false } : cell(route, 390, now);
  }));
  const worse = { '/': [pixelFailure] };
  const times = (count) => Array.from({ length: count }, (_, i) => textFailure.replace(/\d+/, 100 + i));
  const two = { own: [at('/contact/'), at('/about/')], before: { '/contact/': times(5), '/about/': times(5) } };
  const three = { own: scope.cells, before: { ...two.before, '/': times(1) } };
  // `retry`: the confirmation's [trunk, candidate]; trunk is null when it was not measured again.
  for (const { label, before = { '/contact/': red }, after = {}, retry, repro = null, stopped = false, own: ownCells = scope.finding_cells, pass = false, final } of [
    { label: 'pass', pass: true, final: false },
    { label: 'pass after a retry', after: worse, retry: [null, {}], pass: true, final: false },
    { label: 'own finding unfixed, stopped early', after: { '/contact/': red }, stopped: true, final: true },
    { label: 'own finding unfixed, whole scope', after: { '/contact/': red, '/': gap }, final: true },
    { label: 'own finding unfixed in the retry of a gap', after: { '/contact/': gap }, retry: [null, { '/contact/': red }], final: true },
    { label: 'own finding seen only where the retry could not measure', after: { '/contact/': redGap }, retry: [null, { '/contact/': gap }], final: false },
    { label: 'left in one cell, and clearing the unmeasured one would be enough', before: { '/contact/': red, '/about/': red }, own: [at('/contact/'), at('/about/')], after: { '/contact/': redGap, '/about/': gap }, retry: [null, { '/contact/': gap, '/about/': red }], final: false },
    { label: 'reduced page still reproduces', repro: { before: 0, after: 0 }, stopped: true, final: true },
    { label: 'reduced page predicate could not run', repro: { before: 0, after: 2 }, stopped: true, final: false },
    { label: 'confirmed regression', after: worse, retry: [{}, worse], final: true },
    { label: 'confirmed regression beside an unmeasured view', after: { ...worse, '/about/': gap }, retry: [{ '/about/': gap }, worse], final: true },
    { label: 'regression trunk was not measured again for', after: { ...worse, '/about/': gap }, retry: [null, { ...worse, '/about/': gap }], final: false },
    { label: 'only unmeasured views', after: { '/': gap }, retry: [null, { '/': gap }], final: false },
    { label: 'improved, some left', before: { '/contact/': times(10) }, after: { '/contact/': times(8) }, pass: true, final: false },
    { label: 'improved, refused only for a gap', before: { '/contact/': times(10) }, after: { '/contact/': times(8), '/': gap }, retry: [null, { '/': gap }], final: false },
    { label: 'improved by less than a fifth, stopped early', before: { '/contact/': times(10) }, after: { '/contact/': times(9) }, stopped: true, final: true },
    { label: 'improved by less than a fifth beside a gap', before: { '/contact/': times(10) }, after: { '/contact/': times(9), '/': gap }, final: true },
    { label: 'improved beside a confirmed regression', before: { '/contact/': times(10) }, after: { ...worse, '/contact/': times(8) }, retry: [{}, worse], final: true },
    { label: 'improved beside a regression trunk was not measured again for', before: { '/contact/': times(10) }, after: { ...worse, '/contact/': times(8), '/about/': gap }, retry: [null, { ...worse, '/about/': gap }], final: false },
    { label: 'improved by less than a fifth once a gap was measured', ...two, after: { '/contact/': times(4), '/about/': gap }, retry: [null, { '/about/': times(5) }], final: true },
    { label: 'too many left only with what the retry could not measure', ...two, after: { '/contact/': times(4), '/about/': [...times(5), 'unverified'] }, retry: [null, { '/about/': gap }], final: false },
    { label: 'too many left without what the retry could not measure', ...three, after: { '/contact/': times(4), '/about/': gap, '/': [...times(1), 'unverified'] }, retry: [null, { '/about/': times(5), '/': gap }], final: true },
  ]) {
    const [was, now] = [state(before), state(after)], cellScope = { ...scope, finding_cells: ownCells };
    const pair = retry ? { ...acceptanceConfirmation(was, now, own, cellScope), before: retry[0] && state(retry[0]), after: state(retry[1]) } : null;
    const verdict = stopped ? stoppedVerdict(was, repro ? null : now, now, own, cellScope, repro) : acceptanceVerdict(was, now, now, own, cellScope, repro, was, pair);
    assert.deepEqual([verdict.pass, refusalIsFinal(verdict, pair)], [pass, final], label);
  }
});

test('the gate log names what acceptance could not measure, with the recorded reason', () => {
  const at = (...names) => names.map((route) => ({ route, source_route: route, width: 1440 }));
  const gap = (measurement, subject, evidence, occurrences) => ({ check: measurement, subject, measured: false, occurrences: occurrences.map((o) => ({ ...o, evidence })) });
  const covered = [{ check: 'editor', status: 'measured' }];
  const many = Array.from({ length: 9 }, (_, i) => `/p${i}/`);
  const line = (measurement, names, reason) => `import-loop-gate unmeasured side=candidate_retry measurement=${measurement} cells=${names} reason=${JSON.stringify(reason)}`;
  for (const { label, cells = at('/'), visual_cells, findings = [], visual = cells.map((c) => cell(c.route, 1440)), held = cells.map((c) => c.route), coverage = covered, flags = [], expected } of [
    { label: 'everything measured', expected: [] },
    { label: 'visual gaps only in visual scope', cells: at('/', '/missing/', '/skipped/'), visual_cells: at('/', '/missing/'), visual: [cell('/', 1440)],
      findings: [gap('editor', 'block_editor', 'Timeout', at('/skipped/'))], expected: [line('editor', '/skipped/@1440', 'block_editor: Timeout'), line('visual_parity', '/missing/@1440', 'No visual cell recorded')] },
    { label: 'equal reasons share a line', cells: at('/', '/about/'), findings: [gap('editor', 'block_editor', 'Timeout\n  \u001b[2mwaiting\u001b[22m', at('/', '/about/'))], expected: [line('editor', '/@1440,/about/@1440', 'block_editor: Timeout waiting')] },
    { label: 'one error on different pages', cells: at('/', '/about/'), findings: ['', 'about/'].map((page) => gap('visual_parity', 'x', `net::ERR_CONNECTION_REFUSED at http://localhost:8881/${page}`, at(`/${page}`))), expected: [line('visual_parity', '/@1440,/about/@1440', 'x: net::ERR_CONNECTION_REFUSED at http://localhost:8881/…')] },
    { label: 'an asset that failed', findings: [gap('visual_parity', 'x', 'HTTP 404 http://localhost:8881/a/b.woff2?ver=1', at('/'))], expected: [line('visual_parity', '/@1440', 'x: HTTP 404 http://localhost:8881/a/b.woff2?ver=1')] },
    { label: 'a gap outside the measured cells', findings: [gap('editor', 'block_editor', 'Timeout', at('/other/'))], expected: [] },
    { label: 'a site-wide failure', findings: [gap('visual_parity', 'compare', { command: ['x'], cause: 'compare_exit', error: 'compare_exit_2' }, [{ route: null, width: null }])], expected: [line('visual_parity', '*@*', 'compare: compare_exit_2')] },
    { label: 'a page that was not served', findings: [gap('page_weight', 'page_weight', { route: '/', imported: 'not served', source: 'measured' }, [{ route: '/' }])], expected: [line('page_weight', '/@*', 'page_weight: imported=not served source=measured')] },
    { label: 'an unready source', visual: [{ ...cell('/', 1440), verified: false, pending: [{ reason: 'fonts pending' }] }], expected: [line('visual_parity', '/@1440', 'fonts pending')] },
    { label: 'a route the import lost', held: [], expected: [line('route', '/@*', 'The import does not hold this route')] },
    { label: 'a check that opened no page', coverage: [{ check: 'editor', status: 'unmeasured', reason: 'No page' }], flags: [{ measurement: 'editor', trunk: 'first', paired: { after: { not_observed: true } } }], expected: [line('editor', '*@*', 'unmeasured: No page')] },
    { label: 'more cells than a line names', cells: at(...many), findings: [gap('editor', 'x', 'y', at(...many))], expected: [line('editor', many.slice(0, 6).map((r) => `${r}@1440`).join(','), 'x: y'), 'import-loop-gate unmeasured left_out=3'] },
    { label: 'more reasons than the log lists', findings: many.concat(many).map((_, i) => gap('editor', 'x', `r${i}`, at('/'))), expected: [...Array.from({ length: 12 }, (_, i) => line('editor', '/@1440', `x: r${i}`)), 'import-loop-gate unmeasured left_out=6'] },
  ]) assert.deepEqual(unmeasuredLines([{ side: 'candidate_retry', state: { routes: held, findings, visual, coverage }, cells, visual_cells }], { confirmation_unmeasured: flags }), expected, label);
});

test('the gate log says what got worse, from the comparison that decided the verdict', () => {
  const at390 = (route, views) => ({ ...cell(route, 390), scores: Object.entries(views).map(([profile, failures]) => ({ ...cell(route, 390, failures).scores[0], profile })) });
  const controls = (counts) => ({ signature: 'controls', check: 'editor_block_controls', subject: 'core/group', measurement: 'editor', severity: 'blocker',
    occurrences: Object.entries(counts).map(([route, count]) => ({ ...(route === 'site' ? { route: null, width: null } : { route, source_route: route, width: 390 }), evidence: { count } })) });
  const css = (value) => ({ signature: 'css', check: 'theme_css_weight', subject: 'theme', severity: 'blocker', occurrences: [{ route: '/', width: 390, evidence: { measure: { value, limit: 90 } } }] });
  const weight = { signature: 'weight', check: 'page_weight', subject: 'page', severity: 'blocker', occurrences: [{ route: '/contact/', width: 390 }] };
  const left = (count) => ({ ...weight, occurrences: [{ ...weight.occurrences[0], evidence: { count } }] });
  // Only the findings a case is about: the views' own parity findings are left out.
  const state = (views, findings = []) => {
    const visual = Object.entries({ '/': {}, '/about/': {}, '/contact/': {}, ...views }).map(([route, shown]) => (shown === 'gap' ? { ...cell(route, 390), scores: [], verified: false } : at390(route, { desktop: [], ...shown })));
    return { ...evaluation(visual, { coverage: [{ check: 'editor', status: 'measured' }] }), findings };
  };
  const region = (tiles, block = 'core/group') => `pixel region 0,100 1440x200 (${tiles} tiles) in ${block}`;
  const link = 'nav "a" /b !== /c', moved = 'text 9 chars !== source 8';
  const retried = 'trunk_retry,candidate_retry', first = 'trunk,candidate';
  const visual = (at, change, { status = 'regressed', compared = retried } = {}) => `import-loop-gate worse kind=visual status=${status} compared=${compared} cell=${at} ${change}`;
  const blocker = (what, { status = 'regressed', compared = retried } = {}) => `import-loop-gate worse kind=blocker status=${status} compared=${compared} ${what}`;
  const grown = 'signature=controls check=editor_block_controls subject="core/group"';
  const many = Array.from({ length: 14 }, (_, i) => `p${i}`);
  // `retry` is the confirmation's [trunk, candidate]; without it none ran.
  for (const { label, before = state({}, [weight]), after, retry, expected } of [
    { label: 'nothing got worse', after: state(), expected: [] },
    { label: 'text, as the retries measured it', after: state({ '/': { desktop: [link] } }), retry: [state({ '/': { desktop: [textFailure] } }), state({ '/': { desktop: [moved, link, link] } })],
      expected: [visual('/@390', `profile=desktop state=baseline tiles=0->0 classes=link:0->2 new_failures=3 first=${JSON.stringify([link, link, moved])}`)] },
    { label: 'pixels, not a block that only changed its label', after: state({ '/': { desktop: [region(12)] } }), retry: [state({ '/': { desktop: [region(4)], mobile: [region(4)] } }), state({ '/': { desktop: [region(12)], mobile: [region(4, 'page')] } })],
      expected: [visual('/@390', `profile=desktop state=baseline tiles=4->12 new_failures=1 first=${JSON.stringify([region(12)])}`)] },
    { label: 'a view and a blocker, while the finding itself improved and some of it is left', before: state({}, [controls({ '/': 1 }), left(10)]), after: state({ '/': { desktop: [link] } }, [controls({ '/': 2 }), left(8)]),
      retry: [state({ '/': { desktop: [textFailure] } }, [controls({ '/': 1 })]), state({ '/': { desktop: [moved, link] } }, [controls({ '/': 3 })])],
      expected: [blocker(`${grown} count=1->3 cells=/@390`), visual('/@390', `profile=desktop state=baseline tiles=0->0 classes=link:0->1 new_failures=2 first=${JSON.stringify([link, moved])}`)] },
    { label: 'a lost view', before: state({ '/': { mobile: [] } }, [weight]), after: state(), retry: [state({ '/': { mobile: [] } }), state()], expected: [visual('/@390', 'profile=mobile state=baseline view=lost')] },
    { label: 'a blocker, and the routes where it rose', before: state({}, [weight, controls({ '/': 1, '/about/': 2, '/contact/': 1 })]), after: state({}, [controls({ '/': 3, '/about/': 2, '/contact/': 2 })]),
      retry: [state({}, [controls({ '/': 1, '/contact/': 1 })]), state({}, [controls({ '/': 4, '/contact/': 1 })])], expected: [blocker(`${grown} count=2->5 cells=/@390`)] },
    { label: 'a route-less blocker', before: state({}, [weight, controls({ '/': 1, site: 1 })]), after: state({}, [controls({ '/': 1, site: 2 })]),
      retry: [state({}, [controls({ '/': 1, site: 1 })]), state({}, [controls({ '/': 1, site: 2 })])], expected: [blocker(`${grown} count=2->3 cells=*@*`)] },
    { label: 'a warning', before: state({}, [weight, css(100)]), after: state({}, [css(110)]), retry: [state({}, [css(100)]), state({}, [css(120)])],
      expected: [blocker('signature=css check=theme_css_weight subject="theme" count=1->1 excess=10->30 cells=/@390', { status: 'warning' })] },
    { label: 'unconfirmed, since the finding itself is not fixed', after: state({ '/': { desktop: [textFailure] }, '/about/': 'gap' }, [weight, controls({ '/': 2 })]), expected: [
      blocker(`${grown} count=0->2 cells=/@390`, { status: 'unconfirmed', compared: first }),
      visual('/@390', `profile=desktop state=baseline tiles=0->0 classes=text_content:0->1 new_failures=1 first=${JSON.stringify([textFailure])}`, { status: 'unconfirmed', compared: first }),
      visual('/about/@390', 'profile=* state=* view=unmeasured', { status: 'unconfirmed', compared: first })] },
    { label: 'more views than the log lists', before: state({ '/': Object.fromEntries(many.map((view) => [view, []])) }, [weight]), after: state(), retry: [state({ '/': Object.fromEntries(many.map((view) => [view, []])) }), state()],
      expected: [...many.slice(0, 12).map((view) => visual('/@390', `profile=${view} state=baseline view=lost`)), 'import-loop-gate worse kind=visual left_out=2'] },
  ]) {
    const scope = { cells: ['/', '/about/', '/contact/'].map((route) => ({ route, width: 390 })), finding_cells: [{ route: '/contact/', width: 390 }] };
    const flags = acceptanceConfirmation(before, after, 'weight', scope);
    const pair = retry ? { ...flags, before: retry[0], after: retry[1] } : null;
    const verdict = acceptanceVerdict(before, after, after, 'weight', scope, null, before, pair);
    const sides = [...(pair ? [{ side: 'candidate_retry', state: pair.after, cells: flags.cells }, { side: 'trunk_retry', state: pair.before, cells: flags.cells }] : []),
      { side: 'candidate', state: after, cells: scope.cells }, { side: 'trunk', state: before, cells: scope.cells }];
    assert.deepEqual(regressionLines(sides, verdict, pair), expected, label);
  }
  // A long failure is cut, and so is a line.
  const long = Array.from({ length: 9 }, (_, i) => `${'abcdefghi'[i]} ${'x'.repeat(2000)}`);
  const before = state({}, [weight]), after = state({ '/': { desktop: long } }, [weight]);
  const scope = { cells: [{ route: '/', width: 390 }], finding_cells: [{ route: '/contact/', width: 390 }] };
  const [line] = regressionLines([{ side: 'candidate', state: after, cells: scope.cells }, { side: 'trunk', state: before, cells: scope.cells }], { ...acceptanceVerdict(before, after, after, 'weight', scope), visual_regressions: [], unconfirmed: { blockers: [], visual: ['/@390'] } });
  assert.ok(line.length < 1300 && /classes_left_out=3 new_failures=9 first=/.test(line), line);
});

test('a time budget the candidate crossed without doing more work is load, not a regression', () => {
  const scope = { cells: [{ route: '/', width: 1440 }], finding_cells: [{ route: '/', width: 1440 }] };
  const own = { signature: 'own', check: 'non_core_block', subject: 'core/html', severity: 'blocker', occurrences: [{ route: '/', width: 1440 }] };
  const budget = (check, value) => ({ signature: 'budget', check, subject: check, severity: 'blocker', occurrences: [{ route: null, width: null, evidence: { measure: { value, limit: 300 } } }] });
  const counted = (instructions, php = '8.4.1 sha256:a') => ({ instructions, php });
  const state = (time, ...findings) => ({ ...evaluation([cell('/', 1440)], { routes: ['/'], performance: { import: time } }), findings });
  const line = (status, sides, change, check = 'compose_step') => `import-loop-gate worse kind=blocker status=${status} compared=${sides} signature=budget check=${check} subject="${check}" ${change}`;
  const first = 'trunk,candidate', retried = 'trunk_retry,candidate_retry';
  const refused = { pass: false, log: [line('regressed', retried, 'count=0->1 cells=*@*')] };
  const allowed = (count, check) => ({ pass: true, retry: false, log: [line('load', first, `count=0->1 instructions=1000->${count} cells=*@*`, check)] });
  for (const { label, check = 'compose_step', was = [], base = counted(1000), time, trunk = base, signature = 'own', repro = null, pass, retry = true, log } of [
    { label: 'equal instructions', time: counted(1000), ...allowed(1000) },
    { label: 'more instructions, within the noise floor', time: counted(1020), ...allowed(1020) },
    ...['import_wall', 'page_compile', 'materialize_step'].map((check) => ({ label: check, check, time: counted(1000), ...allowed(1000, check) })),
    { label: 'further past a budget the base exceeds too', was: [budget('compose_step', 310)], time: counted(1000), pass: true, retry: false, log: [line('load', first, 'count=1->1 excess=10->120 instructions=1000->1000 cells=*@*')] },
    { label: 'instructions above the noise floor', time: counted(1021), ...refused },
    { label: 'no count on the candidate', time: { instructions_unmeasured: 'no perf' }, ...refused },
    { label: 'no count on the base', base: {}, time: counted(1000), ...refused },
    { label: 'another PHP build', time: counted(1000, '8.4.2 sha256:b'), ...refused },
    { label: 'counts that name no PHP build', base: { instructions: 1000 }, time: { instructions: 1000 }, ...refused },
    { label: 'memory, which is not time', check: 'peak_memory', time: counted(1000), pass: false, log: [line('regressed', retried, 'count=0->1 cells=*@*', 'peak_memory')] },
    { label: 'the candidate\'s own finding', signature: 'budget', repro: { before: 0, after: 1 }, time: counted(1000), ...refused },
    { label: 'a trunk imported again with a comparable count', base: counted(1000, 'other'), trunk: counted(1000), time: counted(1000), pass: true, log: [line('load', retried, 'count=0->1 instructions=1000->1000 cells=*@*')] },
  ]) {
    const before = state(base, own, ...was), after = state(time, budget(check, 420));
    const flags = acceptanceConfirmation(before, after, signature, scope, repro);
    assert.equal(flags.cells.length > 0, retry, `${label}: needs a retry`);
    const pair = retry ? { ...flags, before: state(trunk, own, ...was), after } : null;
    const verdict = acceptanceVerdict(before, after, after, signature, scope, repro, before, pair);
    const sides = [...(pair ? [{ side: 'candidate_retry', state: pair.after, cells: flags.cells }, { side: 'trunk_retry', state: pair.before, cells: flags.cells }] : []),
      { side: 'candidate', state: after, cells: scope.cells }, { side: 'trunk', state: before, cells: scope.cells }];
    assert.deepEqual([verdict.pass, regressionLines(sides, verdict, pair)], [pass, log], label);
    // The pass's progress still counts it.
    assert.equal(compareImports(before, after).blockers.regressed.length, 1, label);
  }
});

test('a gap the base has too does not fail a fix to another check or cell', () => {
  const gapAt = (check, measurement, occurrences) => ({ signature: `${check}-gap`, check, measurement, measured: false, severity: 'blocker', occurrences });
  const cellGap = gapAt('editor_saved_image', 'editor', [{ route: '/wp-contact/', source_route: '/contact/', width: 1440 }]);
  const fixed = { signature: 'weight', check: 'page_weight', severity: 'blocker', occurrences: [{ route: '/about/' }] };
  const scope = { cells: [{ route: '/about/', width: 1440 }, { route: '/contact/', width: 1440 }], finding_cells: [{ route: '/about/' }] };
  const state = ({ findings = [], blind = false } = {}) => {
    const visual = [cell('/about/', 1440), { ...cell('/contact/', 1440), verified: !blind, scores: [] }];
    return { ...evaluation(visual, { coverage: [{ check: 'editor', status: 'measured' }] }), findings };
  };
  const editorOwn = { ...fixed, check: 'non_core_block', measurement: 'editor' };
  for (const { label, before, after, pass, signature = 'weight', cells = scope.finding_cells } of [
    { label: 'the same editor and visual gaps on both', before: state({ findings: [fixed, cellGap], blind: true }), after: state({ findings: [cellGap], blind: true }), pass: true },
    { label: 'the fix in the same check, another route', before: state({ findings: [editorOwn, cellGap] }), after: state({ findings: [cellGap] }), pass: true },
    { label: 'a new editor gap', before: state({ findings: [fixed] }), after: state({ findings: [cellGap] }), pass: false },
    { label: 'a new visual gap', before: state({ findings: [fixed] }), after: state({ blind: true }), pass: false },
    { label: 'the gap grows to another route', before: state({ findings: [fixed, cellGap] }), after: state({ findings: [{ ...cellGap, occurrences: [...cellGap.occurrences, { route: '/about/', width: 1440 }] }] }), pass: false },
    { label: 'a gap in the finding\'s own check and cell', before: state({ findings: [{ ...editorOwn, occurrences: [{ route: '/contact/' }] }, cellGap] }), after: state({ findings: [cellGap] }), pass: false, cells: [{ route: '/contact/' }] },
  ]) {
    const at = { ...scope, finding_cells: cells };
    assert.equal(acceptanceConfirmation(before, after, signature, at).cells.length === 0, pass, `${label}: needs a retry`);
    const verdict = acceptanceVerdict(before, after, after, signature, at);
    assert.equal(verdict.pass, pass, label);
  }
  const both = state({ findings: [cellGap], blind: true });
  assert.deepEqual(acceptanceVerdict(state({ findings: [fixed, cellGap], blind: true }), both, both, 'weight', scope).unmeasured_on_base, ['visual_parity:/contact/@1440', 'editor:/contact/@1440']);
});

test('measuring the cells an unready-source finding reports is its proof, without the base measuring them', () => {
  const at = [{ route: '/', width: 1440 }];
  const scope = { cells: [...at, { route: '/about/', width: 1440 }], finding_cells: at };
  const unready = { signature: 'unready', check: 'capture_source_unready', measurement: 'visual_parity', severity: 'blocker', occurrences: [{ ...at[0], evidence: { profiles: ['desktop'] } }] };
  const blind = (route) => ({ ...cell(route, 1440), verified: false, scores: [], pending: [{ state: 'baseline', profile: 'desktop', viewport: 1440, reason: 'Error: Source evidence unready: fonts pending' }] });
  const state = (home, about = cell('/about/', 1440), findings = []) => {
    const parity = evaluation([home, about]);
    return { ...parity, findings: [...parity.findings, ...findings] };
  };
  const before = state(blind('/'), undefined, [unready]), measured = state(cell('/', 1440)), still = state(blind('/'), undefined, [unready]);
  const run = (first, pair) => {
    const flags = acceptanceConfirmation(before, first, 'unready', scope);
    return { flags, verdict: acceptanceVerdict(before, first, first, 'unready', scope, null, before, pair ? { ...flags, ...pair } : null) };
  };
  const fixed = run(measured);
  assert.deepEqual([fixed.flags.cells, fixed.verdict.pass, fixed.verdict.own], [[], true, { before: 1, after: 0 }]);
  // A copy that differs there is a difference nobody could see before.
  assert.equal(run(state(cell('/', 1440, [textFailure]))).verdict.pass, true);
  // A view the base did score there getting worse is still a regression.
  const half = { ...blind('/'), scores: [{ state: 'baseline', profile: 'mobile', viewport: 1440, pass: true, failures: [] }] };
  const both = (failures) => ({ ...cell('/', 1440), scores: [...cell('/', 1440).scores, { ...half.scores[0], pass: !failures.length, failures }] });
  for (const [failures, pass] of [[[], true], [[textFailure], false]]) {
    const from = state(half, undefined, [unready]), to = state(both(failures));
    const flags = acceptanceConfirmation(from, to, 'unready', scope);
    assert.equal(acceptanceVerdict(from, to, to, 'unready', scope, null, from, flags.cells.length ? { ...flags, before: from, after: to } : null).pass, pass);
  }
  // The candidate missing the cell once is retried, and trunk is not needed.
  const flaky = run(still);
  assert.deepEqual([flaky.flags.cells, flaky.verdict.pass], [at, false]);
  assert.equal(trunkConfirmation(before, scope, flaky.flags, measured).skipped, 'all_cleared');
  assert.equal(run(still, { before: null, after: measured }).verdict.pass, true);
  assert.equal(run(still, { before: null, after: still }).verdict.pass, false);
  // Another cell getting worse still fails, and so does a gap in one.
  const worse = state(cell('/', 1440), cell('/about/', 1440, [textFailure]));
  assert.equal(run(worse, { before, after: worse }).verdict.pass, false);
  assert.equal(run(state(cell('/', 1440), blind('/about/'))).verdict.pass, false);
  // A finding about the copy is not proved by a cell the base never verified.
  const text = { ...unready, check: 'visual_parity' };
  assert.equal(acceptanceVerdict(state(blind('/'), undefined, [text]), measured, measured, 'unready', scope, null, before, { ...acceptanceConfirmation(state(blind('/'), undefined, [text]), measured, 'unready', scope), before: state(blind('/')), after: measured }).pass, false);
});

test('a reference view the candidate no longer declares is dropped, not regressed, and proves nothing', () => {
  // Nine views (three device documents at three widths) become seven: no phone
  // shows its document at 1440px, no tablet its own at 390px.
  const all = ['desktop', 'tablet', 'mobile'];
  const nine = { 390: all, 768: all, 1440: all };
  const seven = { 390: ['desktop', 'mobile'], 768: all, 1440: ['desktop', 'tablet'] };
  const region = (y, block) => `pixel region 0,${y} 48x48 (4 tiles) in ${block}`;
  const divergence = (block) => findingSignature('materialization', 'visual_parity', 'blocks-engine', `first_divergence:${block}`);
  // `failing` is keyed `profile@width`; `declared` is what the reference holds
  // (null: an evaluation from before the record); `pending` views are unready;
  // `widths` are the ones measured.
  const state = (views, failing = {}, { declared = views, pending = [], findings = [], widths = WIDTHS } = {}) => {
    const visual = widths.map((width) => {
      const view = (profile) => ({ state: 'baseline', profile, viewport: width });
      const open = pending.filter((key) => key.endsWith(`@${width}`)).map((key) => ({ ...view(key.split('@')[0]), reason: 'Error: Source evidence unready: fonts pending' }));
      const scores = views[width].filter((profile) => !open.some((p) => p.profile === profile)).map((profile) => {
        const failures = failing[`${profile}@${width}`] || [];
        return { ...view(profile), pass: !failures.length, failures };
      });
      return { route: '/', width, scores, pending: open, verified: !open.length, ...(declared ? {
        declared_views: declared[width].map((profile) => ({ profile, state: 'baseline' })),
        declared_elsewhere: [...new Set(WIDTHS.filter((w) => w !== width).flatMap((w) => declared[w]))],
      } : {}) };
    });
    const parity = evaluation(visual, { routes: ['/'] });
    return { ...parity, findings: [...parity.findings, ...findings] };
  };
  const weight = { signature: 'weight', check: 'page_weight', severity: 'blocker', occurrences: [{ route: '/' }] };
  const unready = (profiles) => ({ signature: 'unready', check: 'capture_source_unready', measurement: 'visual_parity', severity: 'blocker', occurrences: [{ route: '/', width: 1440, evidence: { profiles } }] });
  const other = { findings: [weight] };
  const equal = { 'desktop@1440': [region(300, 'core/group')], 'mobile@1440': [region(100, 'core/image')], 'desktop@768': [textFailure] };
  const drops = ['/@390 tablet', '/@1440 mobile'];
  const noTablet = { 390: ['desktop', 'mobile'], 768: ['desktop', 'mobile'], 1440: ['desktop'] };
  const noPhone = { 390: ['desktop'], 768: ['desktop', 'tablet'], 1440: ['desktop', 'tablet'] };
  const wide = { widths: [1440] };
  const at = (width) => [{ route: '/', width }];
  const names = (views) => views.map((v) => `${v.route}@${v.width} ${v.profile}`);
  for (const { label, before, after, signature = 'weight', finding = [{ route: '/' }], pass, dropped = drops, regressed = [], proved = true, unmeasured = false, retries = [], repro = null, widths = WIDTHS } of [
    { label: 'nine views to seven with equal scores', before: state(nine, equal, other), after: state(seven, equal), pass: true },
    { label: 'a base evaluated before the record', before: state(nine, equal, { ...other, declared: null }), after: state(seven, equal), pass: true },
    { label: 'a remaining view gets worse', before: state(nine, {}, other), after: state(seven, { 'desktop@1440': [textFailure] }), pass: false, regressed: ['/@1440'], retries: ['/@1440'] },
    { label: 'a profile gone from every width', before: state(nine, {}, other), after: state(noTablet), pass: false, dropped: ['/@1440 mobile'], regressed: ['/@390', '/@768', '/@1440'], retries: ['/@390', '/@768', '/@1440'] },
    { label: 'only 1440px measured, the phone document still declared at 390px', before: state(nine, equal, { ...other, ...wide }), after: state(seven, equal, wide), ...wide, pass: true, dropped: ['/@1440 mobile'] },
    { label: 'only 1440px measured, the phone document declared nowhere', before: state(nine, equal, { ...other, ...wide }), after: state(noPhone, equal, wide), ...wide, pass: false, dropped: [], regressed: ['/@1440'], retries: ['/@1440'] },
    { label: 'a declared view without its score', before: state(nine, {}, other), after: state(seven, {}, { declared: nine }), pass: false, dropped: [], regressed: ['/@390', '/@1440'], retries: ['/@390', '/@1440'] },
    { label: 'a candidate without the record', before: state(nine, {}, other), after: state(seven, {}, { declared: null }), pass: false, dropped: [], regressed: ['/@390', '/@1440'], retries: ['/@390', '/@1440'] },
    { label: 'own finding only in a dropped view', before: state(nine, { 'mobile@1440': [textFailure] }), after: state(seven), signature: own, finding: at(1440), pass: false, proved: false, unmeasured: true },
    { label: 'own finding only in a dropped view, despite a green repro', before: state(nine, { 'mobile@1440': [textFailure] }), after: state(seven), signature: own, finding: at(1440), repro: { before: 0, after: 1 }, pass: false, proved: false, unmeasured: true },
    { label: 'own divergence named by a dropped view', before: state(nine, { 'mobile@1440': [region(100, 'core/image')], 'desktop@1440': [region(300, 'core/group')] }), after: state(seven, { 'desktop@1440': [region(300, 'core/group')] }), signature: divergence('core/image'), finding: at(1440), pass: false, proved: false, unmeasured: true },
    { label: 'own finding whose view the evidence does not name', before: state(nine, {}, { findings: [{ ...weight, check: 'visual_parity', occurrences: at(1440) }] }), after: state(seven), finding: at(1440), pass: false, proved: false, unmeasured: true },
    { label: 'own unready view, dropped rather than scored', before: state(nine, {}, { pending: ['mobile@1440'], findings: [unready(['mobile'])] }), after: state(seven), signature: 'unready', finding: at(1440), pass: false, dropped: ['/@390 tablet'], proved: false, unmeasured: true },
    { label: 'own finding left in one cell, its only improvement a dropped view', before: state(nine, { 'mobile@1440': [textFailure], 'mobile@390': [textFailure] }), after: state(seven, { 'mobile@390': [textFailure] }), signature: own, finding: [...at(390), ...at(1440)], pass: false, proved: false },
    { label: 'own finding fixed in a view both hold', before: state(nine, { 'mobile@1440': [textFailure], 'desktop@1440': [textFailure] }), after: state(seven), signature: own, finding: at(1440), pass: true },
    { label: 'own finding fixed at a width that keeps the view', before: state(nine, { 'mobile@1440': [textFailure], 'mobile@390': [textFailure] }), after: state(seven), signature: own, finding: [...at(390), ...at(1440)], pass: true },
  ]) {
    const scope = { cells: widths.map((width) => ({ route: '/', width })), finding_cells: finding };
    const compared = compareImports(before, after, signature, finding);
    assert.deepEqual([names(compared.visual_dropped), compared.visual_regressions], [dropped, regressed], label);
    const flags = acceptanceConfirmation(before, after, signature, scope);
    assert.deepEqual(flags.cells.map((c) => `${c.route}@${c.width}`).sort(), [...retries].sort(), `${label}: retried cells`);
    const verdict = acceptanceVerdict(before, after, after, signature, scope, repro);
    assert.deepEqual([verdict.pass, verdict.own_proved, verdict.own_unmeasured, names(verdict.visual_dropped)], [pass, proved, unmeasured, dropped], label);
  }

  // A retry of one width applies the same rule.
  const scope = { cells: WIDTHS.map((width) => ({ route: '/', width })), finding_cells: [{ route: '/' }] };
  const worse = { ...equal, 'desktop@1440': [...equal['desktop@1440'], textFailure] };
  const before = state(nine, equal, other), flaky = state(seven, worse);
  const flags = acceptanceConfirmation(before, flaky, 'weight', scope);
  assert.deepEqual(flags.cells, at(1440));
  for (const [retry, pass] of [[equal, true], [worse, false]]) {
    const verdict = acceptanceVerdict(before, flaky, flaky, 'weight', scope, null, before, { ...flags, before: state(nine, equal, wide), after: state(seven, retry, wide) });
    assert.deepEqual([verdict.pass, verdict.visual_regressions, names(verdict.visual_dropped)], [pass, pass ? [] : ['/@1440'], drops]);
  }
});

test('route-local asset changes stay local', async (t) => {
  const base = evaluation([], { served_digests: await servedDigests(await serve(t), routes, mapping) });
  for (const overlay of ['one-route', 'img-src', 'img-srcset', 'source-srcset', 'video-poster', 'css-url']) {
    const digests = await servedDigests(await serve(t, { overlay }), routes, mapping);
    const scope = compareScope(base, digests, routes, null, [{ route: '/about/', width: 390 }], WIDTHS);
    assert.deepEqual(scope.changed_routes, ['/about/'], overlay);
    assert.deepEqual(scope.sampled_routes, [], overlay);
  }
});

test('a repro installs the importer from a gate input that has no .zip name', async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'accept-zip-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const input = path.join(dir, 'input'), wp = path.join(dir, 'wp'), log = path.join(dir, 'wp.log');
  fs.writeFileSync(input, 'release');
  // As WP-CLI: a path that does not end in .zip is read as a plugin slug.
  fs.writeFileSync(wp, `#!/bin/sh\nshift\nif [ "$2" = install ]; then case "$3" in *.zip) echo "install $(cat "$3")" >> ${log};; *) exit 1;; esac; else echo "$2 $3" >> ${log}; fi\n`, { mode: 0o755 });
  const contact = { route: '/contact/', width: 390 };
  const page = (failures) => evaluation([cell('/', 390), cell('/contact/', 390, failures)], { routes: ['/', '/contact/'] });
  const { result, run } = await runAccept(t, { before: page([textFailure]), measurements: { after: page([]) }, cells: [contact], repro: [0, 1], wpCli: wp, zip: input });
  assert.equal(result.pass, true, run.stderr);
  assert.deepEqual(fs.readFileSync(log, 'utf8').trim().split('\n'), ['install release', 'deactivate static-site-importer', 'delete static-site-importer']);
});

test('the Cook gate command streams phase lines and progress while the gate waits', async (t) => {
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'gate-stream-'));
  t.after(() => fs.rmSync(scratch, { recursive: true, force: true }));
  const work = path.join(scratch, 'work');
  fs.mkdirSync(path.join(work, 'gate-tools'), { recursive: true });
  const item = { signature: 'a1b2c3d4e5f6', repo: 'static-site-importer', check: 'visual_parity', issue_url: 'https://github.com/Automattic/static-site-importer/issues/3942', cells: [] };
  const { acceptanceGate } = cookGateEffects({ here: path.dirname(new URL(import.meta.url).pathname), args: { work, findings: path.join(scratch, 'findings.json') }, bases: {}, reimport: { wordpress: '6.8' }, result: {}, studioInstall: scratch, trunkTransformer: null });
  const { acceptance } = acceptanceGate(item, {});
  // The gate's own phase(), then a phase that never ends: a gate at its budget,
  // or one waiting for its turn on the pass's site. The heartbeat's minute is short.
  const phase = fs.readFileSync(path.join(work, `${item.signature}.accept.sh`), 'utf8').split('\n').find((line) => line.startsWith('phase() '));
  const gate = path.join(scratch, 'gate.sh');
  fs.writeFileSync(gate, `${phase}\nsleep 1; phase reimport\ntail -f /dev/null\n`);
  fs.writeFileSync(path.join(scratch, 'sleep'), '#!/bin/sh\nexec /bin/sleep 0.3\n', { mode: 0o755 });
  const child = spawn('bash', ['-c', acceptance], { env: { ...process.env, PATH: `${scratch}${path.delimiter}${process.env.PATH}`, IMPORT_LOOP_GATE: gate }, detached: true, stdio: ['ignore', 'pipe', 'ignore'] });
  t.after(() => { try { process.kill(-child.pid, 'SIGKILL'); } catch { /* exited */ } });
  let output = '';
  const seen = await new Promise((resolve) => {
    const timer = setTimeout(() => resolve(false), 15_000);
    child.stdout.on('data', (chunk) => { output += chunk; if (/^import-loop-gate phase=reimport seconds=\d+$[\s\S]*(^import-loop-gate acceptance running$\s*){2}/m.test(output)) { clearTimeout(timer); resolve(true); } });
  });
  assert.equal(seen, true, output);
  assert.equal(child.exitCode, null, 'the gate is still running');
});
