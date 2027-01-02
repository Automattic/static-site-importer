import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFile, spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { promisify } from 'node:util';
import { privateGateEnv } from '../gate-env.mjs';
import { evaluate } from '../gates/tools.mjs';
import { installClient } from '../playwright.mjs';

const loop = path.resolve(import.meta.dirname, '..');
const pkg = 'https://github.com/Automattic/data-liberation-agent/releases/download/v1.0.0/data-liberation-1.0.0.tgz';
const receipt = { producer: { name: 'data-liberation', version: '1.0.0', package: pkg }, routes: [{ path: 'website/index.html' }] };
const parity = { scores: [390, 768, 1440].map(viewport => ({ route: '/', viewport, profile: 'desktop', state: 'baseline', pass: true })), pending: [] };

function fixture(t) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'corpus-client-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin);
  const write = (file, value) => {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, JSON.stringify(value));
  };
  const script = (name, text) => fs.writeFileSync(path.join(bin, name), `#!/bin/bash\nset -eu\n${text}\n`, { mode: 0o755 });
  const capture = dir => {
    write(path.join(dir, 'capture-receipt.json'), receipt);
    write(path.join(dir, 'fidelity-reference.json'), {});
  };
  const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOME: root, HOMEBOY_STEP_OUTPUT: path.join(root, 'step.json'), CALLS: path.join(root, 'calls'), IMPORT_LOOP_STUDIO: path.join(bin, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(root, 'studio-home') };
  delete env.IMPORT_LOOP_CLIENT_PACKAGE;
  delete env.FAIL_BROWSER;
  delete env.OBSERVING_CLIENT;
  delete env.npm_config_cache;
  delete env.NPM_CONFIG_CACHE;
  script('npx', 'echo unexpected-npx >> "$CALLS"; exit 99');
  // Exercise the real launcher and its package-local Playwright resolution;
  // stand in for the network install and browser/download with a tiny client.
  const cli = path.join(root, 'client.cjs');
  fs.writeFileSync(cli, `
const fs = require('node:fs'), path = require('node:path');
const [mode, capture] = process.argv.slice(2);
if (capture === '--help') {
  fs.appendFileSync(process.env.CALLS + '.help', 'help\\n');
  console.log('--candidate <url>' + (process.env.OBSERVING_CLIENT ? '\\n--source-observations <dir>  With --candidate, reuse source observations' : ''));
  process.exit(0);
}
fs.appendFileSync(process.env.CALLS + '.args', JSON.stringify(process.argv.slice(2)) + '\\n');
if (process.argv.includes('--source-observations')) console.error('[compare] source observations: 3 reused, 0 rendered, 0 stored');
fs.appendFileSync(process.env.CALLS, mode + ' ' + __filename + '\\n');
if (mode === 'reference') {
  fs.writeFileSync(path.join(capture, 'reference-stage.json'), '{"status":"complete"}');
  process.exit(0);
}
if (capture.split(path.sep).includes('bizcasual')) {
  fs.mkdirSync(process.env.npm_config_logs_dir, { recursive: true });
  fs.writeFileSync(path.join(process.env.npm_config_logs_dir, 'debug.log'), 'site npm diagnostic');
  console.error('full compare diagnostic');
  process.exit(2);
}
const report = path.join(capture, 'compare', 'materialization', 'report.json');
fs.mkdirSync(path.dirname(report), { recursive: true });
const parity = ${JSON.stringify(parity)};
if (process.env.FAIL_BROWSER) {
  parity.pending = [{ route: '/', viewport: 390, reason: "browserType.launch: Executable doesn't exist at /cache/chromium-headless-shell" }];
}
fs.writeFileSync(report, JSON.stringify(parity));
if (process.env.FAIL_BROWSER) process.exit(1);
`);
  env.CLIENT_FIXTURE = cli;
  // The client's API, which a compare of selected cells calls.
  fs.writeFileSync(`${cli}.bundle`, `import fs from 'node:fs';
export async function checkFidelity({ log, ...options }) {
  fs.appendFileSync(process.env.CALLS + '.args', JSON.stringify(options) + '\\n');
  if (options.sourceObservations) log('[compare] source observations: 1 reused, 0 rendered, 0 stored');
  return ${JSON.stringify(parity)};
}`);
  script('curl', `
while [[ "$1" != --output ]]; do shift; done
tar -czf "$2" -C '${root}' client.cjs`);
  script('npm', `
[[ "$1" == install && "$2" == --prefix && "\${@: -1}" == '${env.IMPORT_LOOP_STUDIO_HOME}/clients/'*.tgz ]]
printf 'install %s\\n' "$3" >> "$CALLS"
echo "$npm_config_cache" >> "$CALLS.cache"
modules="$3/node_modules"
mkdir -p "$modules/.bin" "$modules/playwright" "$modules/playwright-core" "$3/npm-logs"
cp "$CLIENT_FIXTURE" "$modules/.bin/data-liberation"
cp "$CLIENT_FIXTURE.bundle" "$modules/.bin/capture-engine.bundle.mjs"
echo '{}' > "$modules/playwright/package.json"
echo 'exports.chromium = { launch: async () => ({ close() {} }) };' > "$modules/playwright/index.js"
echo '{}' > "$modules/playwright-core/package.json"
touch "$modules/playwright-core/cli.js"
echo 'install npm diagnostic' > "$3/npm-logs/debug.log"`);
  env.STUDIO_CALLS = path.join(root, 'studio-calls');
  script('studio', `echo "$*" >> "$STUDIO_CALLS"
case "$*" in
  'site list --format json') echo '[]' ;;
  'wp '*eval-file*) echo '{}' ;;
esac`);
  const run = (entry, args) => spawnSync(process.execPath, [path.join(loop, entry), ...args], { env, encoding: 'utf8', timeout: 25_000 });
  return { root, env, write, capture, script, run, calls: () => fs.readFileSync(env.CALLS, 'utf8').trim().split('\n') };
}

