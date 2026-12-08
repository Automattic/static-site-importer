import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { captureCoverageFindings, captureRoutes, foldedRoutes, referenceDrift, severityOf, sourceDeviceDocuments, unexportedRoutes } from '../checks.mjs';
import { routeDocument } from '../lib.mjs';

test('routes come from the capture receipt for directory and file sites', () => {
  for (const [paths, routes] of [
    [['website/index.html', 'website/privacy-policy/index.html', 'website/about/index.html'], ['/', '/about/', '/privacy-policy/']],
    [['website/index.html', 'website/store.html', 'website/about.html', 'website/products.html'], ['/', '/about.html', '/products.html', '/store.html']],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-routes-'));
    fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify({ routes: paths.map((p) => ({ path: p })) }));
    assert.deepEqual(captureRoutes(root), routes);
    // Each route reads back the document it was captured from.
    assert.deepEqual(captureRoutes(root).map((route) => path.relative(root, routeDocument(path.join(root, 'website'), route))).sort(), [...paths].sort());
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
  assert.deepEqual(captureCoverageFindings(dangling, groups).find(({ check }) => check === 'capture_routes_omitted').evidence.template_groups, ['template-1']);

  const failed = { ...receipt, discoveryDiagnostics: [...receipt.discoveryDiagnostics,
    { code: 'route_capture_failed', url: third, reason: 'Navigation timed out' },
    { code: 'route_not_found', url: 'https://example.com/gone', reason: 'HTTP 404' },
  ] };
  const failedFindings = captureCoverageFindings(failed, groups);
  assert.deepEqual(failedFindings.find(({ check }) => check === 'capture_routes_uncompared').evidence.routes.map(({ url }) => url), [second]);
  const missing = failedFindings.find(({ check }) => check === 'capture_routes_missing');
  assert.equal(severityOf(missing.check), 'blocker');
  assert.deepEqual(missing.evidence.routes.map(({ code }) => code), ['route_capture_failed', 'route_not_found']);

  // `--route-limit templates`: members left out of the browser sample of a
  // represented group advise; a group with no captured member still blocks.
  const [fourth, tag] = ['/post/fourth/', '/tag/quotes/'].map((route) => `https://example.com${route}`);
  const sampled = { ...receipt,
    captureOptions: { ...receipt.captureOptions, routeLimit: 'templates' },
    summary: { ...receipt.summary, routesOmitted: 2 },
    discoveryDiagnostics: [...receipt.discoveryDiagnostics.filter(({ code }) => code !== 'route_omitted_by_budget'),
      { code: 'route_omitted_by_template_sampling', url: third, reason: 'template group already sampled' },
      { code: 'route_omitted_by_template_sampling', url: fourth, reason: 'template group already sampled' },
    ] };
  const sampledGroups = { groups: [...groups.groups.slice(0, 1), { ...groups.groups[1], members: [first, second, third, fourth] }] };
  const sampledFindings = captureCoverageFindings(sampled, sampledGroups);
  assert.deepEqual(sampledFindings.map(({ check }) => [check, severityOf(check)]), [['capture_routes_uncompared', 'advisory']]);
  assert.deepEqual(sampledFindings[0].evidence, {
    routes_derived: 1, routes_omitted: 2,
    routes: [
      { url: second, template_group: 'template-2', status: 'derived' },
      { url: third, template_group: 'template-2', status: 'omitted' },
      { url: fourth, template_group: 'template-2', status: 'omitted' },
    ],
  });

  const unrepresented = { ...sampled,
    summary: { ...sampled.summary, routesOmitted: 3 },
    discoveryDiagnostics: [...sampled.discoveryDiagnostics, { code: 'route_omitted_by_template_sampling', url: tag, reason: 'template group already sampled' }] };
  const unrepresentedGroups = { groups: [...sampledGroups.groups, { id: 'template-3', representative: tag, members: [tag] }] };
  const blocked = captureCoverageFindings(unrepresented, unrepresentedGroups).find(({ check }) => check === 'capture_routes_omitted');
  assert.equal(severityOf(blocked.check), 'blocker');
  assert.deepEqual(blocked.evidence.template_groups, ['template-3']);
  assert.equal(blocked.evidence.route_limit, 'templates');
  assert.deepEqual(blocked.evidence.routes.map(({ url, code }) => [url, code]), [[tag, 'route_omitted_by_template_sampling']]);

  const sampledFailed = { ...sampled, summary: { ...sampled.summary, routesFailed: 1 }, discoveryDiagnostics: [...sampled.discoveryDiagnostics,
    { code: 'route_capture_failed', url: fourth, reason: 'Navigation timed out' },
    { code: 'route_not_found', url: 'https://example.com/gone', reason: 'HTTP 404' },
  ] };
  const sampledFailedFindings = captureCoverageFindings(sampledFailed, sampledGroups);
  assert.deepEqual(sampledFailedFindings.find(({ check }) => check === 'capture_routes_uncompared').evidence.routes.map(({ url }) => url), [second, third]);
  assert.equal(severityOf(sampledFailedFindings.find(({ check }) => check === 'capture_routes_missing').check), 'blocker');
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
});

test('a reference whose form controls differ from the exported page is drift; renumbered ids and capture dialog and listbox panels are not', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-drift-'));
  const form = (...fields) => `<form>${fields.join('')}<input type="hidden" name="t"></form><script>"<select>"</script>`;
  const pages = {
    booking: [form('<input id="name">', '<select id="combo"></select>'), form('<input id="n4">')],
    contact: [form('<input id="email" type="email">'), form('<input id="n9" type="email">')],
    consent: [form('<input type="checkbox">'), form('<input type="checkbox">') + '<div hidden data-blocks-engine-capture-dialog-panel="x"><div><input type="checkbox"></div></div>'],
    phone: [form('<input type="text">'), form('<button type="button" aria-haspopup="listbox" data-blocks-engine-capture-listbox-trigger="0">+1</button><div hidden data-blocks-engine-capture-listbox-panel="0"><input type="text" role="combobox"><div role="option">+1</div></div>', '<input type="text">')],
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
  assert.deepEqual(referenceDrift(root, 'https://spa.example/'), [{ route: '/booking/', width: 390, subject: 'form_controls', evidence: { reference: 'reference/booking.html', missing: { select: 1 }, extra: {} } }]);
});

test('a reference image painted from a rendition the export does not reference is drift', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-renditions-'));
  const write = (file, body) => { fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true }); fs.writeFileSync(path.join(root, file), body); };
  const cdn = (w) => `https://cdn.example/photo.jpg/fill/w_${w}/photo.webp`;
  write('resources/w348.webp', 'small'); write('resources/w379.webp', 'large');
  write('website/media/photo-4.webp', 'large');
  write('website/manifest.json', JSON.stringify({ resources: { [cdn(348)]: { path: 'resources/w348.webp' }, [cdn(379)]: { path: 'resources/w379.webp' } } }));
  write('website/booking/index.html', '<img src="/media/photo-4.webp" srcset="/media/photo-4.webp 1x">');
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
  for (const [name, exported, profile, reference, drift] of [
    ['one copy per device', visibility + copy('desktop') + copy('mobile'), 'mobile', form(), null],
    ['tablet shown the desktop copy', visibility + copy('desktop') + copy('mobile', '<select></select>'), 'tablet', form(), null],
    ['no device documents', form() + form(), 'mobile', form(), { missing: {}, extra: { 'input[type=text]': 1, 'input[type=email]': 1, textarea: 1 } }],
    ['shown copy has a select the reference lacks', visibility + copy('desktop') + copy('mobile', '<select></select>'), 'mobile', form(), { missing: {}, extra: { select: 1 } }],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-device-drift-'));
    const write = (file, body) => { fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true }); fs.writeFileSync(path.join(root, file), body); };
    write('website/contact/index.html', exported);
    write('reference/contact.html', reference);
    write('fidelity-reference.json', JSON.stringify({ entries: [{ route: '/contact/', viewport: 390, profile, document: { path: 'reference/contact.html' } }] }));
    write('capture-receipt.json', JSON.stringify({ routes: [{ path: 'website/contact/index.html' }] }));
    assert.deepEqual(referenceDrift(root, 'https://spa.example/'), drift ? [{ route: '/contact/', width: 390, subject: 'form_controls', evidence: { reference: 'reference/contact.html', ...drift } }] : [], name);
  }
});
