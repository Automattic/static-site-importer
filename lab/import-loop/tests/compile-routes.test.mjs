import assert from 'node:assert/strict';
import test, { after } from 'node:test';
import { spawn, spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { leaveOutMedia } from '../performance-replay.mjs';
import { cookGateEffects } from '../triage-gate.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '../../..');
const repos = JSON.parse(fs.readFileSync(path.join(here, '../repos.json'), 'utf8'));
const command = path.join(here, '../gates/compile-routes.sh');
const vendored = path.join(repo, 'vendor/automattic/blocks-engine-php-transformer');
const sha = (value) => createHash('sha256').update(value).digest('hex');
const pageFile = (page) => `${sha(page)}.json`;
const files = (dir) => fs.readdirSync(dir, { recursive: true, withFileTypes: true }).filter((entry) => entry.isFile())
  .map((entry) => path.join(entry.parentPath, entry.name)).sort().map((file) => [path.relative(dir, file), sha(fs.readFileSync(file))]);

const root = fs.mkdtempSync(path.join(os.tmpdir(), 'compile-routes-'));
after(() => fs.rmSync(root, { recursive: true, force: true }));
const must = (...argv) => {
  const result = spawnSync(...argv);
  assert.equal(result.status, 0, `${result.stdout}${result.stderr}${result.error ?? ''}`);
};

// One import by the repository's own service, and its release layout as a zip.
const site = path.join(root, 'site');
const content = path.join(site, 'wp-content');
fs.mkdirSync(content, { recursive: true });
must('php', [path.join(here, 'fixtures/retained-run.php'), content], { encoding: 'utf8' });
const imports = path.join(content, 'static-site-importer/direct-artifact-imports');
const retained = path.join(imports, fs.readdirSync(imports).find((name) => name.startsWith('.ssi-artifact-run-direct-')));
fs.mkdirSync(path.join(root, 'release'));
fs.symlinkSync(repo, path.join(root, 'release/static-site-importer'));
const zip = path.join(root, 'ssi.zip');
must('zip', ['-q', '-1', '-r', zip, 'static-site-importer/vendor', '-x', '*/wordpress-core/*', '*/.wordpress-core*'], { cwd: path.join(root, 'release'), encoding: 'utf8', maxBuffer: 2 ** 26 });

// The released package leaves out tools/benchmarks: a minimal driver with the
// adapter points preparedBenchmark needs, around the real compile call.
const driver = `<?php
$transformerRoot = '';
$profiler = null;
$started = hrtime(true);
$receipts = $compiler->compilePreparedPages($shared, array_values($pages));
echo json_encode(array('pages' => count($receipts), 'compile_ms' => (hrtime(true) - $started) / 1e6));
`;

function engine(name, file, from, to) {
  const dir = path.join(root, name);
  fs.cpSync(vendored, dir, { recursive: true });
  fs.mkdirSync(path.join(dir, 'tools/benchmarks'), { recursive: true });
  fs.writeFileSync(path.join(dir, 'tools/benchmarks/compile-page-steps.php'), driver);
  if (file) {
    const target = path.join(dir, 'src', file);
    const source = fs.readFileSync(target, 'utf8');
    assert.ok(source.includes(from), `${file} no longer contains the edited line`);
    fs.writeFileSync(target, source.replace(from, to));
  }
  return dir;
}
const engines = {
  same: engine('same'),
  // Only the about page has a separator.
  separator: engine('separator', 'HtmlToBlocks/Elements/TextLeafElementConverter.php', "'core/separator',\n            $this->presentationResolver->presentationAttributes($element,", "'core/separator',\n            array('className' => 'changed-separator') + $this->presentationResolver->presentationAttributes($element,"),
  shared: engine('shared', 'ArtifactCompiler/StagedTransport.php', "'component_facts' => ComponentDetection::collectFacts($planArtifact['files']),", "'component_facts' => array(),"),
};

const environment = (scratch) => ({ ...process.env, SSI_ZIP: zip, TMPDIR: scratch });
function compile(t, { flags = [], run = retained, transformer = engines.same, routes, out }) {
  const dir = fs.mkdtempSync(path.join(root, 'case-'));
  const scratch = path.join(dir, 'tmp');
  fs.mkdirSync(scratch);
  const before = files(run);
  out ??= path.join(dir, 'out');
  const result = spawnSync('bash', [command, ...flags, run, transformer, out, ...routes], { encoding: 'utf8', env: environment(scratch) });
  assert.deepEqual(files(run), before, 'the retained run is unchanged');
  assert.deepEqual(fs.readdirSync(scratch), [], 'no scratch files are left');
  const [first, ...rest] = result.stdout.split('\n');
  return { ...result, out, first, summary: rest.length > 1 ? JSON.parse(rest.join('\n')) : null };
}
const changes = ({ summary }) => Object.fromEntries(summary.routes.map(({ page, changed, error }) => [page, error ?? changed]));

test('each named route is compared with the output the import kept', async (t) => {
  for (const [name, options, first, expected] of [
    ['an unchanged transformer', { routes: ['/', '/about/', '/contact.html'] }, /reused/, { 'website/index.html': [], 'website/about.html': [], 'website/contact.html': [] }],
    ['a change only one page shows', { transformer: engines.separator, routes: ['/', 'website/about.html'] }, /reused/, { 'website/index.html': [], 'website/about.html': ['blocks.html', 'diagnostics.json', 'facts.json'] }],
    ['one route named twice', { routes: ['/about', '/about.html'] }, /reused/, { 'website/about.html': [] }],
    ['preparation redone, same plan', { flags: ['--prepare'], routes: ['/'] }, /prepared again, identical/, { 'website/index.html': [] }],
    ['a shared change with the plan reused', { transformer: engines.shared, routes: ['/'] }, /reused.*does not show/, { 'website/index.html': [] }],
    ['a shared change with preparation redone', { flags: ['--prepare'], transformer: engines.shared, routes: ['/'] }, /prepared again, changed/, null],
  ]) await t.test(name, () => {
    const result = compile(t, options);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.first, first);
    assert.match(result.summary.not_covered, /composition/);
    if (expected) assert.deepEqual(changes(result), expected);
    for (const { page, diff } of result.summary.routes) {
      for (const side of ['trunk', 'candidate']) for (const file of ['blocks.html', 'diagnostics.json', 'facts.json']) assert.ok(fs.existsSync(path.join(result.out, page, side, file)));
      assert.equal(/^\+.*changed-separator/m.test(fs.readFileSync(diff, 'utf8')), Boolean(expected?.[page].length));
    }
    assert.ok(fs.readdirSync(path.join(result.out, result.summary.routes[0].page, 'trunk/styles'), { recursive: true }).some((file) => file.endsWith('.css')));
  });
});