test('corpus-pr shares one pinned install and reports retained diagnostics only for the failed replay', async t => {
  const { root, env, write, capture, script, calls } = fixture(t);
  env.OBSERVING_CLIENT = '1';
  const server = createServer((_req, res) => res.end('<html></html>'));
  server.listen(0, '127.0.0.1');
  t.after(() => server.close());
  await once(server, 'listening');
  const corpus = path.join(root, 'corpus'), runs = path.join(root, 'runs');
  const trunk = 'a'.repeat(40), head = 'b'.repeat(40), release = 'v1.0.0';
  const baseline = path.join(corpus, '.baselines', `${trunk.slice(0, 12)}-${release}`);
  const pr = { number: 1, headRefOid: head, url: 'https://github.com/Automattic/blocks-engine/pull/1', author: { login: 'fixture' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' }, files: [{ path: 'php-transformer/example.php' }] };
  for (const name of ['agency', 'bizcasual', 'bolt-lumen']) {
    capture(path.join(corpus, name, 'capture'));
    write(path.join(baseline, `${name}.json`), { client_package: pkg, metrics: { palette: {}, custom: {}, import: { instructions_per_page: 30, php: '8.4.0 sha256:a' } }, cells: parity.scores.map(score => ({ route: '/', width: score.viewport, verified: true, pass: true, scores: [score] })) });
  }
  write(path.join(baseline, '.recorded.json'), { unmeasured: [] });
  script('gh', `case "$*" in
    'api --hostname github.com user --jq .login') echo fixture ;;
    'pr list -R Automattic/blocks-engine '*) echo '${JSON.stringify([pr])}' ;;
    'pr list '*) echo '[]' ;;
    'api '*'/statuses?per_page=100') echo '[]' ;;
    'api repos/Automattic/blocks-engine/commits/${head}') echo '{"commit":{"committer":{"date":"2026-01-01T00:00:00Z"}}}' ;;
    *) exit 1 ;;
  esac`);
  script('git', `case "$*" in
    *'rev-parse --show-prefix HEAD') printf 'php-transformer/\\n${head}\\n' ;;
    *'rev-parse refs/import-loop/corpus/trunk'|*'rev-parse refs/import-loop/corpus/main'|*'rev-parse HEAD'|*'log --date-order '*) echo '${trunk}' ;;
    *' fetch '*|'clone '*) exit 0 ;;
    *) exit 1 ;;
  esac`);
  script('bash', `case "$1" in
    */merge-onto.sh) mkdir -p "$5/php-transformer" ;;
    */ssi-release.sh) touch "$2"; echo '${release}' ;;
    */reimport.sh)
      # The run must finish the install before any site starts importing.
      prefix=$(head -n 1 "$CALLS")
      [[ -f "\${prefix#install }/npm-logs/debug.log" ]]
      cat '${runs}/corpus-pr/.claims/'held-*.json > '${root}/claims.json'
      mkdir -p "$4/.studio-import"
      echo '{"schema":"static-site-importer/import-cli-receipt/v1","response":{"artifact_run":{"progress":{"page_count":1},"phase_timings":{"compile_pages_seconds":0.1},"page_compile_cpu_ms":{"home":20},"compose_cpu_ms":10}}}' > "$4/.studio-import/receipt.log"
      echo '{"instructions":30,"php":"8.4.0 sha256:a"}' > "$4/.studio-import/instructions.json"
      echo 'full import diagnostic' >&2; echo http://127.0.0.1:${server.address().port} ;;
    *) exec /bin/bash "$@" ;;
  esac`);
  const result = await promisify(execFile)(process.execPath, [path.join(loop, 'corpus-pr.mjs'), '--corpus', corpus, '--runs', runs, '--dry-run'], { env, timeout: 25_000 });
  const { kept_paths: keptPaths, replay_dir: replayDir, measured } = JSON.parse(fs.readFileSync(env.HOMEBOY_STEP_OUTPUT, 'utf8'));
  assert.equal(keptPaths.length, 1);
  const [kept] = keptPaths;
  assert.equal(measured[0].state, 'error');
  assert.ok(replayDir.startsWith(`${runs}${path.sep}`));
  assert.equal(path.dirname(kept), replayDir);
  // While it replayed, the run claimed every tree it used, so a pass scored
  // meanwhile could not expire one (retain.mjs); its claims end with it.
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(root, 'claims.json'), 'utf8')).paths.sort(), [`heads/blocks-engine-1-${head.slice(0, 8)}-own-on-${trunk.slice(0, 8)}`, path.basename(replayDir), `trunk-${trunk.slice(0, 12)}`]);
  assert.deepEqual(fs.readdirSync(path.join(runs, 'corpus-pr', '.claims')), []);
  const [install, ...compares] = calls();
  assert.match(install, /^install /);
  const prefix = install.slice('install '.length);
  assert.equal(path.dirname(prefix), kept);
  // The install's HOME is disposable, but its downloads are reused between runs.
  assert.equal(fs.readFileSync(`${env.CALLS}.cache`, 'utf8').trim(), path.join(root, '.npm'));
  assert.deepEqual(compares, Array(3).fill(`compare ${prefix}/node_modules/.bin/data-liberation`));
  // Every site shares the machine's source observations; the client is asked once.
  const compareArgs = fs.readFileSync(`${env.CALLS}.args`, 'utf8').trim().split('\n').map((line) => JSON.parse(line));
  assert.deepEqual(compareArgs.map((argv) => argv.slice(-2)), Array(3).fill(['--source-observations', path.join(env.IMPORT_LOOP_STUDIO_HOME, 'source-observations')]));
  assert.equal(fs.readFileSync(`${env.CALLS}.help`, 'utf8'), 'help\n');
  const failed = path.join(kept, 'bizcasual');
  assert.match(fs.readFileSync(path.join(failed, 'compare.log'), 'utf8'), /source observations: 3 reused/);
  assert.match(fs.readFileSync(path.join(failed, 'compare.log'), 'utf8'), /full compare diagnostic/);
  assert.match(fs.readFileSync(path.join(failed, 'reimport.log'), 'utf8'), /full import diagnostic/);
  assert.match(fs.readFileSync(path.join(failed, 'npm-logs', 'debug.log'), 'utf8'), /site npm diagnostic/);
  assert.match(fs.readFileSync(path.join(prefix, 'npm-logs', 'debug.log'), 'utf8'), /install npm diagnostic/);
  for (const passed of ['agency', 'bolt-lumen']) assert.equal(fs.existsSync(path.join(kept, passed)), false, result.stderr);
});

