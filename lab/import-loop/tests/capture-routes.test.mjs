import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { captureCoverageFindings, captureRoutes, foldedRoutes, referenceDrift, severityOf, sourceDeviceDocuments, unexportedRoutes } from '../checks.mjs';
import { routeDocument } from '../lib.mjs';
import { readCaptureHtml } from '../capture-includes.mjs';
import { issueEffects } from '../triage-issues.mjs';
import { importedSourceRoutes } from '../site-metadata.mjs';

function copyLoopModules(destination) {
  const loop = fileURLToPath(new URL('../', import.meta.url));
  for (const file of fs.globSync('*.mjs', { cwd: loop })) {
    fs.copyFileSync(path.join(loop, file), path.join(destination, file));
  }
}

test('capture and import retry failures but stop the pass on a budget overrun', (t) => {
  const loopDir = fileURLToPath(new URL('../', import.meta.url));
  const { inputs, steps } = JSON.parse(fs.readFileSync(path.join(loopDir, 'loop.json')));
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-budget-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const pass = path.join(dir, 'site-p1');
  const capture = path.join(dir, 'capture');
  fs.mkdirSync(capture);
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ routes: [{}, {}, {}] }));
  const output = path.join(dir, 'output.json');
  const run = (phase, command, rate = '0') => spawnSync(process.execPath, [path.join(loopDir, 'step-budget.mjs'), phase, pass, capture, '100ms', rate, '0', 'bash', '-c', command], {
    encoding: 'utf8', env: { ...process.env, HOMEBOY_WORKFLOW_INSTANCE: 'wf-test', HOMEBOY_STEP_OUTPUT: output }, timeout: 8000,
  });
  for (const phase of ['capture', 'import']) {
    const step = steps.find(({ id }) => id === phase);
    assert.equal(inputs[`${phase}_budget`].default, '60m');
    assert.ok(step.exec.args.includes(`{{inputs.${phase}_budget}}`));
    assert.deepEqual(step.retry.on, ['failed']);
    const failed = run(phase, 'exit 1');
    assert.equal(failed.status, 1, failed.stderr); // Homeboy retries this.
    const timed = run(phase, 'sleep 10');
    assert.equal(timed.status, 0, timed.stderr); // Settled outcome, not a retryable failure.
    const record = JSON.parse(fs.readFileSync(output));
    assert.equal(record.code, 'step_budget_exceeded');
    assert.equal(record.phase, phase);
    assert.ok(record.elapsed_seconds >= 0.09);
    assert.deepEqual(JSON.parse(fs.readFileSync(`${pass}-${phase}-budget.json`)), { ...record, instance: 'wf-test' });
    const downstream = steps.filter(({ when }) => when?.step === phase);
    assert.deepEqual(downstream.map(({ id }) => id), phase === 'capture' ? ['import'] : ['import_failed', 'evaluate']);
    for (const { when } of downstream) assert.notEqual(record[when.output.slice(1)], when.equals);
  }
  const imported = run('import', 'echo \'{"imported":true}\' > "$HOMEBOY_STEP_OUTPUT"', '1');
  assert.equal(imported.status, 0, imported.stderr);
  const result = JSON.parse(fs.readFileSync(output));
  assert.equal(result.imported, true);
  assert.equal(result.timing.budget_seconds, 3);
  assert.equal(result.timing.routes, 3);
  assert.equal(result.timing.seconds_per_route, result.timing.elapsed_seconds / 3);
});

test('capture includes stop after eight levels and preserve unresolved markers', (t) => {
  const website = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-includes-'));
  t.after(() => fs.rmSync(website, { recursive: true, force: true }));
  const include = (href) => `<!--#include virtual="${href}" -->`;
  const page = path.join(website, 'index.html');
  const unresolved = include('/missing.html') + include('https://other.example/part.html');
  fs.mkdirSync(path.join(website, 'parts'));
  fs.writeFileSync(page, include('/parts/1.html') + unresolved);
  for (let n = 1; n <= 9; n++) fs.writeFileSync(path.join(website, 'parts', `${n}.html`), `[${n}]` + include(`${n + 1}.html`));
  assert.equal(readCaptureHtml(website, page), '[1][2][3][4][5][6][7][8]' + include('9.html') + unresolved);
});

test('routes come from the capture receipt for directory and file sites', (t) => {
  for (const [paths, routes] of [
    [['website/index.html', 'website/privacy-policy/index.html', 'website/about/index.html'], ['/', '/about/', '/privacy-policy/']],
    [['website/index.html', 'website/store.html', 'website/about.html', 'website/products.html'], ['/', '/about.html', '/products.html', '/store.html']],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-routes-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    for (const file of paths) {
      const document = path.join(root, file);
      fs.mkdirSync(path.dirname(document), { recursive: true });
      fs.writeFileSync(document, '');
    }
    fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ routes: paths.map((p) => ({ path: p })) }));
    assert.deepEqual(captureRoutes(root), routes);
    // Each route reads back the document it was captured from.
    assert.deepEqual(captureRoutes(root).map((route) => path.relative(root, routeDocument(path.join(root, 'website'), route))).sort(), [...paths].sort());
  }
});

