import test from 'node:test';
import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import http from 'node:http';
import { promisify } from 'node:util';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const studioSh = new URL('../studio.sh', import.meta.url).pathname;
const exec = promisify(execFile);

// The stand-in claims it started the requested site even when the listener
// actually serves another directory. Keep the HTTP server in the test process.
function servingFixture(t, { failList = false, failDelete = false } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'studio-serving-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const bin = path.join(dir, 'studio.mjs');
  const log = path.join(dir, 'calls.log');
  const sites = path.join(dir, 'sites.json');
  fs.writeFileSync(sites, '[]');
  fs.writeFileSync(bin, `
import fs from 'node:fs';
const port = process.env.FAKE_PORT;
const [, , ...argv] = process.argv;
const [, verb, ...args] = argv;
fs.appendFileSync(${JSON.stringify(log)}, argv.join(' ') + '\\n');
if (verb === 'list') {
  if (${failList}) process.exit(1);
  console.log('Loading sites…\\n' + fs.readFileSync(${JSON.stringify(sites)}, 'utf8'));
} else if (verb === 'delete') process.exit(${Number(failDelete)});
else if (verb === 'status') console.log('Loading site…\\n' + JSON.stringify({ siteUrl: 'http://localhost:' + port }));
else if (args.includes('--no-start')) console.log(process.env.STUDIO_BASE_PORT);
else console.log('Site URL: http://localhost:' + port);
`);
  const env = { ...process.env, IMPORT_LOOP_STUDIO: bin, IMPORT_LOOP_WP_VERSION: '6.9' };
  delete env.STUDIO_BASE_PORT;
  const run = (home, extra, ...args) => exec('bash', [studioSh, 'site', ...args], {
    env: { ...env, IMPORT_LOOP_STUDIO_HOME: path.join(dir, home), ...extra }, timeout: 10000,
  });
  const site = path.join(dir, 'requested site');
  const other = path.join(dir, 'other');
  for (const root of [site, other]) {
    fs.mkdirSync(root);
    fs.writeFileSync(path.join(root, 'index.html'), 'identical homepages');
  }
  const serve = async (root, host = '127.0.0.1', port = 0) => {
    const server = http.createServer((req, res) => {
      fs.readFile(path.join(root, req.url), (error, data) => {
        res.writeHead(error ? 404 : 200);
        res.end(data);
      });
    });
    await new Promise((resolve, reject) => server.once('error', reject).listen(port, host, resolve));
    t.after(() => new Promise((resolve) => server.close(resolve)));
    return server.address().port;
  };
  const calls = () => fs.readFileSync(log, 'utf8').trim().split('\n');
  const register = (...paths) => fs.writeFileSync(sites, JSON.stringify(paths.map((path) => ({ path }))));
  return { dir, run, serve, site, other, calls, register };
}

test('parallel creates agree on a base port per home and keep caller overrides', async (t) => {
  const { run, site } = servingFixture(t);
  const base = async (home, env = {}) => Number((await run(home, env, 'create', '--no-start', '--path', site)).stdout.trim());
  const [a, b, again] = await Promise.all([base('a'), base('b'), base('a')]);
  for (const port of [a, b]) assert.ok(port >= 10000 && port <= 32767, String(port));
  assert.ok(Math.abs(a - b) >= 100, `overlapping blocks at ${a} and ${b}`);
  assert.equal(a, again);
  assert.equal(await base('a', { STUDIO_BASE_PORT: '23456' }), 23456);
  assert.equal(await base('a'), a);
});

for (const verb of ['create', 'start']) {
  test(`site ${verb} rejects another directory and accepts the right one without leaving files`, async (t) => {
    const { run, serve, site, other } = servingFixture(t);
    const wrong = await serve(other);
    const right = await serve(site);
    const call = (port) => run('home', { FAKE_PORT: String(port), STUDIO_BASE_PORT: '23456' }, verb, `--path=${site}`);
    await assert.rejects(call(wrong), (error) => {
      assert.equal(error.stdout, '');
      assert.match(error.stderr, /^studio_site_mismatch: [^\n]+\n$/);
      assert.ok(error.stderr.includes(site));
      assert.ok(error.stderr.includes(String(wrong)));
      assert.match(error.stderr, /127\.0\.0\.1.*404/);
      return true;
    });
    assert.equal((await call(right)).stdout, `Site URL: http://localhost:${right}\n`);
    assert.deepEqual(fs.readdirSync(site), ['index.html']);
    assert.equal(fs.readFileSync(path.join(site, 'index.html'), 'utf8'), 'identical homepages');
  });
}

test('site start rejects a different listener on the IPv6 localhost address', async (t) => {
  const { run, serve, site, other } = servingFixture(t);
  const port = await serve(site);
  try { await serve(other, '::1', port); } catch (error) {
    if (['EAFNOSUPPORT', 'EADDRNOTAVAIL'].includes(error.code)) return t.skip('IPv6 loopback is unavailable');
    throw error;
  }
  await assert.rejects(run('home', { FAKE_PORT: String(port) }, 'start', '--path', site), /studio_site_mismatch: .*localhost.*404/);
});

test('site create and site start reap registered sites whose directory is gone', async (t) => {
  for (const verb of ['create', 'start']) {
    await t.test(`site ${verb}`, async (t) => {
      const { dir, site, other, run, serve, calls, register } = servingFixture(t);
      const gone = [path.join(dir, 'gone-a'), path.join(dir, 'gone b')];
      register(other, ...gone);
      await run('home', { FAKE_PORT: String(await serve(site)) }, verb, '--path', site);
      assert.deepEqual(calls().slice(0, 2), ['site list --format json', `site delete --no-files ${gone.join(' ')}`]);
      assert.ok(calls()[2].startsWith(`site ${verb} --path ${site}`));
    });
  }
});

test('no site delete when every registered directory exists', async (t) => {
  const { site, run, serve, calls, register } = servingFixture(t);
  register(site);
  await run('home', { FAKE_PORT: String(await serve(site)) }, 'start', '--path', site);
  assert.ok(!calls().some((call) => call.startsWith('site delete')));
});

test('a failed reap never blocks the start', async (t) => {
  for (const failure of [{ failList: true }, { failDelete: true }]) {
    await t.test(Object.keys(failure)[0], async (t) => {
      const { dir, site, run, serve, calls, register } = servingFixture(t, failure);
      register(path.join(dir, 'gone'));
      await run('home', { FAKE_PORT: String(await serve(site)) }, 'start', '--path', site);
      assert.ok(calls().includes(`site start --path ${site}`));
    });
  }
});

test('other commands do not reap', async (t) => {
  const { site, run, calls } = servingFixture(t);
  await run('home', {}, 'stop', '--path', site);
  assert.deepEqual(calls(), [`site stop --path ${site}`]);
});