test('corpus replay refuses a baseline recorded from the raw upload', t => {
  const { root, write, capture, script, run } = fixture(t);
  const corpus = path.join(root, 'corpus'), id = 'site-0123456789ab', home = path.join(corpus, id);
  const transformer = path.join(root, 'engine');
  write(path.join(transformer, 'php-transformer.php'), '');
  write(path.join(transformer, 'VERSION'), '1');
  write(path.join(home, 'site.json'), { url: `https://${id}.upload.invalid/`, routes: ['/'], names: [] });
  capture(path.join(home, 'capture'));
  write(path.join(home, 'capture', '.loop-upload-input'), 'snapshot');
  write(path.join(home, 'expected.json'), { client_package: pkg, cells: [] });
  script('bash', `case "$1" in
    */ssi-release.sh) touch "$2"; echo v1.0.0 ;;
    */reimport.sh) echo unexpected-import >> "$CALLS"; exit 2 ;;
    *) exec /bin/bash "$@" ;;
  esac`);
  const replay = run('corpus.mjs', ['replay', '--corpus', corpus, '--blocks-engine', transformer]);
  assert.match(replay.stdout, /stale_baseline: .*record it again/);
  assert.doesNotMatch(fs.readFileSync(path.join(root, 'calls'), 'utf8'), /unexpected-import/);
});

test('fresh client corpus fails new and missing cells, not shared or flaky cells, and reuses its base', async t => {
  const { clientCorpus, clientStatus } = await import('../client-corpus.mjs');
  const { root, write } = fixture(t);
  const sites = path.join(root, 'sites');
  for (const site of ['devices', 'pages', 'responsive']) write(path.join(sites, site, 'index.html'), site);
  const calls = [];
  let mode = 'regression';
  const measure = async ({ side, site }) => {
    calls.push(`${side}:${site}`);
    const routes = site === 'pages' && !(side === 'head' && mode === 'lost') ? ['/', '/second/'] : ['/'];
    const score = (again = false) => routes.flatMap(route => [390, 768, 1440].flatMap(width => {
      if (width === 768 && mode === 'unmeasured' && site === 'devices' && side === 'head') return [];
      const pass = !(width === 390 && (site === 'responsive' || (site === 'devices' && side === 'head' && !(again || mode === 'fixed'))));
      return { route, width, verified: true, pass, scores: [{ state: 'baseline', profile: 'desktop', pass }] };
    }));
    return { routes, cells: score(), compare: async () => score(mode === 'flaky') };
  };
  const options = { sites, cache: root, out: root, baseCommit: 'base', release: 'v1', prepare: async side => side, measure };
  const first = await clientCorpus(options);
  assert.deepEqual(first.regressed, [{ site: 'devices', cells: ['/@390'] }]);
  assert.deepEqual(first.preexisting, [{ site: 'responsive', cells: ['/@390'] }]);
  assert.match(clientStatus(first).description, /^client: worse on devices.*\/@390/);
  assert.equal(clientStatus(first).state, 'failure');
  mode = 'lost';
  assert.ok((await clientCorpus(options)).regressed.find(r => r.site === 'pages').cells.includes('/second/ (lost page)'));
  mode = 'unmeasured';
  assert.ok((await clientCorpus(options)).regressed.find(r => r.site === 'devices').cells.includes('/@768'));
  mode = 'flaky';
  const flaky = await clientCorpus(options);
  assert.deepEqual(flaky.flaky, [{ site: 'devices', cells: ['/@390'] }]);
  assert.equal(clientStatus(flaky).state, 'success');
  assert.equal(calls.filter(call => call.startsWith('base:')).length, 3);
  write(path.join(sites, 'pages', 'index.html'), 'changed');
  mode = 'fixed';
  assert.match(clientStatus(await clientCorpus(options)).description, /^client: no regression on 3 sites/);
  assert.equal(calls.filter(call => call.startsWith('base:')).length, 4);
});

test('fresh client corpus captures and compares the scripted upload at the same hour without resume', async t => {
  const { root, env, script } = fixture(t);
  const sites = path.join(root, 'sites');
  fs.mkdirSync(path.join(sites, 'local'), { recursive: true });
  fs.writeFileSync(path.join(sites, 'local', 'index.html'), `<main>fixture content</main><script>document.body.innerHTML += '<section>Hour ' + new Date().getUTCHours() + '</section>'</script>`);
  const base = path.join(root, 'base.tgz'), head = path.join(root, 'head.tgz');
  for (const pkg of [base, head]) fs.writeFileSync(pkg, 'stand-in package');
  script('npm', `modules="$3/node_modules"
    mkdir -p "$modules/.bin" "$modules/playwright" "$modules/playwright-core"
    cp "$CLIENT_FIXTURE" "$modules/.bin/data-liberation"
    echo '{}' > "$modules/playwright/package.json"
    echo 'exports.chromium = { launch: async () => ({ close() {}, newContext: async () => ({ init: [], async addInitScript(fn, arg) { this.init.push([fn.toString(), arg]); } }) }) };' > "$modules/playwright/index.js"
    echo '{}' > "$modules/playwright-core/package.json"
    touch "$modules/playwright-core/cli.js"`);
  fs.writeFileSync(env.CLIENT_FIXTURE, `
    const fs = require('node:fs'), path = require('node:path');
    const [mode, capture, ...args] = process.argv.slice(2);
    async function render(html, hour) {
      const vm = require('node:vm');
      const browser = await require('playwright').chromium.launch();
      const context = await browser.newContext();
      const document = { body: { innerHTML: html.split('<script>')[0] } };
      const page = vm.createContext({ document });
      vm.runInContext('Date = class extends Date { constructor(...args) { super(...(args.length ? args : ["2027-01-15T' + hour + ':00:00Z"])); } }', page);
      for (const [fn, arg] of context.init) vm.runInContext('(' + fn + ')(' + JSON.stringify(arg) + ')', page);
      vm.runInContext(html.split('<script>')[1].split('</script>')[0], page);
      return document.body.innerHTML;
    }
    (async () => {
      if (capture === '--help') return;
      if (mode !== 'compare') {
        const all = [capture, ...args], flag = key => all[all.indexOf(key) + 1];
        if (all.includes('--resume') || flag('--trusted-origin') !== mode || !(await (await fetch(mode)).text()).includes('fixture content')) throw Error('not a fresh local capture');
        const dir = path.join(flag('--output'), 'fixture');
        fs.mkdirSync(path.join(dir, 'website'), { recursive: true });
        fs.writeFileSync(path.join(dir, 'website/index.html'), await render(await (await fetch(mode)).text(), '08'));
        fs.writeFileSync(path.join(dir, 'capture-receipt.json'), JSON.stringify({ producer: { package: flag('--producer-package') }, source: { url: mode }, summary: { complete: true }, routes: [{ url: mode, path: 'website/index.html' }] }));
        fs.writeFileSync(path.join(dir, 'fidelity-reference.json'), '{}');
        return;
      }
      const stage = args.includes('--candidate') ? 'materialization' : 'capture';
      const original = await render(fs.readFileSync(path.join(capture, '.loop-upload/index.html'), 'utf8'), '19');
      if (!original.includes('<section>Hour 12</section>') || original !== fs.readFileSync(path.join(capture, 'website/index.html'), 'utf8')) throw Error('capture and comparison saw different hours');
      const report = path.join(capture, 'compare', stage);
      fs.mkdirSync(report, { recursive: true });
      const candidate = args.includes('--candidate') ? await (await fetch(args[args.indexOf('--candidate') + 1])).text() : original;
      const head = capture.includes('/head-local/');
      const scores = [390, 768, 1440].map(viewport => {
        const pass = candidate.includes('<section>Hour 12</section>') && (!head || stage === 'capture' || viewport !== 390);
        return { viewport, route: '/', profile: 'desktop', state: 'baseline', pass };
      });
      fs.writeFileSync(path.join(report, 'report.json'), JSON.stringify({ scores }));
    })().catch(error => { console.error(error); process.exitCode = 2; });`);
  const served = path.join(root, 'served.html');
  const server = createServer((_req, res) => res.end(fs.readFileSync(served)));
  server.listen(0, '127.0.0.1');
  t.after(() => server.close());
  await once(server, 'listening');
  script('bash', `case "$1" in
    */reimport.sh) test -z "$2"; selected=$(node '${loop}/upload.mjs' import "$3"); jq -e '.opened == "captured"' <<< "$selected" >/dev/null; cp "$(jq -r .input <<< "$selected")/index.html" '${served}'; echo "$3" >> "$CALLS"; echo http://127.0.0.1:${server.address().port} ;;
    *) exec /bin/bash "$@" ;;
  esac`);
  const { stdout } = await promisify(execFile)(process.execPath, ['--input-type=module', '-e', `
    import { clientCorpus, clientStatus } from ${JSON.stringify(path.join(loop, 'client-corpus.mjs'))};
    const [out, sites, base, head] = process.argv.slice(1);
    const outcome = await clientCorpus({ sites, cache: out, out, base, head, baseCommit: 'base', release: 'v1' });
    console.log(JSON.stringify(clientStatus(outcome)));`, root, sites, base, head], { env, timeout: 30_000 });
  assert.deepEqual(JSON.parse(stdout), { state: 'failure', description: 'client: worse on local (1); materialization:/@390' });
  assert.equal(fs.readFileSync(env.CALLS, 'utf8').trim().split('\n').length, 2);
});