test('triage inlines a finding’s source route when WordPress changes the slug', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-triage-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const capture = path.join(root, 'capture');
  const source_route = '/%C3%A0-propos/';
  const document = path.join(capture, 'website', source_route, 'index.html');
  const html = '<h1>À propos</h1>';
  fs.mkdirSync(path.dirname(document), { recursive: true });
  fs.writeFileSync(document, html);
  const here = path.join(root, 'loop');
  fs.mkdirSync(path.join(here, 'predicates'), { recursive: true });
  copyLoopModules(here);
  // Triage should complete even when the page predicate cannot reproduce the finding.
  fs.writeFileSync(path.join(here, 'predicates', 'non_core_block.mjs'), 'process.exit(1);');
  const work = path.join(root, 'triage');
  const { reduceAndFile } = issueEffects({ here, args: { work }, result: { site: root }, repos: { 'blocks-engine': { predicate_root: true } }, transformer: root, reimport: { capture } });
  const permalink = new URL('/a-propos/', 'https://example.test');
  const receipt = { skipped_targets: [{ source_path: 'website/blog/tags/audit/index.html', route: '/blog/tags/audit', reason: 'native_taxonomy_archive', wordpress_route: '/tag/audit/' }] };
  const routes = importedSourceRoutes([{ source_path: path.relative(capture, document), materialized_post_id: 17 }], { posts: { 17: { permalink: permalink.href } } }, receipt);
  const route = permalink.pathname;
  assert.equal(routes.get(route), source_route);
  assert.equal(routes.get('/tag/audit/'), '/blog/tags/audit/');
  const finding = { signature: 'accented-route', check: 'non_core_block', owner_repo: 'blocks-engine', occurrences: [{ route, source_route: routes.get(route) }] };
  assert.deepEqual(await reduceAndFile([finding]), [{ status: 'untracked', reason: 'predicate does not reproduce on the captured page' }]);
  const pages = path.join(work, 'pages');
  assert.deepEqual(fs.readdirSync(pages).map((file) => fs.readFileSync(path.join(pages, file), 'utf8')), [html]);
  const [missing] = await reduceAndFile([{ ...finding, occurrences: [{ route: '/missing/' }] }]);
  assert.equal(missing.status, 'untracked');
  assert.match(missing.reason, /no capture document.*\/missing\//);
});

test('reduceAndFile reduces findings concurrently and files the same results in input order', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'triage-reduction-pool-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const capture = path.join(root, 'capture');
  fs.mkdirSync(path.join(capture, 'website'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'website', 'index.html'), '<p>Keep me</p>');
  const here = path.join(root, 'loop');
  fs.mkdirSync(path.join(here, 'predicates'), { recursive: true });
  copyLoopModules(here);
  fs.writeFileSync(path.join(here, 'predicates', 'delayed.mjs'), `
    import fs from 'node:fs';
    import { setTimeout } from 'node:timers/promises';
    await setTimeout(45);
    process.exit(fs.readFileSync(process.argv[3], 'utf8').includes('<p>') ? 0 : 1);
  `);
  fs.writeFileSync(path.join(root, 'reduce-finding.mjs'), `
    import { parseArgs, runCli } from ${JSON.stringify(new URL('../../reduce-finding.mjs', import.meta.url).href)};
    await runCli(parseArgs(process.argv.slice(2)));
  `);
  // Issue bodies record the reducer checkout's commit.
  execFileSync('git', ['init', '-q', root]);
  execFileSync('git', ['-C', root, '-c', 'user.name=Test', '-c', 'user.email=test@localhost', 'commit', '-q', '--no-gpg-sign', '--allow-empty', '-m', 'Fixture']);

  const findings = Array.from({ length: 6 }, (_, index) => ({
    signature: `finding-${index}`, subject: `subject-${index}`, check: 'delayed', stage: 'editability',
    owner_repo: 'engine', occurrences: [{ route: '/', evidence: {} }],
  }));
  const measure = async (width) => {
    process.env.IMPORT_LOOP_REDUCTION_CONCURRENCY = String(width);
    const work = path.join(root, `work-${width}`);
    const filed = [];
    const { reduceAndFile } = issueEffects({ here, args: { work }, result: { site: root }, repos: { engine: { predicate_root: true, github: 'owner/engine' } }, transformer: root, reimport: { capture }, trunk: 'test-trunk', log() {},
      run(_resource, _action, ...args) {
        const file = args.at(-1);
        filed.push({ signature: path.basename(path.dirname(file)), body: fs.readFileSync(file, 'utf8') });
        return `issue/${filed.length}`;
      },
    });
    const start = performance.now();
    const entries = await reduceAndFile([...findings, findings[0]]);
    const elapsed = performance.now() - start;
    const results = entries.map(({ reduced, ...entry }) => ({ ...entry, html: fs.readFileSync(reduced, 'utf8'), reduction: JSON.parse(fs.readFileSync(path.join(path.dirname(reduced), 'reduction.json'), 'utf8')) }));
    return { elapsed, filed, results };
  };
  const env = { ...process.env };
  t.after(() => {
    for (const name of ['IMPORT_LOOP_REDUCTION_CONCURRENCY', 'REDUCE_FINDING_CANDIDATE_CONCURRENCY']) {
      if (env[name] === undefined) delete process.env[name];
      else process.env[name] = env[name];
    }
  });
  process.env.REDUCE_FINDING_CANDIDATE_CONCURRENCY = '1';
  const serial = await measure(1);
  const pooled = await measure(3);
  assert.ok(pooled.elapsed < serial.elapsed * 0.7, `pool: ${pooled.elapsed} ms; serial: ${serial.elapsed} ms`);
  assert.deepEqual(pooled.results, serial.results);
  assert.deepEqual(pooled.filed, serial.filed);
  assert.deepEqual(pooled.filed.map(({ signature }) => signature), findings.map(({ signature }) => signature));
  assert.equal(pooled.results.at(-1).filed, false);
  assert.ok(pooled.results.every(({ reduction }) => reduction.signature.check === 'delayed'));
});

