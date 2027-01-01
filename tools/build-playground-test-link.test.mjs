import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { branchBlueprint, branchLink, loadSources, parseArguments as parseBranches } from './playground-branch-link.mjs';
import { parseArguments, playgroundLink, profileFiles, testLinkBlueprint } from './build-playground-test-link.mjs';

test('the blueprint installs the two built packages from one place, with their checksums', async () => {
  const template = await readFile(new URL('../docs/playground/blueprint.json', import.meta.url), 'utf8');
  const text = testLinkBlueprint(template, { baseUrl: 'https://files.example/pr-1', packageSha256: 'a'.repeat(64), demoSha256: 'b'.repeat(64) });
  const blueprint = JSON.parse(text);
  assert.deepEqual(blueprint.steps.flatMap((step) => step.data?.url ?? []), [
    'https://files.example/pr-1/static-site-importer.zip',
    'https://files.example/pr-1/static-site-importer-playground-demo.zip',
  ]);
  assert.equal(blueprint.steps.filter((step) => step.code?.includes('hash_equals')).length, 2);
  assert.equal(blueprint.steps.filter((step) => step.step === 'installPlugin').length, 2);
  assert.doesNotMatch(text, /\{\{|playground-to-wordpress-com/);
  assert.equal(blueprint.landingPage, '/import/?conversion=original_html');
});

test('a template value the build does not know stops it', () => {
  const template = JSON.stringify({ steps: [{ step: 'runPHP', code: '{{SOMETHING_NEW}}' }] });
  assert.throws(() => testLinkBlueprint(template, { baseUrl: 'https://files.example', packageSha256: 'a', demoSha256: 'b' }), /SOMETHING_NEW/);
});

test('the plugin package follows its declared profile and misses nothing', () => {
  const profile = { selectors: [{ type: 'file', path: 'plugin.php' }, { type: 'prefix', path: 'includes/' }], required_files: ['plugin.php', 'includes/a.php'] };
  assert.deepEqual(profileFiles(profile, ['includes/a.php', 'plugin.php', 'tests/a.php']), ['includes/a.php', 'plugin.php']);
  assert.throws(() => profileFiles(profile, ['plugin.php']), /includes\/a\.php/);
});

test('files are expected at the given address, or next to a local Playground', () => {
  assert.equal(parseArguments(['--base-url', 'https://files.example/pr-1/'], '/work/ssi').baseUrl, 'https://files.example/pr-1');
  const local = parseArguments(['--serve', '9150'], '/work/ssi');
  assert.equal(local.serve, 9150);
  assert.equal(local.baseUrl, 'http://127.0.0.1:9151');
  assert.equal(parseArguments(['--serve'], '/work/ssi').serve, 9100);
  assert.throws(() => parseArguments(['--serve', '--base-url', 'https://files.example'], '/work/ssi'), /one place/);
  assert.equal(playgroundLink('https://files.example/a b.json'), 'https://playground.wordpress.net/?php=8.5&blueprint-url=https%3A%2F%2Ffiles.example%2Fa%20b.json');
});

test('a branch link names its branches and needs no hosted file', async () => {
  const template = await readFile(new URL('../docs/playground/blueprint.json', import.meta.url), 'utf8');
  const options = parseBranches(['--importer-branch', 'feat/a', '--blocks-engine-branch', 'feat/b']);
  const blueprint = branchBlueprint(template, options, await loadSources());
  const trees = blueprint.steps.flatMap((step) => step.filesTree ?? []);
  assert.deepEqual(trees.filter((tree) => tree.url.endsWith('/static-site-importer')).map((tree) => [tree.ref, tree.path]), [['feat/a', '/'], ['feat/a', 'demos/playground-importer']]);
  assert.deepEqual(trees.filter((tree) => tree.url.endsWith('/blocks-engine')).map((tree) => [tree.ref, tree.path]), [
    ['feat/b', 'php-transformer'],
    ['feat/b', 'fixtures/generated-sites/chatgpt-08'],
    ['feat/b', 'fixtures/generated-sites/claude-26'],
    ['feat/b', 'fixtures/generated-sites/chatgpt-10'],
  ]);
  assert.doesNotMatch(JSON.stringify(blueprint), /\{\{|"resource":"url"/);
  assert.match(blueprint.steps.at(-1).code, /static-site-importer\/importer/, 'The importer page comes last');
  assert.deepEqual(JSON.parse(Buffer.from(branchLink(blueprint).split('#')[1], 'base64')), blueprint);
  assert.throws(() => parseBranches(['--importer-branch']), /requires a value/);
});

test('a local Playground is not given to other computers', () => {
  const preload = createRequire(import.meta.url).resolve('./listen-on-this-computer.cjs');
  const script = `const http = require('node:http');
    const listen = (...args) => new Promise((done) => { const server = http.createServer(); server.once('listening', () => { done(server.address().address); server.close(); }); server.listen(...args); });
    (async () => console.log(JSON.stringify([await listen(0), await listen(0, () => {}), await listen(0, undefined, () => {}), await listen({ port: 0 })])))();`;
  const output = execFileSync(process.execPath, ['--require', preload, '-e', script], { encoding: 'utf8' });
  assert.deepEqual(JSON.parse(output), Array(4).fill('127.0.0.1'));
});