test('corpus-pr passes a trusted client PR without package changes unreplayed', async t => {
  const { runCorpusPr, CONTEXT } = await import('../corpus-pr.mjs');
  const { root } = fixture(t);
  const repo = { github: 'Automattic/data-liberation-agent', branch: 'main', candidate: { slot: 'client', paths: ['.'] } };
  const pr = { number: 1, headRefOid: 'a'.repeat(40), url: 'https://github.com/Automattic/data-liberation-agent/pull/1',
    author: { login: 'fixture' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' }, files: [{ path: '.github/ISSUE_TEMPLATE/bug.yml' }] };
  const status = [];
  const result = await runCorpusPr(['--corpus', root, '--runs', root, '--measure', 'pull-requests'], {
    allowlist: ['fixture'], checkClient: () => assert.fail('unreplayed'),
    setup: () => ({ repos: { 'data-liberation-agent': repo }, work: root, claims: { hold: dir => dir }, trunk: 'b'.repeat(40), tip: () => assert.fail('no tree needed'),
      prepare: (out) => ({ release: 'v1', triage: { reimport: { ssi_zip: path.join(out, 'importer.zip') } } }) }),
    github: (...args) => {
      if (args[0] === 'pr') return JSON.stringify([pr, { ...pr, author: { login: 'outsider' } }]);
      if (args[1].endsWith('/statuses?per_page=100')) return '[]';
      status.push(args);
    },
  });
  assert.equal(result.pending, 0);
  assert.deepEqual(result.measured, []);
  assert.deepEqual(status, [['api', `repos/${repo.github}/statuses/${pr.headRefOid}`, '-f', 'state=success', '-f', `context=${CONTEXT}`, '-f', 'description=nothing to replay: changes no capture-client package path']]);
});

test('corpus-pr passes a waiting tools-only head without replaying it', t => {
  const { root, env, script, run } = fixture(t);
  const corpus = path.join(root, 'corpus'), runs = path.join(root, 'runs');
  fs.mkdirSync(corpus);
  const makePr = (repo, number, sha, file) => ({ number, headRefOid: sha.repeat(40), url: `https://github.com/Automattic/${repo}/pull/${number}`,
    author: { login: 'fixture' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' }, files: [{ path: file }] });
  const tools = makePr('static-site-importer', 4, 'd', 'lab/import-loop/corpus-pr.mjs');
  const transformers = ['a', 'b', 'c'].map((sha, i) => makePr('blocks-engine', i + 1, sha, 'php-transformer/example.php'));
  fs.mkdirSync(path.join(runs, 'landings'), { recursive: true });
  fs.writeFileSync(path.join(runs, 'landings', 'waiting.json'), JSON.stringify({ repo: 'Automattic/static-site-importer', head: tools.headRefOid, recorded_at: new Date().toISOString() }));
  script('gh', `case "$*" in
    'api --hostname github.com user --jq .login') echo fixture ;;
    'pr list -R Automattic/blocks-engine '*) echo '${JSON.stringify(transformers)}' ;;
    'pr list -R Automattic/static-site-importer '*) echo '${JSON.stringify([tools])}' ;;
    'pr view '*) echo '{"state":"OPEN"}' ;;
    'pr list -R Automattic/data-liberation-agent '*) echo '[]' ;;
    'api repos/Automattic/blocks-engine/commits/${'e'.repeat(40)}/statuses?per_page=100')
      if [[ -n "$RELEASE_REQUEST" ]]; then printf '[{"context":"import-loop/corpus","state":"pending","description":"release: %s"}]\\n' "$RELEASE_REQUEST"; else echo '[]'; fi ;;
    'api '*'/statuses?per_page=100') echo '[]' ;;
    'api repos/Automattic/blocks-engine/commits/'*) echo '{"commit":{"committer":{"date":"2026-01-01T00:00:00Z"}}}' ;;
    'api repos/Automattic/static-site-importer/commits/'*) echo '{"commit":{"committer":{"date":"2026-01-02T00:00:00Z"}}}' ;;
    'api '*'/statuses/'*'state=pending '*) echo "$2" >> "$CALLS" ;;
    'api '*'/statuses/${tools.headRefOid} '*'description=nothing to replay:'*) echo "$2" >> '${root}/no-replay' ;;
    'api '*'/statuses/'*) exit 0 ;;
    *) exit 1 ;;
  esac`);
  script('git', `case "$*" in
    *'rev-parse refs/import-loop/corpus/trunk'|*'rev-parse refs/import-loop/corpus/main'|*'log --date-order '*) echo '${'e'.repeat(40)}' ;;
    *' fetch '*|'clone '*) exit 0 ;;
    *) exit 1 ;;
  esac`);
  script('bash', `case "$1" in
    */merge-onto.sh) mkdir -p "$5/php-transformer" ;;
    */ssi-release.sh) touch "$2"; echo v1.0.0 ;;
    *) exec /bin/bash "$@" ;;
  esac`);
  for (const [budget, started, waiting, request = ''] of [
    [70, transformers, []],
    [25, [], transformers],
    [70, [], transformers, 'measure this commit'],
    [70, [], transformers, 'replaying the frozen capture corpus'],
  ]) {
    env.RELEASE_REQUEST = request;
    fs.rmSync(env.CALLS, { force: true });
    const result = run('corpus-pr.mjs', ['--corpus', corpus, '--runs', runs, '--measure', 'pull-requests', '--budget-minutes', String(budget)]);
    assert.equal(result.status, 0, result.error?.message || result.stderr);
    const { measured, deferred } = JSON.parse(fs.readFileSync(env.HOMEBOY_STEP_OUTPUT, 'utf8'));
    assert.deepEqual(deferred, waiting.map(({ url }) => url));
    assert.deepEqual(measured.map(({ pr }) => pr), started.map(({ url }) => url));
    const replayed = fs.readFileSync(env.CALLS, { encoding: 'utf8', flag: 'a+' }).trim().split('\n').filter(Boolean);
    assert.deepEqual(replayed.map((line) => line.split('/').at(-1)), started.map(({ headRefOid }) => headRefOid));
    assert.ok(fs.existsSync(path.join(root, 'no-replay')));
    for (const { url } of waiting) assert.ok(result.stderr.includes(`${url} deferred:`));
  }
});

for (const { name, deferred } of [
  { name: 'evaluate freezes the deferred reference and compares using the same installed client', deferred: true },
  { name: 'evaluate fails and stops Studio when compare reports a missing Chromium', deferred: false },
]) {
  test(name, t => {
    const { root, env, write, capture, run, calls } = fixture(t);
    const source = path.join(root, 'source'), kept = path.join(source, 'example.test'), out = path.join(root, 'eval');
    capture(kept);
    const stage = path.join(kept, 'reference-stage.json');
    if (deferred) write(stage, { status: 'pending' });
    // Browser setup succeeds; compare reports the launch error only in its parity report.
    env.FAIL_BROWSER = '1';
    const site = path.join(root, 'site');
    fs.mkdirSync(site);
    fs.writeFileSync(path.join(site, 'wp-config.php'), '');
    const result = run('evaluate.mjs', ['--url', 'https://example.test/', '--source', source, '--site', site, '--wp-url', 'http://127.0.0.1:1', '--out', out, '--wp-cli', 'false']);
    assert.equal(result.status, 1, result.error?.message || result.stderr);
    assert.match(result.stderr, /playwright_browser_unavailable: .*Executable doesn't exist/);
    assert.equal(fs.existsSync(path.join(out, 'findings.json')), false, 'do not publish no_score findings');
    assert.equal(fs.existsSync(env.HOMEBOY_STEP_OUTPUT), false, 'do not publish a successful step');
    const [install, ...actions] = calls();
    assert.match(install, /^install /);
    const entry = `${install.slice('install '.length)}/node_modules/.bin/data-liberation`;
    assert.deepEqual(actions, deferred ? [`reference ${entry}`, `compare ${entry}`] : [`compare ${entry}`]);
    assert.deepEqual(fs.readFileSync(env.STUDIO_CALLS, 'utf8').trim().split('\n'), [
      'site list --format json',
      `site start --path ${site} --skip-browser --skip-log-details`,
      `site stop --path ${site}`,
    ]);
    if (deferred) assert.deepEqual(JSON.parse(fs.readFileSync(stage, 'utf8')), { status: 'complete' });
  });
}

// checkImport as the pass and the gates run it, under a gate's private HOME.
for (const observing of [true, false]) {
  test(`a compare ${observing ? 'shares source observations with a client that knows the option' : 'leaves the option out for a client that does not know it'}`, t => {
    const { root, env, capture } = fixture(t);
    if (observing) env.OBSERVING_CLIENT = '1';
    const source = path.join(root, 'source'), shared = path.join(env.IMPORT_LOOP_STUDIO_HOME, 'source-observations');
    capture(path.join(source, 'example.test'));
    const errors = t.mock.method(console, 'error', () => {});
    const measure = (name, scope) => {
      const gateEnv = privateGateEnv(path.join(root, name), env);
      assert.notEqual(gateEnv.HOME, env.HOME);
      fs.rmSync(`${env.CALLS}.args`, { force: true });
      const out = path.join(root, name, 'checks');
      evaluate(path.resolve(loop, '../..'), { url: 'https://example.test/', 'wp-url': 'http://127.0.0.1:1', site: root, source, out, 'wp-cli': 'false', 'check-scope': scope }, gateEnv, { serve: false });
      return { args: JSON.parse(fs.readFileSync(`${env.CALLS}.args`, 'utf8')), log: fs.readFileSync(path.join(out, 'compare.log'), 'utf8') };
    };
    const cells = measure('cells', [{ check: 'visual_parity', cells: [{ route: '/', width: 390 }] }]);
    assert.equal(cells.args.sourceObservations, observing ? shared : undefined);
    const whole = measure('whole', [{ check: 'visual_parity', cells: [{ route: null }] }]);
    assert.deepEqual(whole.args.slice(2), ['--candidate', 'http://127.0.0.1:1', ...(observing ? ['--source-observations', shared] : [])]);
    // The client's line stays in compare.log and reaches the gate's own log.
    for (const { log } of [cells, whole]) assert.equal(/source observations: \d reused/.test(log), observing);
    assert.deepEqual(errors.mock.calls.map((call) => call.arguments[0]), observing ? ['[compare] source observations: 1 reused, 0 rendered, 0 stored', '[compare] source observations: 3 reused, 0 rendered, 0 stored'] : []);
  });
}

test('a private gate HOME finds the same source observations without any configuration', t => {
  const { root, env } = fixture(t);
  delete env.IMPORT_LOOP_STUDIO_HOME;
  const dir = (from) => spawnSync(process.execPath, ['--input-type=module', '-e', `import { sourceObservationsDir } from ${JSON.stringify(path.join(loop, 'source-observations.mjs'))}; console.log(sourceObservationsDir());`], { env: from, encoding: 'utf8' }).stdout.trim();
  const shared = path.join(os.userInfo().homedir, '.import-loop-studio', 'source-observations');
  assert.deepEqual([dir(env), dir(privateGateEnv(path.join(root, 'gate'), env))], [shared, shared]);
});

test('release installs share a download, resume a short response, and work offline', { timeout: 30_000 }, async t => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'client-release-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  fs.mkdirSync(path.join(root, 'package'));
  fs.writeFileSync(path.join(root, 'package/package.json'), JSON.stringify({ name: 'data-liberation', version: '1.0.0', bin: { 'data-liberation': 'cli.js' } }));
  fs.writeFileSync(path.join(root, 'package/cli.js'), '#!/usr/bin/env node\n');
  const tar = spawnSync('tar', ['-czf', '-', '-C', root, 'package']);
  assert.equal(tar.status, 0, tar.stderr.toString());
  const archive = tar.stdout, halfway = Math.floor(archive.length / 2), requests = [];
  const server = createServer((req, res) => {
    requests.push([req.url, req.headers.range]);
    if (req.url === '/cut.tgz' && !req.headers.range) {
      res.writeHead(200, { 'Content-Length': archive.length });
      return res.write(archive.subarray(0, halfway), () => res.destroy());
    }
    const offset = Number(req.headers.range?.match(/^bytes=(\d+)-$/)?.[1] ?? 0);
    res.writeHead(offset ? 206 : 200, {
      'Content-Length': archive.length - offset,
      ...(offset ? { 'Content-Range': `bytes ${offset}-${archive.length - 1}/${archive.length}` } : {}),
    });
    setTimeout(() => res.end(archive.subarray(offset)), 50);
  });
  server.listen(0, '127.0.0.1');
  t.after(() => server.close());
  await once(server, 'listening');
  const host = `http://127.0.0.1:${server.address().port}`;
  const studio = path.join(root, 'studio'), checkout = path.join(root, 'checkout');
  fs.mkdirSync(checkout);
  const install = async (name, release = 'client', studioHome = studio) => {
    const env = privateGateEnv(path.join(root, name), {
      ...process.env, IMPORT_LOOP_STUDIO_HOME: studioHome, npm_config_cache: '~/.npm', npm_config_fetch_retries: '0',
    });
    const { stdout } = await promisify(execFile)(process.execPath, ['--input-type=module', '-e', `
import { installClient } from ${JSON.stringify(path.join(loop, 'playwright.mjs'))};
const [url, prefix] = process.argv.slice(1);
console.log(installClient(url, prefix));`, `${host}/${release}.tgz`, path.join(root, name)], { cwd: checkout, env, timeout: 8_000 });
    assert.ok(fs.existsSync(stdout.trim()));
  };
  await Promise.all([install('first'), install('second')]);
  await install('later');
  assert.deepEqual(requests, [['/client.tgz', undefined]]);
  assert.equal(fs.existsSync(path.join(checkout, '~')), false);
  await install('resumed', 'cut');
  assert.deepEqual(requests.slice(1), [['/cut.tgz', undefined], ['/cut.tgz', `bytes=${halfway}-`]]);
  const cached = path.join(studio, 'clients');
  for (const file of fs.readdirSync(cached)) fs.truncateSync(path.join(cached, file), halfway);
  await install('repaired');
  assert.deepEqual(requests.slice(3), [['/client.tgz', undefined]]);
  await install('unwritable', 'fallback', path.join(root, 'package/cli.js'));
  assert.equal(requests.at(-1)[0], '/fallback.tgz');
  await new Promise(resolve => server.close(resolve));
  await install('offline');
});

test('a client install that fails once is retried, and a repeated failure names its cause first', t => {
  const { root, env, script } = fixture(t);
  const tries = path.join(root, 'tries');
  const install = (failures) => {
    fs.rmSync(tries, { force: true });
    script('npm', `echo try >> '${tries}'
if [ "$(wc -l < '${tries}')" -le ${failures} ]; then echo "npm error network attempt $(wc -l < '${tries}' | tr -d ' ')" >&2; exit 1; fi
mkdir -p "$3/node_modules/.bin"; touch "$3/node_modules/.bin/data-liberation"`);
    const { PATH } = process.env;
    process.env.PATH = env.PATH;
    try { return installClient(pkg, path.join(root, `client-${failures}`), env); } finally { process.env.PATH = PATH; }
  };
  assert.ok(fs.existsSync(install(1)));
  assert.match(fs.readFileSync(path.join(root, 'client-1', 'install.log'), 'utf8'), /network attempt 1/);
  assert.throws(() => install(2), /^Error: capture_client_install_failed: npm error network attempt 2: https:/);
  assert.equal(fs.readFileSync(tries, 'utf8'), 'try\ntry\n');
});

// The acceptance path of a private corpus site: a finished pass's frozen
// capture joins the corpus, trunk is recorded, and a head that loses one page's
// icons is replayed against it. Only the import, Studio and the browser are
// stand-ins; the import's page says which icons it kept.
test('a worked site joins the corpus from its pass and reports a lost icon under its public id', async t => {
  const { root, env, write, script } = fixture(t);
  const url = 'https://quillmere-bakery.test/', runs = path.join(root, 'runs'), corpus = path.join(root, 'corpus');
  const pass = path.join(runs, 'site-p3'), capture = path.join(pass, 'source', 'quillmere-bakery.test');
  const layouts = [['news/'], ['gallery/'], ['shop/'], ['team/'], ['contact/'], ['draft/']];
  const pages = ['recipes/', 'recipes/rye/', 'recipes/oat/', 'café/', ...layouts.flat().reverse(), ''], routes = pages.map((page) => `/${page}`);
  const receipted = { ...receipt, schema: 'blocks-engine-capture/capture-receipt/v1', title: 'Quillmere Bakery', source: { url }, websiteRoot: 'website', entrypoint: 'website/index.html',
    reports: ['capture-receipt.json'], routes: pages.map((page) => ({ url: url + encodeURI(page), path: `website/${page}index.html` })) };
  write(path.join(capture, 'capture-receipt.json'), receipted);
  const reference = { entries: routes.flatMap(route => [390, 768, 1440].map(viewport => ({ route, viewport, profile: 'desktop', state: 'baseline' }))) };
  write(path.join(capture, 'fidelity-reference.json'), reference);
  // The largest layout wins even though its representative lacks one width;
  // among singletons the capture's order breaks the tie at the cutoff.
  write(path.join(capture, 'template-groups.json'), { groups: [
    ...layouts.map((members) => ({ members: members.map((page) => url + page) })),
    { members: [`${url}recipes`] },
    { representative: `${url}recipes/rye/`, members: [`${url}recipes/rye/`, `${url}recipes/oat/`] },
    { members: [url] },
  ] });
  for (const page of pages) {
    fs.mkdirSync(path.join(capture, 'website', page), { recursive: true });
    fs.writeFileSync(path.join(capture, 'website', page, 'index.html'), '<!doctype html><title>Quillmere Bakery</title><link rel="stylesheet" href="/site.css"><!--#include virtual="/parts/header.html" --><main><a href="/contact/?from=menu#hours">Hours</a></main>');
  }
  const menu = 'href=\\&quot;/café/index.html?from=menu&amp;lang=en#hours\\&quot;';
  fs.appendFileSync(path.join(capture, 'website/index.html'), `<nav data-menu="&lt;a ${menu}&gt;Café&lt;/a&gt; &lt;a href=&quot;/news/index.html&quot;&gt;News&lt;/a&gt;"><a href="tel:+15550100">Call</a><a href=/contact/>Hours</a></nav>`);
  const banner = { links: [{ href: '/contact/index.html' }, { href: '/news/index.html' }] };
  write(path.join(capture, 'website/consent-banner.json'), banner);
  fs.mkdirSync(path.join(capture, 'website/parts'));
  fs.writeFileSync(path.join(capture, 'website/parts/header.html'), '<header><a href="/news/">News</a></header>');
  fs.writeFileSync(path.join(capture, 'website/site.css'), 'header { background-image: url(./icon.svg) }');
  fs.writeFileSync(path.join(capture, 'website/icon.svg'), '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><path d="M0 0h1v1z"/></svg>');
  const { fileDigest } = await import('../evaluation-cache.mjs');
  const digest = fileDigest(path.join(capture, 'capture-receipt.json'));
  const evaluated = { url, site: path.join(pass, 'site'), capture_digest: digest, findings: [],
    visual: routes.flatMap((route) => [390, 768, 1440].map((width) => ({ route, width, verified: !(width === 390 && ['/recipes/rye/', '/draft/'].includes(route)) }))) };
  write(`${pass}-eval/findings.json`, evaluated);

  const corpusCli = (...args) => promisify(execFile)(process.execPath, [path.join(loop, 'corpus.mjs'), ...args], { env, timeout: 25_000 });
  await assert.rejects(corpusCli('add', '--corpus', corpus, '--pass', pass, '--routes', '/recipes/rye/'), (error) => /corpus_routes_unmeasured/.test(error.stdout));
  assert.equal(fs.existsSync(corpus), false);
  const added = JSON.parse((await corpusCli('add', '--corpus', corpus, '--pass', pass)).stdout);
  const id = added.site, home = path.join(corpus, id);
  assert.match(id, /^site-[0-9a-f]{12}$/);
  assert.deepEqual(added, { site: id, status: 'added', pages: 6, layouts_uncovered: 3 });
  const selected = ['/', '/recipes/oat/', '/news/', '/gallery/', '/shop/', '/team/'];
  const readSite = () => JSON.parse(fs.readFileSync(path.join(home, 'site.json'), 'utf8'));
  assert.deepEqual(readSite(), { url, names: ['Quillmere Bakery'], routes: selected });

  const explicit = [...selected, '/contact/'];
  const add = (...args) => corpusCli('add', '--corpus', corpus, '--pass', pass, ...args);
  assert.deepEqual(JSON.parse((await add('--routes', explicit.join(','))).stdout), { site: id, status: 'replaced', pages: 7, layouts_uncovered: 0 });
  assert.deepEqual(readSite().routes, explicit);

  write(`${pass}-eval/findings.json`, { ...evaluated, visual: evaluated.visual.filter(({ route }) => route !== '/') });
  assert.equal(JSON.parse((await add()).stdout).layouts_uncovered, 3);
  assert.deepEqual(readSite().routes, [...selected.slice(1), '/contact/']);
  write(`${pass}-eval/findings.json`, evaluated);
  assert.equal(JSON.parse((await add()).stdout).status, 'replaced');
  assert.equal(fileDigest(path.join(capture, 'capture-receipt.json')), digest);
  assert.ok(fs.existsSync(path.join(capture, 'website/contact/index.html')));
  const passEntry = fs.readFileSync(path.join(capture, 'website/index.html'), 'utf8');
  assert.match(passEntry, /href="\/contact\//);
  assert.ok(passEntry.includes(menu));
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(capture, 'website/consent-banner.json'), 'utf8')), banner);
  // The imported page, by transformer; the client scores the icons it finds.
  // Its own process: recording a baseline blocks this one.
  const server = spawn(process.execPath, ['-e', `const server = require('node:http').createServer((req, res) => res.end('<html>' + (req.url === '/head/recipes/oat/' ? '' : '<i class="icon"></i>') + '</html>'));
    server.listen(0, '127.0.0.1', () => console.log(server.address().port));`], { stdio: ['ignore', 'pipe', 'inherit'] });
  t.after(() => server.kill());
  const [port] = await once(server.stdout, 'data');
  const origin = `http://127.0.0.1:${String(port).trim()}`;
  fs.writeFileSync(`${env.CLIENT_FIXTURE}.bundle`, `import fs from 'node:fs';
export async function checkFidelity({ directory, candidateUrl, routes, widths }) {
  const reference = JSON.parse(fs.readFileSync(directory + '/fidelity-reference.json'));
  for (const route of routes) for (const viewport of widths) {
    if (!reference.entries.some(entry => entry.route === route && entry.viewport === viewport)) throw Error('missing frozen cell');
  }
  if (!fs.existsSync(directory + '/website/contact/index.html')) throw Error('frozen capture was pruned');
  fs.appendFileSync(process.env.CALLS + '.args', JSON.stringify({ routes, widths }) + '\\n');
  const scores = [];
  for (const route of routes) {
    const pass = (await (await fetch(candidateUrl + route.slice(1))).text()).includes('icon');
    for (const viewport of widths) scores.push({ route, viewport, profile: 'desktop', state: 'baseline', pass, failures: pass ? [] : ['icon ${url}recipes/oat/ is missing'] });
  }
  return { scores, pending: [] };
}`);
  script('bash', `case "$1" in
    */ssi-release.sh) touch "$2"; echo v1.0.0 ;;
    */reimport.sh)
      mkdir -p "$4/.studio-import"
      pages=$(find "$3/website" -name index.html | wc -l)
      echo '{"schema":"static-site-importer/import-cli-receipt/v1","response":{"artifact_run":{"progress":{"page_count":'"$pages"'},"phase_timings":{"compile_pages_seconds":0.1}}}}' > "$4/.studio-import/receipt.log"
      test -f "$3/website/parts/header.html"
      test -f "$3/website/site.css"
      test -f "$3/website/icon.svg"
      if [[ "$pages" == 6 ]]; then
        diff -u <(printf '%s\\n' ${selected.map(route => `'${route.slice(1)}index.html'`).sort().join(' ')}) <(cd "$3/website" && find . -name index.html | cut -c3- | sort)
        grep -Fq 'href="${url}contact/?from=menu#hours"' "$3/website/index.html"
        grep -Fq 'href=\\&quot;${url}caf%C3%A9/?from=menu&amp;lang=en#hours\\&quot;' "$3/website/index.html"
        grep -Fq 'href=${url}contact/>' "$3/website/index.html"
        grep -Fq 'href=&quot;/news/index.html&quot;' "$3/website/index.html"
        grep -Fq 'href="tel:+15550100"' "$3/website/index.html"
        grep -Fq 'href="/news/"' "$3/website/parts/header.html"
        jq -e '.links == [{"href":"${url}contact/"},{"href":"/news/index.html"}]' "$3/website/consent-banner.json" > /dev/null
        jq -e '.routes | length == 6' "$3/capture-receipt.json" > /dev/null
      fi
      echo '{"instructions":30,"php":"8.4.0 sha256:a"}' > "$4/.studio-import/instructions.json"
      if [[ -f "$2/refuse" ]]; then echo "cannot import ${url}recipes/oat/ of Quillmere Bakery" >&2; exit 1; fi
      echo "${origin}/$(basename "$2")/" ;;
    *) exec /bin/bash "$@" ;;
  esac`);
  for (const name of ['trunk', 'head', 'broken']) write(path.join(root, name, 'php-transformer.php'), '');
  for (const name of ['trunk', 'head', 'broken']) fs.writeFileSync(path.join(root, name, 'VERSION'), '1');
  fs.writeFileSync(path.join(root, 'broken', 'refuse'), '');

  const { corpusCheck, corpusNote, corpusRefutation, corpusStatus } = await import('../corpus-check.mjs');
  // corpusCheck starts corpus.mjs with this process's environment.
  const before = { ...process.env };
  Object.assign(process.env, env);
  t.after(() => { for (const key of Object.keys(process.env)) if (!(key in before)) delete process.env[key]; Object.assign(process.env, before); });
  const logged = [];
  const heads = ['trunk', 'head', 'broken'].map((key) => ({ key, transformer: path.join(root, key), verdict: { failing: [], reasons: [] } }));
  const check = (sites) => corpusCheck({ corpus, sites, here: loop, heads, log: (...line) => logged.push(line.join(' ')),
    triage: { trunk: 'a'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: path.join(root, 'trunk'), reimport: { ssi_zip: '', studio: env.IMPORT_LOOP_STUDIO } } });
  const { summary } = await check();
  const [same, lost, broken] = heads.map(({ verdict }) => corpusStatus(verdict, summary.sites));

  assert.deepEqual(summary.sites, [id], JSON.stringify(summary));
  const recorded = JSON.parse(fs.readFileSync(path.join(summary.baseline, `${id}.json`), 'utf8'));
  assert.equal(recorded.metrics.import.pages, selected.length);
  assert.equal(recorded.client_package, pkg);
  assert.equal(fileDigest(path.join(home, 'capture', 'capture-receipt.json')), digest);
  assert.deepEqual(same, { state: 'success', description: 'no regression on 1 corpus sites' });
  assert.equal(lost.state, 'failure');
  assert.match(lost.description, new RegExp(`^worse on ${id} \\(3\\)`));
  const note = corpusNote('b'.repeat(40), heads[1].verdict.failing[0].corpus, summary.baseline);
  assert.ok(note.includes(`- ${id}: \`page-2@390\`, \`page-2@768\`, \`page-2@1440\``), note);
  assert.equal(corpusRefutation([{ body: note }], 'b'.repeat(40), corpus)[0].site, id);
  assert.equal(broken.state, 'error');
  assert.ok(heads[2].verdict.reasons[0].includes(`${id}: import failed`));
  // Only the chosen routes were compared.
  for (const line of fs.readFileSync(`${env.CALLS}.args`, 'utf8').trim().split('\n')) assert.deepEqual(JSON.parse(line).routes, selected);
  const published = JSON.stringify([same, lost, broken, note, summary, logged, heads.map((head) => head.verdict)]);
  assert.doesNotMatch(published, /quillmere|recipes/i);
  assert.ok(!published.includes(url) && !published.includes(new URL(url).hostname));

  // Other routes make the baseline stale: it is recorded again, not compared.
  assert.deepEqual(JSON.parse((await add('--routes', '/')).stdout), { site: id, status: 'replaced', pages: 1, layouts_uncovered: 0 });
  // The corpus owns its copy: the pass's capture expires.
  fs.rmSync(runs, { recursive: true });
  assert.equal(corpusRefutation([{ body: note }], 'b'.repeat(40), corpus), null);
  heads.splice(1);
  heads[0].verdict = { failing: [], reasons: [] };
  await check();
  assert.deepEqual(heads[0].verdict.failing, []);
  const replaced = JSON.parse(fs.readFileSync(path.join(summary.baseline, `${id}.json`), 'utf8'));
  assert.deepEqual(replaced.cells.map((cell) => cell.route), ['/', '/', '/']);
  assert.equal(replaced.metrics.import.pages, 1);

  // A site added after the trunk's recording has no baseline there yet.
  fs.rmSync(path.join(summary.baseline, `${id}.json`));
  const { summary: later } = await check();
  assert.deepEqual([later.sites, later.unbaselined], [[id], []]);
});