test('a page saved in an issue is the acceptance repro only while it reproduces', async (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'triage-acceptance-repro-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const capture = path.join(root, 'capture');
  fs.mkdirSync(path.join(root, 'predicates'));
  // Reproduces only on the defect, with the issue's own target and the pass's capture.
  fs.writeFileSync(path.join(root, 'predicates', 'saved.mjs'), `
    import fs from 'node:fs';
    const { subject } = JSON.parse(process.env.PREDICATE_TARGET);
    process.exit(subject === "it's saved" && process.env.PREDICATE_CAPTURE === ${JSON.stringify(capture)} && fs.readFileSync(process.argv[3], 'utf8').includes('<b>') ? 0 : 1);
  `);
  const logs = [];
  const { acceptanceRepro } = issueEffects({ here: root, args: { work: root }, result: { site: root }, repos: { engine: { predicate_root: true } }, transformer: root, reimport: { capture }, log: (...parts) => logs.push(parts.join(' ')) });
  const page = '<b>Defect</b>\n<pre>\n```\ncode\n```\n</pre>';
  for (const [signature, info, html, eol, reproduces] of [
    ['info-string', 'html', page, '\n', true],
    ['bare-fence', '', page, '\r\n', true],
    ['no-longer-reproduces', 'html', '<p>Fixed</p>', '\n', false],
  ]) {
    const body = ['## Reduced page (40 bytes)', '', 'Reduced from 900 bytes.', '', `\`\`\`\`${info}`, html, '````', '', '## Reproduce', '', 'Prose, not <b>the page</b>.', '', '```',
      `PREDICATE_TARGET='{"subject":"it'\\''s saved"}' \\`, '  PREDICATE_CAPTURE=<the site capture> \\', '  node predicate.mjs', '```'].join('\n').replaceAll('\n', eol);
    logs.length = 0;
    const repro = await acceptanceRepro({ signature, check: 'saved', subject: 'current', owner_repo: 'engine', occurrences: [{ route: '/' }] }, body);
    const dir = path.join(root, signature, 'acceptance-repro');
    assert.equal(repro, reproduces ? path.join(dir, 'repro.json') : null, signature);
    assert.equal(fs.existsSync(dir), reproduces, signature);
    if (reproduces) assert.equal(fs.readFileSync(path.join(dir, 'source.html'), 'utf8'), html, signature);
    else assert.match(logs.join('\n'), /no-longer-reproduces.*does not reproduce/);
  }
});