test('a route without a result fails by name and does not hide the others', async (t) => {
  const about = 'website/about.html';
  for (const [name, damage, file] of [
    ['missing page plan', (run) => fs.rmSync(path.join(run, 'page-plans', pageFile(about))), `page-plans/${pageFile(about)}`],
    ['corrupt receipt', (run) => fs.appendFileSync(path.join(run, 'receipts', pageFile(about)), ' '), `receipts/${pageFile(about)}`],
  ]) await t.test(name, () => {
    const run = fs.mkdtempSync(path.join(root, 'damaged-'));
    fs.cpSync(retained, run, { recursive: true });
    damage(run);
    const result = compile(t, { run, routes: ['/', '/about.html'] });
    assert.equal(result.status, 1);
    assert.deepEqual(changes(result), { 'website/index.html': [], [about]: `Missing or corrupt replay checkpoint: ${file}` });
  });
  await t.test('a route the run does not have', () => {
    const result = compile(t, { routes: ['/', '/nope/'] });
    assert.equal(result.status, 2);
    assert.match(result.stderr, /no page for: \/nope\//);
  });
  await t.test('output inside the retained run', () => {
    const result = compile(t, { routes: ['/'], out: path.join(retained, 'out') });
    assert.equal(result.status, 2);
    assert.match(result.stderr, /inside the retained run/);
  });
});

test('a stopped command leaves no compile process and no scratch files', async () => {
  const scratch = fs.mkdtempSync(path.join(root, 'stopped-'));
  const slow = engine('slow', 'HtmlToBlocks/Elements/TextLeafElementConverter.php', "'core/separator',", "(static function () { file_put_contents(getenv('TMPDIR') . '/pid', getmypid()); sleep(120); return 'core/separator'; })(),");
  const child = spawn('bash', [command, retained, slow, path.join(root, 'stopped-out'), '/about/'], { env: environment(scratch), stdio: 'ignore' });
  const closed = new Promise((resolve) => child.on('close', resolve));
  const pidFile = path.join(scratch, 'pid');
  for (let i = 0; i < 300 && !(fs.existsSync(pidFile) && fs.readFileSync(pidFile, 'utf8')); i++) await new Promise((resolve) => setTimeout(resolve, 100));
  const pid = Number(fs.readFileSync(pidFile, 'utf8'));
  child.kill('SIGTERM');
  assert.equal(await closed, 143);
  assert.throws(() => process.kill(pid, 0), { code: 'ESRCH' });
  assert.deepEqual(fs.readdirSync(scratch), ['pid']);
});

test('a Blocks Engine Cook gets the retained import and the command for its routes', async (t) => {
  const work = path.join(root, 'work');
  const tools = path.join(work, 'gate-tools');
  const base = path.join(work, 'findings.json');
  const capture = path.join(work, 'capture');
  fs.mkdirSync(capture, { recursive: true });
  fs.writeFileSync(base, JSON.stringify({ findings: [] }));
  const effects = (from, evidenceLimit) => {
    const { stageTools, acceptanceGate } = cookGateEffects({
      here: path.join(here, '..'), args: { work, findings: base }, bases: { 'blocks-engine': 'a'.repeat(40), 'static-site-importer': 'a'.repeat(40) },
      reimport: { capture, ssi_zip: zip }, result: { url: 'http://localhost', site: from }, studioInstall: capture, trunkTransformer: engines.same, evidenceLimit,
    });
    if (!fs.existsSync(tools)) stageTools();
    return acceptanceGate;
  };
  const item = (name) => ({ signature: 'abc', repo: name, check: 'layout', cells: [{ source_route: '/about.html', route: '/about/', width: 1440 }] });
  const gate = effects(site)(item('blocks-engine'), repos['blocks-engine']);
  const replayOf = ({ provider_evidence }) => provider_evidence.map(JSON.parse).find(({ id }) => id === 'retained-replay');
  const extract = (from, name) => {
    const dir = path.join(root, name);
    fs.mkdirSync(dir);
    must('tar', ['-xzf', replayOf(from).source, '-C', dir], { encoding: 'utf8' });
    return dir;
  };
  const extracted = extract(gate, 'extracted');
  const size = fs.statSync(replayOf(gate).source).size;
  const worktree = path.join(root, 'worktree');
  fs.mkdirSync(worktree);
  fs.renameSync(engines.separator, path.join(worktree, 'php-transformer'));
  const scratch = path.join(root, 'cook-tmp');
  fs.mkdirSync(scratch);
  const run = spawnSync('bash', ['-c', gate.compile_routes], { cwd: worktree, encoding: 'utf8', env: { ...process.env, TMPDIR: scratch, IMPORT_LOOP_TOOLS: tools, IMPORT_LOOP_SSI_ZIP: zip, IMPORT_LOOP_REPLAY: extracted } });
  assert.equal(run.status, 0, run.stderr);
  assert.match(run.stdout, /"page": "website\/about\.html"[^}]*"changed": \[\s*"blocks\.html"/);
  const payload = (name) => `payloads/${sha(`request-bundle-file:website%2F${name}`)}.bin`;
  const about = 'website/about.html';
  for (const [name, limit, missing] of [
    ['just over the limit', size - 1000, ['tour.mp4']],
    ['the largest is not enough', size - 350_000, ['tour.mp4', 'photo.jpg']],
  ]) await t.test(`large media is left out of the evidence: ${name}`, () => {
    const over = effects(site, limit)(item('blocks-engine'), repos['blocks-engine']);
    assert.equal(over.compile_routes, gate.compile_routes);
    assert.ok(fs.statSync(replayOf(over).source).size <= limit);
    const run = path.join(extract(over, `over-${missing.length}`), 'run');
    const kept = files(path.join(extracted, 'run')).filter(([file]) => !missing.some((media) => file === payload(media)));
    assert.deepEqual(files(run).filter(([file]) => file !== 'payloads/left-out.json'), kept);
    for (const flags of [[], ['--prepare']]) {
      const result = compile(t, { flags, run, routes: ['/', '/about/'] });
      assert.equal(result.status, 0, result.stderr);
      assert.deepEqual(changes(result), { 'website/index.html': [], [about]: [] });
    }
    // A payload the evidence should hold is still reported as missing.
    fs.rmSync(path.join(run, payload('styles.css')));
    const broken = compile(t, { run, routes: ['/about/'] });
    assert.deepEqual(changes(broken), { [about]: `Missing or corrupt retained payload: ${payload('styles.css')}` });
  });
  await t.test('a compile that reads a left-out payload says why it is not there', () => {
    const run = path.join(root, 'asks');
    fs.cpSync(path.join(extracted, 'run'), run, { recursive: true });
    assert.equal(leaveOutMedia(run, Infinity), 3);
    const message = `Retained payload left out of the evidence because of its size: ${payload('small.png')} (website/small.png)`;
    const result = compile(t, { flags: ['--prepare'], run, routes: ['/about/'] });
    assert.notEqual(result.status, 0);
    assert.ok(result.stderr.includes(message), result.stderr);
  });
  await t.test('an import too large without its media gives no command', () => {
    const over = effects(site, 1000)(item('blocks-engine'), repos['blocks-engine']);
    assert.equal(over.compile_routes, undefined);
    assert.equal(replayOf(over), undefined);
  });
  assert.equal(effects(site)(item('static-site-importer'), repos['static-site-importer']).compile_routes, undefined);
  assert.equal(effects(path.join(root, 'no-import'))(item('blocks-engine'), repos['blocks-engine']).compile_routes, undefined);
});
