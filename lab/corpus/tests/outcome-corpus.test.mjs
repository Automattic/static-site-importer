import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { outcomeMatrix, outcomeMatrixMarkdown } from '../outcome-matrix.mjs';
import { validateCorpus, runOutcomeCorpus } from '../run-outcome-corpus.mjs';
import { deriveOutcomeBindings } from '../outcome-capture-bindings.mjs';
import { unavailableOutcomes, runOutcomeChecks } from '../../../lib/outcome-checks.mjs';
import { build } from 'esbuild';
import { chromium } from 'playwright';
import { validateOutcomeDocuments } from '../../../lib/outcome-editor-validation.mjs';
import http from 'node:http';
import { installedIdentities, stageImportSource } from '../default-outcome-toolchain.mjs';
import { execFileSync } from 'node:child_process';

test('capture contracts bind real outcome probes without producer knowledge', async () => {
  const root = path.resolve('tests/fixtures/outcome-capture');
  const html = fs.readFileSync(path.join(root, 'website/index.html'), 'utf8');
  let served = html;
  const server = http.createServer((request, response) => {
    if (request.url === '/old') { response.writeHead(301, { location: '/' }); response.end(); }
    else { response.setHeader('Content-Type', 'text/html'); response.end(served); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await chromium.launch();
  try {
    const origin = `http://127.0.0.1:${server.address().port}`;
    const fixture = { source: root, directory: path.join(root, 'website') };
    const args = { fixture, documents: { '/': { html, sourceUrl: origin } }, candidateOrigin: origin, sourceOrigin: origin, browser };
    const config = await deriveOutcomeBindings(args);
    assert.deepEqual(config.aliases, [{ path: '/old', destination: '/' }]);
    assert.deepEqual(config.telemetryMarkers, ['analytics.example', 'script.tracker']);
    assert.equal(config.documents['/'].sourceContent, 'main');
    assert.deepEqual(config.widths, [390]);
    assert.equal(config.capture.pages[0].forms.length, 1);
    assert.equal(config.controls['/:control:0'].trigger, '#toggle');
    const types = ['post', 'page', 'wp_template', 'wp_template_part', 'wp_navigation'];
    config.collectInventory = () => ({ schema: 'static-site-importer/outcome-inventory/v1', types, documents: [{ id: 1, type: 'page', content: '', parse: { parser: 'parse_blocks', valid: true } }] });
    config.colourSchemes = ['light'];
    const page = await browser.newPage();
    const report = await runOutcomeChecks({ browser, page, candidateOrigin: origin, routes: ['/'], widths: config.widths, config });
    for (const name of ['head_singletons', 'link_graph', 'full_document', 'control_inventory']) assert.ok(['pass', 'fail'].includes(report.checks[name].status), name);
    assert.equal(report.checks.forms.status, 'fail');
    assert.equal(report.checks.forms.evidence[0].reason, 'recipient_provider_or_owner_handoff_required');
    // Explicit owner delivery evidence enables the form probe; a broken handler
    // is a measured failure, never an inferred pass.
    const overridden = await deriveOutcomeBindings({ ...args, bindings: { forms: { '/:form:0': { selector: '#contact', ownerHandoff: 'Owner must configure delivery', successSelector: '#sent' } }, telemetryMarkers: [] } });
    assert.deepEqual(overridden.telemetryMarkers, []);
    const { interactiveOutcomes } = await import('../../../lib/interactive-outcomes.mjs');
    const checked = await interactiveOutcomes({ browser, candidateOrigin: origin, routes: ['/'], widths: [390], config: overridden });
    assert.equal(checked.forms.status, 'fail');
    const unbound = structuredClone(overridden);
    unbound.controls['/:control:0'] = { unsupportedReason: 'identity_not_preserved' };
    const missing = await interactiveOutcomes({ browser, candidateOrigin: origin, routes: ['/'], widths: [390], config: unbound });
    assert.equal(missing.control_inventory.status, 'unsupported');
    const temporary = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-binding-evidence-'));
    try {
      fs.cpSync(root, temporary, { recursive: true });
      const copy = { source: path.join(temporary, 'website'), source_kind: 'website_directory', directory: path.join(temporary, 'website') };
      const cleanupFile = path.join(temporary, 'cleanup.json');
      const cleanup = JSON.parse(fs.readFileSync(cleanupFile, 'utf8'));
      cleanup.pages[0].reports[0].records = [];
      fs.writeFileSync(cleanupFile, JSON.stringify(cleanup));
      const none = await deriveOutcomeBindings({ ...args, fixture: copy });
      assert.deepEqual(none.telemetryMarkers, []);
      // A site captured below a path prefix is served from the WordPress root,
      // so its duplicate addresses redirect to the imported route.
      const receiptFile = path.join(temporary, 'capture-receipt.json');
      const receipt = JSON.parse(fs.readFileSync(receiptFile, 'utf8'));
      receipt.duplicateRoutes = [{ url: 'https://source.example/site/', canonicalUrl: 'https://source.example/site', path: 'website/index.html' }];
      fs.writeFileSync(receiptFile, JSON.stringify(receipt));
      const prefixed = await deriveOutcomeBindings({ ...args, fixture: copy, documents: { '/': { html, sourceUrl: origin, originalUrl: 'https://source.example/site' } } });
      assert.deepEqual(prefixed.aliases.find(alias => alias.path === '/site/'), { path: '/site/', destination: '/' });
      cleanup.pages[0].reports[0].truncated = true;
      fs.writeFileSync(cleanupFile, JSON.stringify(cleanup));
      // A device document wrapper scopes the whole document, so it never bounds content.
      fs.writeFileSync(receiptFile, JSON.stringify({ ...receipt, document_scope_classes: ['device-document'] }));
      served = html.replace('<main>', '<div class="device-document">').replace('</main>', '</div>');
      const incomplete = await deriveOutcomeBindings({ ...args, fixture: copy, documents: { '/': { html: served } } });
      served = html;
      assert.equal(incomplete.telemetryMarkers, undefined);
      assert.equal(incomplete.documents['/'].sourceContent, undefined);
      // A site scoped to a path on a shared host owns only that path there.
      const scopedReceipt = JSON.parse(fs.readFileSync(path.join(temporary, 'capture-receipt.json'), 'utf8'));
      scopedReceipt.source.routeScope = { origin: 'https://source.example', pathPrefixes: ['/site/'] };
      fs.writeFileSync(path.join(temporary, 'capture-receipt.json'), JSON.stringify(scopedReceipt));
      assert.deepEqual((await deriveOutcomeBindings({ ...args, fixture: copy })).sourceHosts, ['source.example/site']);
      fs.rmSync(path.join(temporary, 'capture-receipt.json'));
      const absent = await deriveOutcomeBindings({ ...args, fixture: copy });
      assert.equal(absent.capture, undefined);
      assert.equal(absent.telemetryMarkers, undefined);
    } finally { fs.rmSync(temporary, { recursive: true, force: true }); }
    await page.close();
  } finally { await browser.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
});

test('import receipt form rows bind provider delivery facts and the provider success surface', async () => {
  const root = path.resolve('tests/fixtures/outcome-capture');
  const source = fs.readFileSync(path.join(root, 'website/index.html'), 'utf8');
  // The provider form owns its own element, so the source id survives on a
  // node inside it; it submits to its own local endpoint and reveals its own
  // confirmation beside the form.
  const candidate = '<!doctype html><html><body><main><div class="provider-form"><div class="sent" hidden>Thanks</div><form action="/" method="post"><div id="contact"><input name="email" type="email" required></div><button type="submit">Send</button></form></div></main><script>document.querySelector("form").addEventListener("submit", async event => { event.preventDefault(); const body = new FormData(event.target); if ((await fetch("/provider-endpoint", { method: "POST", body })).ok) document.querySelector(".sent").hidden = false; });</script></body></html>';
  const server = http.createServer((request, response) => {
    if (request.method === 'POST') { let body = ''; request.on('data', chunk => { body += chunk; }); request.on('end', () => { response.writeHead(body.includes('outcome@example.com') ? 200 : 400); response.end(); }); return; }
    response.setHeader('Content-Type', 'text/html'); response.end(candidate);
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await chromium.launch();
  try {
    const origin = `http://127.0.0.1:${server.address().port}`;
    const formReceipts = [{ selector: 'main > form', source_path: 'index.html', provider: 'provider', recipient: { status: 'handoff', reason_code: 'no_recovered_recipient' }, handoff_items: [{ kind: 'recipient', message: 'The owner sets a recipient.' }], success_selector: '.sent' }];
    const config = await deriveOutcomeBindings({ fixture: { source: root, directory: path.join(root, 'website') }, documents: { '/': { html: source, sourceUrl: origin, sourcePath: 'index.html' } }, candidateOrigin: origin, sourceOrigin: origin, browser, formReceipts });
    assert.deepEqual(config.forms['/:form:0'], { selector: '#contact', provider: 'provider', ownerHandoff: 'The owner sets a recipient.', successSelector: '.sent' });
    const { interactiveOutcomes } = await import('../../../lib/interactive-outcomes.mjs');
    const checked = await interactiveOutcomes({ browser, candidateOrigin: origin, routes: ['/'], widths: [390], config });
    assert.deepEqual(checked.forms.evidence.filter(row => row.width).map(row => [row.status, row.handler]), [['pass', `${origin}/provider-endpoint`]]);
  } finally { await browser.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
});

test('saved documents use real client parser and save-contract validation for every owner type', async () => {
  const bundle = await build({ stdin: { contents: `import * as blocks from '@wordpress/blocks'; import {createElement} from '@wordpress/element'; window.wp={blocks}; blocks.registerBlockType('synthetic/text', {title:'Text', category:'text', attributes:{text:{type:'string',source:'text',selector:'p'}}, save:({attributes})=>createElement('p',null,attributes.text)});`, resolveDir: process.cwd() }, bundle: true, write: false, format: 'iife', define: { 'process.env.NODE_ENV': '"production"' } });
  const server = http.createServer((request, response) => {
    if (request.url === '/editor.js') { response.setHeader('Content-Type', 'text/javascript'); response.end(bundle.outputFiles[0].text); }
    else { response.setHeader('Content-Type', 'text/html'); response.end('<!doctype html><script src="/editor.js"></script>'); }
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const candidateOrigin = `http://127.0.0.1:${server.address().port}`;
    const documents = ['post', 'page', 'wp_template', 'wp_template_part', 'wp_navigation'].map((type, id) => ({ type, id, content: '<!-- wp:synthetic/text --><p>Hello</p><!-- /wp:synthetic/text -->' }));
    const baseline = await validateOutcomeDocuments({ page, candidateOrigin, documents });
    assert.equal(baseline.length, documents.length);
    assert.ok(baseline.every(row => row.validation.total_blocks === 1 && row.validation.invalid_blocks === 0));
    documents[4].content = '<!-- wp:synthetic/text --><h2>Hello</h2><!-- /wp:synthetic/text -->';
    const changed = await validateOutcomeDocuments({ page, candidateOrigin, documents });
    assert.deepEqual(changed.filter(row => row.validation.invalid_blocks > 0).map(row => row.type), ['wp_navigation']);
    assert.ok(changed[4].diagnostics.length > 0);
  } finally { await browser.close(); server.closeAllConnections(); await new Promise(resolve => server.close(resolve)); }
});

test('installed artifact identities reject missing provenance, version drift and invalid commits', () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-identities-'));
  const root = path.join(directory, 'checkout');
  const producer = path.join(directory, 'package');
  const put = (file, value) => { fs.mkdirSync(path.dirname(file), { recursive: true }); fs.writeFileSync(file, typeof value === 'string' ? value : JSON.stringify(value)); };
  try {
    put(path.join(producer, 'package.json'), { name: 'synthetic-capture', version: '1.0.0' });
    assert.throws(() => installedIdentities(root, producer), /predates installed-artifact provenance/);
    const provenance = { name: 'synthetic-capture', version: '1.0.0', commit: 'a'.repeat(40) };
    put(path.join(producer, 'provenance.json'), { ...provenance, version: '2.0.0' });
    assert.throws(() => installedIdentities(root, producer), /identity does not match/);
    put(path.join(producer, 'provenance.json'), { ...provenance, commit: 'a'.repeat(41) });
    assert.throws(() => installedIdentities(root, producer), /invalid commit/);
    put(path.join(producer, 'provenance.json'), provenance);
    put(path.join(root, 'composer.json'), { require: { 'automattic/blocks-engine-php-transformer': 'v1.0.0' } });
    put(path.join(root, 'static-site-importer.php'), '<?php // Version: 1.0.0\n');
    put(path.join(root, 'vendor/automattic/blocks-engine-php-transformer/VERSION'), '1.0.0\n');
    put(path.join(root, 'vendor/composer/installed.json'), { packages: [{ name: 'automattic/blocks-engine-php-transformer', version: 'v1.0.0' }] });
    execFileSync('git', ['init', '-q', root]);
    execFileSync('git', ['-C', root, 'add', '.']);
    execFileSync('git', ['-C', root, '-c', 'user.name=Synthetic', '-c', 'user.email=synthetic@example.test', 'commit', '-qm', 'Synthetic identity']);
    const identities = installedIdentities(root, producer);
    assert.equal(identities.ssi.dirty, false);
    assert.deepEqual(identities.capture, provenance);
    assert.equal(identities.blocks_engine.commit, 'unverified');
    assert.deepEqual(identities.blocks_engine.artifact_identity, { VERSION: '1.0.0' });
    put(path.join(root, 'dirty.txt'), 'change');
    assert.equal(installedIdentities(root, producer).ssi.dirty, true);
    put(path.join(root, 'vendor/automattic/blocks-engine-php-transformer/VERSION'), '2.0.0');
    assert.throws(() => installedIdentities(root, producer), /differs from SSI dependency pin/);
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('default public CLI rejects an offline pre-provenance pack without a toolchain module', () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-default-cli-'));
  try {
    fs.mkdirSync(path.join(directory, 'package'));
    fs.writeFileSync(path.join(directory, 'package/package.json'), JSON.stringify({ name: 'synthetic-capture', version: '1.0.0' }));
    const archive = path.join(directory, 'capture.tgz');
    execFileSync('tar', ['-czf', archive, '-C', directory, 'package']);
    const manifest = path.join(directory, 'manifest.json');
    fs.writeFileSync(manifest, JSON.stringify({ schema: 'static-site-importer/outcome-corpus/v1', sites: [{ id: 'one', artifact_directory: 'missing' }] }));
    const env = { ...process.env };
    delete env.SSI_OUTCOME_TOOLCHAIN;
    assert.throws(() => execFileSync(process.execPath, ['lab/corpus/run-outcome-corpus.mjs', '--manifest', manifest, '--output', path.join(directory, 'run'), '--producer-tarball', archive], { env, encoding: 'utf8', stdio: 'pipe' }), error => {
      assert.equal(error.status, 1);
      assert.match(error.stderr, /predates installed-artifact provenance/);
      assert.doesNotMatch(error.stderr, /Declare.*SSI_OUTCOME_TOOLCHAIN/);
      return true;
    });
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('private corpus IDs and source selection are unambiguous', () => {
  const manifest = JSON.parse(fs.readFileSync(new URL('../../../docs/contracts/outcome-corpus-v1.schema.json', import.meta.url), 'utf8'));
  assert.equal(manifest.properties.schema.const, 'static-site-importer/outcome-corpus/v1');
  const corpus = { schema: manifest.properties.schema.const, sites: [{ id: 'one', artifact_directory: 'capture' }, { id: 'two', source_url: 'https://source.example/' }] };
  assert.equal(validateCorpus(corpus), corpus);
  assert.throws(() => validateCorpus({ ...corpus, sites: [corpus.sites[0], corpus.sites[0]] }), /duplicate/);
  assert.throws(() => validateCorpus({ ...corpus, sites: [{ ...corpus.sites[0], source_url: 'https://source.example/' }] }), /choose/);
});

test('matrix never promotes unavailable and compares single-cell regressions', () => {
  const report = unavailableOutcomes('', ['/'], 'synthetic');
  for (const check of Object.values(report.checks)) check.status = 'pass';
  const imports = ['one', 'two'].map(id => ({ id, report: structuredClone(report), evidence: `${id}/report.json` }));
  const baseline = outcomeMatrix(imports);
  assert.equal(baseline.status, 'passed');
  imports[0].report.checks.link_graph.status = 'fail';
  const changed = outcomeMatrix(imports, baseline);
  assert.equal(changed.status, 'failed');
  assert.equal(changed.changes.length, 1);
  assert.equal(changed.changes[0].check, 'link_graph');
  assert.equal(changed.changes[0].site, 'one');
  assert.match(outcomeMatrixMarkdown(changed), /fail \[evidence\]\(one\/report.json#\/checks\/link_graph\)/);
  delete imports[1].report.checks.forms;
  const missing = outcomeMatrix(imports);
  assert.equal(missing.cells.forms.two.status, 'unavailable');
  assert.equal(missing.cells.forms.two.reason, 'outcome_evidence_missing');
});

test('corpus runner retains unavailable evidence when capture intake cannot run', async () => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-'));
  try {
    const manifest = path.join(directory, 'manifest.json');
    fs.writeFileSync(manifest, JSON.stringify({ schema: 'static-site-importer/outcome-corpus/v1', sites: [{ id: 'one', artifact_directory: 'missing-artifact' }, { id: 'two', artifact_directory: 'also-missing' }] }));
    const identity = { version: '1.0.0', commit: 'a'.repeat(40) };
    const matrix = await runOutcomeCorpus({ manifest, output: path.join(directory, 'run'), toolchain: { identities: { capture: identity, ssi: identity, blocks_engine: identity } } });
    assert.equal(matrix.status, 'failed');
    assert.deepEqual(matrix.sites, ['one', 'two']);
    assert.equal(matrix.cells.link_graph.one.status, 'unavailable');
    const report = JSON.parse(fs.readFileSync(path.join(directory, 'run/one/report.json'), 'utf8'));
    assert.deepEqual(report.versions.capture, identity);
    assert.ok(report.failure);
    assert.ok(fs.existsSync(path.join(directory, 'run/matrix.md')));
  } finally { fs.rmSync(directory, { recursive: true, force: true }); }
});

test('the retained source server serves pages with their shared parts expanded', async () => {
  const site = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-source-'));
  fs.mkdirSync(path.join(site, 'parts'));
  fs.mkdirSync(path.join(site, 'about'));
  fs.writeFileSync(path.join(site, 'parts/header.html'), '<header><a href="/about/">About</a></header>');
  fs.writeFileSync(path.join(site, 'about/index.html'), '<body><!--#include virtual="/parts/header.html" --><main>About</main></body>');
  const { spawn } = await import('node:child_process');
  const port = 20000 + Math.floor(Math.random() * 20000);
  const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', site, path.resolve('lab/corpus/source-include-router.php')], { stdio: 'ignore' });
  try {
    let body;
    for (let attempt = 0; attempt < 50 && body === undefined; attempt++) {
      try { body = await (await fetch(`http://127.0.0.1:${port}/about/`)).text(); } catch { await new Promise(resolve => setTimeout(resolve, 100)); }
    }
    assert.equal(body, '<body><header><a href="/about/">About</a></header><main>About</main></body>');
  } finally { server.kill(); fs.rmSync(site, { recursive: true, force: true }); }
});

test('imports a capture with its declared evidence reports, and a bare tree as a zip', () => {
  const work = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-stage-'));
  try {
    const capture = path.join(work, 'source');
    fs.mkdirSync(path.join(capture, 'site'), { recursive: true });
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ schema: 'blocks-engine-capture/capture-receipt/v1', websiteRoot: 'site', reports: ['capture-receipt.json', 'interaction-states.json', '../outside.json'] }));
    fs.writeFileSync(path.join(capture, 'interaction-states.json'), '{}');
    fs.writeFileSync(path.join(capture, 'site/index.html'), '<p>raw</p>');
    const fixtureDirectory = path.join(work, 'fixture');
    fs.mkdirSync(fixtureDirectory);
    fs.writeFileSync(path.join(fixtureDirectory, 'index.html'), '<p>fixture</p>');
    for (const [fixture, expected] of [
      [{ source: path.join(capture, 'site'), directory: fixtureDirectory }, { type: 'files', ref: 'request-bundle:import-capture' }],
      [{ source: fixtureDirectory, directory: fixtureDirectory }, { type: 'zip', ref: 'request-bundle:website.zip' }],
    ]) {
      const run = fs.mkdtempSync(path.join(work, 'run-'));
      assert.deepEqual(stageImportSource(fixture, run), expected);
      if (expected.type === 'files') {
        const staged = path.join(run, 'import-capture');
        assert.deepEqual(fs.readdirSync(staged).sort(), ['capture-receipt.json', 'interaction-states.json', 'site']);
        assert.equal(fs.readFileSync(path.join(staged, 'site/index.html'), 'utf8'), '<p>fixture</p>');
      } else assert.ok(fs.existsSync(path.join(run, 'website.zip')));
    }
  } finally { fs.rmSync(work, { recursive: true, force: true }); }
});