test('template sampling advises only for members with a captured representative', () => {
  const receipt = JSON.parse(fs.readFileSync(new URL('./fixtures/template-sampled-receipt.json', import.meta.url), 'utf8'));
  const [home, first, second, third] = ['/', '/post/first/', '/post/second/', '/post/third/'].map((route) => `https://example.com${route}`);
  const groups = { groups: [
    { id: 'template-1', representative: home, members: [home] },
    { id: 'template-2', representative: first, members: [first, second, third] },
  ] };
  const findings = captureCoverageFindings(receipt, groups);
  assert.deepEqual(findings.map(({ check }) => [check, severityOf(check)]), [['capture_routes_uncompared', 'advisory']]);
  assert.deepEqual(findings[0].evidence, {
    routes_derived: 1, routes_omitted: 1,
    routes: [
      { url: second, template_group: 'template-2', status: 'derived' },
      { url: third, template_group: 'template-2', status: 'omitted' },
    ],
  });

  // The selected representative counts only if it actually made it into the export.
  const uncovered = { ...receipt, routes: receipt.routes.filter(({ url }) => url !== first) };
  assert.deepEqual(captureCoverageFindings(uncovered, groups).map(({ check }) => severityOf(check)), ['blocker']);

  // A representative the capture recorded as a redirect alias is represented by
  // the canonical route it holds; an alias of a route it does not hold is not.
  const alias = 'https://example.com/products';
  const aliased = { ...receipt, routes: receipt.routes.map((row) => (row.url === home ? { ...row, url: alias } : row)), duplicateRoutes: [{ url: home, canonicalUrl: alias, path: 'website/index.html' }] };
  assert.deepEqual(captureCoverageFindings(aliased, groups).map(({ check }) => check), ['capture_routes_uncompared']);
  const dangling = { ...aliased, routes: aliased.routes.filter(({ url }) => url !== alias) };

  // A derived member the capture holds as a redirect alias of its representative
  // is held, not omitted (a blog post reached by two URLs, #3979).
  const derivedAlias = { ...receipt,
    routes: receipt.routes.filter(({ url }) => url !== second),
    duplicateRoutes: [{ url: second, canonicalUrl: first, path: 'website/post/first/index.html' }] };
  const derivedAliasFindings = captureCoverageFindings(derivedAlias, groups);
  assert.deepEqual(derivedAliasFindings.map(({ check }) => check), ['capture_routes_uncompared']);
  assert.deepEqual(derivedAliasFindings[0].evidence.routes.map(({ url, status }) => [url, status]), [[second, 'derived'], [third, 'omitted']]);
  // The alias counts only while its canonical route was captured.
  const failedCanonical = { ...derivedAlias, discoveryDiagnostics: [...derivedAlias.discoveryDiagnostics, { code: 'route_capture_failed', url: first, reason: 'Navigation timed out' }] };
  const failedCanonicalOmitted = captureCoverageFindings(failedCanonical, groups).find(({ check }) => check === 'capture_routes_omitted');
  assert.ok(failedCanonicalOmitted.evidence.routes.some(({ url }) => url === second));
  assert.deepEqual(captureCoverageFindings(dangling, groups).find(({ check }) => check === 'capture_routes_omitted').evidence.template_groups, ['template-1']);

  const failed = { ...receipt, discoveryDiagnostics: [...receipt.discoveryDiagnostics,
    { code: 'route_capture_failed', url: third, reason: 'Navigation timed out' },
    { code: 'route_not_found', url: 'https://example.com/gone', reason: 'HTTP 404' },
  ] };
  const failedFindings = captureCoverageFindings(failed, groups);
  assert.deepEqual(failedFindings.find(({ check }) => check === 'capture_routes_uncompared').evidence.routes.map(({ url }) => url), [second]);
  const missing = failedFindings.find(({ check }) => check === 'capture_routes_missing');
  assert.equal(severityOf(missing.check), 'blocker');
  assert.deepEqual(missing.evidence.routes.map(({ code }) => code), ['route_capture_failed']);
  // A route the source answers 404 is a source limit, not a lost page.
  const absent = failedFindings.find(({ check }) => check === 'capture_routes_absent');
  assert.equal(severityOf(absent.check), 'advisory');
  // A popup the capture lacks is named; other findings stay as they are.
  const popup = { url: first, reason: 'popup trigger "Join" has no recorded popup' };
  const lost = captureCoverageFindings({ ...failed, discoveryDiagnostics: [...failed.discoveryDiagnostics, { code: 'interaction_unreplayable', ...popup }] }, groups);
  assert.deepEqual(lost.slice(0, -1), failedFindings);
  assert.deepEqual([lost.at(-1).check, severityOf(lost.at(-1).check), lost.at(-1).evidence.interactions], ['capture_interactions_incomplete', 'advisory', [popup]]);
  assert.deepEqual(absent.evidence.routes.map(({ url }) => url), ['https://example.com/gone']);
});

test('template-limit receipts advise on sampled omissions only when the group was captured', () => {
  const receipt = JSON.parse(fs.readFileSync(new URL('./fixtures/template-sampled-receipt.json', import.meta.url), 'utf8'));
  const [home, first, second, third, fourth, tag, gone] = ['/', '/post/first/', '/post/second/', '/post/third/', '/post/fourth/', '/tag/quotes/', '/gone'].map((route) => `https://example.com${route}`);
  const samplingCode = 'route_omitted_by_template_sampling';
  const omitted = (url) => ({ code: samplingCode, url, reason: 'template group already sampled' });
  const sampled = { ...receipt,
    captureOptions: { ...receipt.captureOptions, routeLimit: 'templates' },
    summary: { ...receipt.summary, routesOmitted: 2 },
    discoveryDiagnostics: [...receipt.discoveryDiagnostics.filter(({ code }) => code !== 'route_omitted_by_budget'), omitted(third), omitted(fourth)],
  };
  const groups = { groups: [
    { id: 'template-1', representative: home, members: [home] },
    { id: 'template-2', representative: first, members: [first, second, third, fourth] },
  ] };
  const findings = captureCoverageFindings(sampled, groups);
  assert.deepEqual(findings.map(({ check }) => [check, severityOf(check)]), [['capture_routes_uncompared', 'advisory']]);
  assert.deepEqual(findings[0].evidence, {
    routes_derived: 1, routes_omitted: 2,
    routes: [
      { url: second, template_group: 'template-2', status: 'derived' },
      { url: third, template_group: 'template-2', status: 'omitted' },
      { url: fourth, template_group: 'template-2', status: 'omitted' },
    ],
  });

  const unrepresented = { ...sampled,
    summary: { ...sampled.summary, routesOmitted: 3 },
    discoveryDiagnostics: [...sampled.discoveryDiagnostics, omitted(tag)],
  };
  const unrepresentedGroups = { groups: [...groups.groups, { id: 'template-3', representative: tag, members: [tag] }] };
  const blocked = captureCoverageFindings(unrepresented, unrepresentedGroups).find(({ check }) => check === 'capture_routes_omitted');
  assert.equal(severityOf(blocked.check), 'blocker');
  assert.equal(blocked.evidence.routes_omitted, 1);
  assert.deepEqual(blocked.evidence.template_groups, ['template-3']);
  assert.equal(blocked.evidence.route_limit, 'templates');
  assert.deepEqual(blocked.evidence.routes.map(({ url, code }) => [url, code]), [[tag, samplingCode]]);

  const failed = { ...sampled, summary: { ...sampled.summary, routesFailed: 1 }, discoveryDiagnostics: [...sampled.discoveryDiagnostics,
    { code: 'route_capture_failed', url: fourth, reason: 'Navigation timed out' },
    { code: 'route_not_found', url: gone, reason: 'HTTP 404' },
  ] };
  const failedFindings = captureCoverageFindings(failed, groups);
  assert.deepEqual(failedFindings.find(({ check }) => check === 'capture_routes_uncompared').evidence.routes.map(({ url }) => url), [second, third]);
  const missing = failedFindings.find(({ check }) => check === 'capture_routes_missing');
  assert.equal(severityOf(missing.check), 'blocker');
  assert.deepEqual(missing.evidence.routes.map(({ url, code }) => [url, code]), [[fourth, 'route_capture_failed']]);
  const absent = failedFindings.find(({ check }) => check === 'capture_routes_absent');
  assert.equal(severityOf(absent.check), 'advisory');
  assert.deepEqual(absent.evidence.routes.map(({ url }) => url), [gone]);
});

test('a WordPress route reads its capture document however the capture saved it', () => {
  const website = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-case-'));
  fs.mkdirSync(path.join(website, 'shop', 'Suspension'), { recursive: true });
  fs.writeFileSync(path.join(website, 'shop', 'Suspension', 'index.html'), 'suspension');
  fs.writeFileSync(path.join(website, 'shop', 'index-query-1.html'), 'query variant');
  for (const [route, content] of [['/shop/suspension/', 'suspension'], ['/shop/index-query-1/', 'query variant']]) {
    assert.equal(fs.readFileSync(routeDocument(website, route), 'utf8'), content);
  }
});

test('a route folded into a page with different text is reported; aliases and query renditions are not', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-folded-'));
  const site = 'https://spa.example/';
  const pages = { '': 'Home', about: 'About us', alias: 'Home', 'gallery?c=x': 'Gallery X' };
  fs.mkdirSync(path.join(root, 'html')); fs.mkdirSync(path.join(root, 'screenshots'));
  const entries = {};
  for (const [route, text] of Object.entries(pages)) {
    const file = `html/${route.replace(/\W/g, '-') || 'homepage'}.html`;
    fs.writeFileSync(path.join(root, file), `<html><head><link rel="canonical" href="${site}"><script>x()</script></head><body><h1>${text}</h1></body></html>`);
    entries[site + route] = { html: file };
  }
  fs.writeFileSync(path.join(root, 'screenshots', 'manifest.json'), JSON.stringify({ version: 1, entries }));
  fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ duplicateRoutes: ['about', 'alias', 'gallery?c=x'].map((r) => ({ url: site + r, canonicalUrl: site })) }));
  assert.deepEqual(foldedRoutes(root), [{ route: '/about', canonical: '/' }]);
});

test('source device documents: a dual-document route blocks, a diverged one advises, a single document reports nothing', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-devices-'));
  const rv = (outcome, extra = {}) => ({ variants: 1, outcome, css: 'shared', matchedNodes: 40, desktopOnlyElements: 0, mobileOnlyElements: 0, ...extra });
  fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ routes: [
    { path: 'website/index.html', responsiveVariants: rv('collapsed-identity-subset', { divergedComponents: 6, css: 'viewport-scoped' }) },
    { path: 'website/about/index.html', responsiveVariants: rv('collapsed-identity-subset', { desktopOnlyElements: 1, divergedComponents: 3 }) },
    { path: 'website/home-alt-bedford/index.html', responsiveVariants: rv('dual-structural', { variants: 2 }) },
    { path: 'website/blog/index.html', responsiveVariants: rv('collapsed-equivalent') },
    { path: 'website/contact/index.html' },
  ] }));
  const found = sourceDeviceDocuments(root);
  assert.deepEqual(found.map(({ route, severity, subject }) => [route, severity, subject]), [
    ['/', 'advisory', 'viewport_divergence'],
    ['/about/', 'advisory', 'viewport_divergence'],
    ['/home-alt-bedford/', 'blocker', 'dual_document'],
  ]);
  assert.deepEqual(found[2].evidence, { outcome: 'dual-structural', variants: 2, matchedNodes: 40, desktopOnlyElements: 0, mobileOnlyElements: 0, divergedComponents: 0, css: 'shared' });

  fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ routes: [{ path: 'website/index.html' }] }));
  assert.deepEqual(sourceDeviceDocuments(root), []);
});

test('a route the compare declares but the portable site lost is unexported', () => {
  const url = 'https://site.example/';
  const parity = { scores: [{ route: '/' }, { route: '/about/' }], pending: [{ route: 'https://site.example/menu', reason: 'Declared source route has no portable capture or frozen boundary' }, { route: 'https://site.example/about' }] };
  assert.deepEqual(unexportedRoutes(['/', '/about/'], parity, url), ['https://site.example/menu']);
  assert.deepEqual(unexportedRoutes(['/', '/about/', '/menu/'], parity, url), []);
  assert.deepEqual(unexportedRoutes(['/', '/about/'], parity, url, captureCoverageFindings({ discoveryDiagnostics: [{ code: 'route_not_found', url: 'https://site.example/menu/' }] })), []);
});

test('a declared route the capture sampled out of a captured template is not unexported', () => {
  const url = 'https://site.example/';
  const [kept, sampled, variant, lost, orphan] = ['tags/a', 'tags/b', 'shop?page=2', 'shop', 'team/x'].map((route) => url + route);
  const receipt = {
    captureOptions: { routeLimit: 'templates', templateClusters: true },
    routes: [{ url, path: 'website/index.html' }, { url: kept, path: 'website/tags/a/index.html' }],
    discoveryDiagnostics: [sampled, variant, orphan].map((omitted) => ({ code: 'route_omitted_by_template_sampling', url: omitted })),
  };
  const groups = { groups: [{ id: 't1', members: [url] }, { id: 't2', members: [kept, sampled, variant] }, { id: 't3', members: [orphan] }] };
  const declared = (...routes) => ({ scores: [{ route: '/' }, { route: '/tags/a/' }], pending: routes.map((route) => ({ route })) });
  const unexported = (parity) => unexportedRoutes(['/', '/tags/a/'], parity, url, captureCoverageFindings(receipt, groups));
  assert.deepEqual(unexported(declared(`${sampled}/`, variant)), []);
  // A page with no diagnostic is lost even when its query variant was sampled
  // out; so is an omitted member of a template with no captured page.
  assert.deepEqual(unexported(declared(sampled, variant, lost, orphan)), [lost, orphan]);
});

test('a reference whose form controls differ from the exported page is drift; renumbered ids, capture dialog and listbox panels and closed dialogs are not', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-drift-'));
  const form = (...fields) => `<form>${fields.join('')}<input type="hidden" name="t"></form><script>"<select>"</script>`;
  const pages = {
    booking: [form('<input id="name">', '<select id="combo"></select>'), form('<input id="n4">')],
    contact: [form('<input id="email" type="email">'), form('<input id="n9" type="email">')],
    consent: [form('<input type="checkbox">'), form('<input type="checkbox">') + '<div hidden data-blocks-engine-capture-dialog-panel="x"><div><input type="checkbox"></div></div>'],
    phone: [form('<input type="text">'), form('<button type="button" aria-haspopup="listbox" data-blocks-engine-capture-listbox-trigger="0">+1</button><div hidden data-blocks-engine-capture-listbox-panel="0"><input type="text" role="combobox"><div role="option">+1</div></div>', '<input type="text">')],
    search: [form('<input type="email">') + '<dialog><input type="search"></dialog>', form('<input type="email">') + '<button aria-haspopup="dialog">Search</button><div hidden data-blocks-engine-capture-dialog-panel="x"><dialog open><input type="search"></dialog></div><dialog><select></select></dialog>'],
    newsletter: [form('<input type="email">') + '<dialog open><input type="checkbox"></dialog>', form('<input type="email">')],
  };
  fs.mkdirSync(path.join(root, 'reference'));
  const entries = [];
  for (const [route, [reference, exported]] of Object.entries(pages)) {
    fs.mkdirSync(path.join(root, 'website', route), { recursive: true });
    fs.writeFileSync(path.join(root, 'website', route, 'index.html'), exported);
    fs.writeFileSync(path.join(root, 'reference', `${route}.html`), reference);
    entries.push({ route: `/${route}/`, viewport: 390, document: { path: `reference/${route}.html` } });
  }
  fs.writeFileSync(path.join(root, 'fidelity-reference.json'), JSON.stringify({ entries }));
  fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ routes: Object.keys(pages).map((route) => ({ path: `website/${route}/index.html` })) }));
  assert.deepEqual(referenceDrift(root, 'https://spa.example/'), [
    { route: '/booking/', width: 390, subject: 'form_controls', evidence: { reference: 'reference/booking.html', missing: { select: 1 }, extra: {} } },
    { route: '/newsletter/', width: 390, subject: 'form_controls', evidence: { reference: 'reference/newsletter.html', missing: { 'input[type=checkbox]': 1 }, extra: {} } },
  ]);
});

test('a reference image painted from a rendition the export does not reference is drift', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-renditions-'));
  const write = (file, body) => { fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true }); fs.writeFileSync(path.join(root, file), body); };
  const cdn = (w) => `https://cdn.example/photo.jpg/fill/w_${w}/photo.webp`;
  write('resources/w348.webp', 'small'); write('resources/w379.webp', 'large');
  write('website/media/photo-4.webp', 'large');
  write('website/manifest.json', JSON.stringify({ resources: { [cdn(348)]: { path: 'resources/w348.webp' }, [cdn(379)]: { path: 'resources/w379.webp' } } }));
  write('website/booking/index.html', '<!--#include virtual="../parts/header.html" -->');
  write('website/parts/header.html', '<img src="/media/photo-4.webp" srcset="/media/photo-4.webp 1x">');
  write('reference/390.html', `<img src="${cdn(348)}">`);
  write('reference/1440.html', `<img src="${cdn(379)}">`);
  write('fidelity-reference.json', JSON.stringify({ entries: [390, 1440].map((viewport) => ({ route: '/booking/', viewport, document: { path: `reference/${viewport}.html` } })) }));
  write('capture-receipt.json', JSON.stringify({ routes: [{ path: 'website/booking/index.html' }] }));
  assert.deepEqual(referenceDrift(root, 'https://spa.example/'), [{ route: '/booking/', width: 390, subject: 'image_renditions', evidence: { reference: 'reference/390.html', missing: [cdn(348)] } }]);
});

test('an export with one document per device counts only the document the reference profile is shown', () => {
  const show = (selected, document) => `html[data-blocks-engine-capture-selected-document="${selected}"] [data-blocks-engine-capture-device-document="${document}"]{display:contents!important}`;
  const visibility = `<style>[data-blocks-engine-capture-device-document]{display:none!important}html:not([data-blocks-engine-capture-selected-document]) [data-blocks-engine-capture-device-document="desktop"]{display:contents!important}${show('desktop', 'desktop')}${show('mobile', 'mobile')}${show('tablet', 'desktop')}</style>`;
  const form = (...fields) => `<form><input type="text"><input type="email"><textarea></textarea>${fields.join('')}</form>`;
  const copy = (device, ...fields) => `<div data-blocks-engine-capture-device-document="${device}">${form(...fields)}</div>`;
  const search = '<form><input type="search"></form>';
  const assembly = (device) => `<div class="data-blocks-engine-capture-${device}-document" data-blocks-engine-capture-document-scope>${search}</div>`;
  const phone = [[390, 'mobile']];
  const contact = '<form><input type="text"></form>';
  const select = (caption = 'colour') => `<select aria-labelledby="${caption}"><option>Red</option></select>`;
  const dropdown = (hidden = '', options = '<div role="option">Red</div>') => `<button role="combobox" aria-labelledby="colour" data-blocks-engine-capture-listbox-trigger="0"${hidden}>Choose</button><div hidden data-blocks-engine-capture-listbox-panel="0"><div role="listbox">${options}</div></div>`;
  for (const [name, exported, profiles, reference, drift, parts = {}] of [
    ['one copy per device', visibility + copy('desktop') + copy('mobile'), phone, form(), null],
    ['tablet shown the desktop copy', visibility + copy('desktop') + copy('mobile', '<select></select>'), [[390, 'tablet']], form(), null],
    ['no device documents', form() + form(), phone, form(), { missing: {}, extra: { 'input[type=text]': 1, 'input[type=email]': 1, textarea: 1 } }],
    ['shown copy has a select the reference lacks', visibility + copy('desktop') + copy('mobile', '<select></select>'), phone, form(), { missing: {}, extra: { select: 1 } }],
    ['responsive assembly at phone and desktop widths', assembly('desktop') + assembly('mobile'), [...phone, [1440, 'desktop']], search, null],
    ['responsive assembly without a mobile document at phone and desktop widths', assembly('desktop'), [...phone, [1440, 'desktop']], search, null],
    ['reconciled document hides the desktop search on phones', `<div data-blocks-engine-capture-device-hide="tablet mobile">${search}</div>` + contact, phone, contact, null],
    ['reconciled document keeps the desktop search on desktops', `<div data-blocks-engine-capture-device-hide="tablet mobile">${search}</div>` + contact, [[1440, 'desktop']], search + contact, null],
    ['reconciled document shows a phone-only field on phones alone', `<div data-blocks-engine-capture-device-only="mobile">${search}</div>` + contact, phone, search + contact, null],
    ['reconciled document hides a phone-only field elsewhere', `<div data-blocks-engine-capture-device-only="mobile">${search}</div>` + contact, [[1440, 'desktop'], [768, 'tablet']], contact, null],
    ['a field hidden only on tablets still counts on phones', `<div data-blocks-engine-capture-device-hide="tablet">${search}</div>` + contact, phone, contact, { missing: {}, extra: { 'input[type=search]': 1 } }],
    ['a dropdown with recorded choices stands in for the phone select', dropdown(), phone, select(), null],
    ['the same dropdown on desktops is no extra control', dropdown(), [[1440, 'desktop']], '<button role="combobox" aria-labelledby="colour"></button>', null],
    ['a dropdown hidden on phones leaves the select missing', dropdown(' data-blocks-engine-capture-device-hide="mobile"'), phone, select(), { missing: { select: 1 }, extra: {} }],
    ['a dropdown without recorded choices leaves the select missing', dropdown('', ''), phone, select(), { missing: { select: 1 }, extra: {} }],
    ['a dropdown for another field leaves the select missing', dropdown(), phone, select('size'), { missing: { select: 1 }, extra: {} }],
    ['one dropdown stands in for one select', dropdown(), phone, select() + select('size'), { missing: { select: 1 }, extra: {} }],
    ['shared header contains the search control', '<!--#include virtual="/parts/header.html" -->' + contact, phone, search + contact, null, { 'parts/header.html': search }],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-device-drift-'));
    const write = (file, body) => { fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true }); fs.writeFileSync(path.join(root, file), body); };
    write('website/contact/index.html', exported);
    for (const [file, html] of Object.entries(parts)) write(`website/${file}`, html);
    write('reference/contact.html', reference);
    write('fidelity-reference.json', JSON.stringify({ entries: profiles.map(([viewport, profile]) => ({ route: '/contact/', viewport, profile, document: { path: 'reference/contact.html' } })) }));
    write('capture-receipt.json', JSON.stringify({ routes: [{ path: 'website/contact/index.html' }] }));
    assert.deepEqual(referenceDrift(root, 'https://spa.example/'), drift ? [{ route: '/contact/', width: 390, subject: 'form_controls', evidence: { reference: 'reference/contact.html', ...drift } }] : [], name);
  }
});

test('reference drift counts active controls and skips closed dialogs and hidden tab panels', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-panel-drift-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  fs.mkdirSync(path.join(root, 'website'));
  fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ routes: [{ path: 'website/index.html' }] }));
  fs.writeFileSync(path.join(root, 'fidelity-reference.json'), JSON.stringify({
    entries: [{ route: '/', viewport: 390, document: { path: 'reference.html' } }],
  }));

  const dialog = '<section role="dialog" aria-hidden="true"><div><input type="search"></div></section>';
  const hiddenTab = '<section role="tabpanel" hidden><input type="text"><textarea></textarea></section>';
  const active = '<section role="dialog" aria-hidden="false"><input type="email"></section><section role="tabpanel"><select></select></section><div aria-hidden="true"><input type="tel"></div>';
  const missing = { 'input[type=email]': 1, select: 1, 'input[type=tel]': 1 };
  for (const [reference, exported, expectedMissing] of [
    [dialog + active, hiddenTab + active, {}],
    [hiddenTab + active, dialog, missing],
  ]) {
    fs.writeFileSync(path.join(root, 'reference.html'), reference);
    fs.writeFileSync(path.join(root, 'website/index.html'), exported);
    assert.deepEqual(referenceDrift(root, 'https://spa.example/'), Object.keys(expectedMissing).length ? [{
      route: '/', width: 390, subject: 'form_controls',
      evidence: { reference: 'reference.html', missing: expectedMissing, extra: {} },
    }] : []);
  }
});

test('a phase budget grows from the site\'s own recent timing, across chains', (t) => {
  const loopDir = fileURLToPath(new URL('../', import.meta.url));
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-history-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const capture = path.join(dir, 'capture');
  fs.mkdirSync(capture);
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ routes: [{}, {}, {}, {}] }));
  const output = path.join(dir, 'output.json');
  const budget = (pass, phase = 'import') => {
    const r = spawnSync(process.execPath, [path.join(loopDir, 'step-budget.mjs'), phase, path.join(dir, pass), capture, '1s', '0', '0', 'bash', '-c', 'echo \'{"imported":true}\' > "$HOMEBOY_STEP_OUTPUT"'], {
      encoding: 'utf8', env: { ...process.env, HOMEBOY_STEP_OUTPUT: output }, timeout: 8000,
    });
    assert.equal(r.status, 0, r.stderr);
    return JSON.parse(fs.readFileSync(output)).timing;
  };
  const write = (name, record) => fs.writeFileSync(path.join(dir, name), JSON.stringify(record));
  // No history: the minimum.
  fs.writeFileSync(path.join(dir, 'other-p1-import-timing.json'), JSON.stringify({ seconds_per_route: 100 }));
  fs.writeFileSync(path.join(dir, 'site-extra-s1-p1-import-timing.json'), JSON.stringify({ seconds_per_route: 100 }));
  assert.deepEqual([budget('site-s2-p1').budget_seconds, budget('site-s2-p1').budget_basis], [1, 'minimum']);
  fs.rmSync(path.join(dir, 'site-s2-p1-import-timing.json'));
  // An earlier chain's measured import: 1.5x its per-route time for this pass's routes.
  write('site-s1-p3-import-timing.json', { seconds_per_route: 2 });
  assert.deepEqual([budget('site-s2-p1').budget_seconds, budget('site-s2-p1').budget_basis], [12, 'history']);
  fs.rmSync(path.join(dir, 'site-s2-p1-import-timing.json'));
  // An overrun counts as at least its elapsed time.
  write('site-s2-p1-import-budget.json', { code: 'step_budget_exceeded', elapsed_seconds: 20, routes: 4 });
  assert.equal(budget('site-s2-p2').budget_seconds, 30);
  // A reused (unmeasured) capture is no sample; another phase is not either.
  write('site-s2-p2-capture-timing.json', { seconds_per_route: null });
  write('site-s2-p3-capture-timing.json', { seconds_per_route: 50 });
  assert.equal(budget('site-s2-p4').budget_seconds, 30);
});
