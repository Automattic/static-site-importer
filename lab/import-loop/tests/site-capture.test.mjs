// Issue #4031: a site's chains share one kept capture, and a pass captures
// again only for a recorded reason.
import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { keptCapture } from '../site-capture.mjs';

const step = path.resolve(import.meta.dirname, '../capture-step.sh');
const { capture_options: captureOptions } = JSON.parse(fs.readFileSync(new URL('../compare-client.json', import.meta.url), 'utf8'));
const client = 'https://github.com/Automattic/data-liberation-agent';
const pkg = (tag) => `${client}/releases/download/${tag}/data-liberation-${tag.slice(1)}.tgz`;
const url = 'https://example.org/';
const issue = `${client}/issues/7`;
const days = (n) => new Date(Date.now() - n * 86400e3);

// The step, with gh and the capture client (npx) stubbed. gh serves one merged
// client pull request, contained only in v2.
function harness(t) {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'site-capture-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const bin = path.join(runs, 'bin');
  const write = (file, value, at) => {
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, typeof value === 'string' ? value : JSON.stringify(value), { mode: 0o755 });
    if (at) fs.utimesSync(file, at, at);
    return file;
  };
  const receipt = (over = {}) => ({ source: { url }, producer: { name: 'data-liberation', version: '1.0.0', package: pkg('v1.0.0') }, captureOptions, discoveryDiagnostics: [], ...over });
  write(path.join(bin, 'pulls.json'), [{ url: `${client}/pull/8`, mergedAt: days(1).toISOString(), mergeCommit: { oid: 'fix' }, body: '', closingIssuesReferences: [{ number: 7, repository: { name: 'data-liberation-agent', owner: { login: 'Automattic' } } }] }]);
  write(path.join(bin, 'gh'), `#!/bin/bash
case "$*" in
  'auth token') echo token ;;
  'pr list'*) cat '${bin}/pulls.json' ;;
  *compare/v2.0.0...*) echo behind ;;
  *compare/*) echo ahead ;;
  *data-liberation-agent/releases*) cat '${bin}/release' ;;
  *) exit 1 ;;
esac
`);
  write(path.join(bin, 'release'), pkg('v2.0.0'));
  write(path.join(bin, 'new-receipt.json'), receipt({ producer: { name: 'data-liberation', version: '2.0.0', package: pkg('v2.0.0') } }));
  write(path.join(bin, 'curl'), `#!/bin/bash
while [[ "$1" != --output ]]; do shift; done
tar -czf "$2" -C '${bin}' new-receipt.json
`);
  write(path.join(bin, 'npx'), `#!/bin/bash
[[ "$2" == --package='${runs}/studio-home/clients/'*.tgz ]] || exit 99
echo ran >> '${runs}/client.log'
while [[ $# -gt 0 && "$1" != --output ]]; do shift; done
mkdir -p "$2/example.org"
cp '${bin}/new-receipt.json' "$2/example.org/capture-receipt.json"
`);
  const kept = keptCapture(runs, url);
  return {
    runs, bin, kept, write, receipt,
    release: (tag) => write(path.join(bin, 'release'), pkg(tag)),
    keep: (over, at) => write(path.join(kept, 'capture-receipt.json'), receipt(over), at),
    evaluated: (slug, findings, at) => write(path.join(runs, `${slug}-eval`, 'findings.json'), { url, findings }, at),
    triaged: (slug) => write(path.join(runs, `${slug}-triage`, 'triage.json'), { url, tracked: [{ issue_url: issue, repo: 'data-liberation-agent' }] }),
    captures: () => (fs.existsSync(path.join(runs, 'client.log')) ? fs.readFileSync(path.join(runs, 'client.log'), 'utf8').trim().split('\n').length : 0),
    run: (slug, maxAge = '7', source = 'HTTPS://EXAMPLE.org:443#top', upload = '') => {
      const pass = path.join(runs, slug);
      const { HOMEBOY_STEP_OUTPUT: _, ...env } = process.env;
      const result = spawnSync('bash', [step, source, pass, '', maxAge, upload], { encoding: 'utf8', env: { ...env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_WORKFLOW_INSTANCE: 'wf-1', IMPORT_LOOP_STUDIO_HOME: path.join(runs, 'studio-home') } });
      assert.equal(result.status, 0, result.stderr);
      const output = JSON.parse(result.stdout);
      const { instance, reused, recapture_reason } = JSON.parse(fs.readFileSync(`${pass}-capture.json`, 'utf8'));
      assert.deepEqual([instance, reused, recapture_reason], ['wf-1', output.reused, output.recapture_reason], 'the pass record matches the step output');
      return output;
    },
  };
}
test('folder launch stages a revision and capture trusts only its own server', (t) => {
  const h = harness(t);
  const folder = path.join(h.runs, 'caller', 'demo folder');
  const original = '<a href="/about/">About</a><link rel="stylesheet" href="/site.css">';
  h.write(path.join(folder, 'index.html'), original);
  h.write(path.join(folder, 'about/index.html'), '<h1>About</h1>');
  h.write(path.join(folder, 'site.css'), 'body { color: green; }');
  // Exercise the real launcher but record the workflow inputs rather than
  // enqueue a paid Cook. The capture client stub fetches the real files.
  const loop = path.join(h.runs, 'checkout/lab/import-loop');
  fs.mkdirSync(loop, { recursive: true });
  const sourceLoop = path.resolve(import.meta.dirname, '..');
  for (const file of [...fs.globSync('*.mjs', { cwd: sourceLoop }), 'run.sh', 'git-network.sh', 'loop.json']) {
    fs.copyFileSync(path.join(sourceLoop, file), path.join(loop, file));
  }
  fs.symlinkSync(path.resolve(sourceLoop, '../../node_modules'), path.resolve(loop, '../../node_modules'), 'dir');
  h.write(path.join(loop, 'tools.sh'), `echo '{"dir":"${loop}"}'`);
  fs.mkdirSync(path.join(h.runs, 'clones/blocks-engine/.git'), { recursive: true });
  h.write(path.join(h.bin, 'homeboy'), '#!/bin/bash\nprintf "%s\\n" "$@"\n');
  h.write(path.join(h.bin, 'npx'), `#!/bin/bash
set -eu
while [ "$1" != --date ]; do shift; done
[ "$2" = 2027-01-15T12:00:00Z ]
origin=$3
while [ "$1" != --output ]; do shift; done
output=$2; shift 2
while [ "$1" != --trusted-origin ]; do shift; done
[ "$2" = "$origin" ]
[ "$#" = 2 ]
/usr/bin/curl -fsS "$origin/" >/dev/null
/usr/bin/curl -fsS "$origin/about/" | grep -q '<h1>About</h1>'
/usr/bin/curl -fsS "$origin/site.css" >/dev/null
printf '%s\\n' "$origin" >> '${h.runs}/client.log'
mkdir -p "$output/127.0.0.1"
cp '${h.bin}/new-receipt.json' "$output/127.0.0.1/capture-receipt.json"
`);
  const launch = () => {
    const run = spawnSync('bash', [path.join(loop, 'run.sh'), folder], { encoding: 'utf8', env: { ...process.env, PATH: `${h.bin}:${process.env.PATH}`, LOOP_RUNS_DIR: h.runs, LOOP_COOK_MODEL: 'test' } });
    assert.equal(run.status, 0, run.stderr);
    assert.doesNotMatch(run.stdout + run.stderr, /demo folder/);
    return Object.fromEntries(run.stdout.split('\n').filter((line) => /^(url|slug|upload)=/.test(line)).map((line) => line.split('=')));
  };
  const first = launch();
  assert.match(first.slug, /^site-[0-9a-f]{12}$/);
  const away = path.join(h.runs, 'moved');
  fs.renameSync(folder, away);
  const captured = h.run(`${first.slug}-p1`, '0', first.url, first.upload);
  assert.equal(fs.readFileSync(path.join(captured.capture, '.loop-upload/index.html'), 'utf8'), original);
  assert.ok(fs.existsSync(path.join(captured.capture, '.loop-upload-input')));
  assert.deepEqual(fs.readFileSync(path.join(captured.capture, 'capture-receipt.json')), fs.readFileSync(path.join(h.bin, 'new-receipt.json')), 'preserve the frozen reference digest');
  const receipt = path.join(captured.capture, 'capture-receipt.json');
  fs.utimesSync(receipt, days(30), days(30));
  assert.equal(h.run(`${first.slug}-p2`, '0', first.url, first.upload).reused, true);
  fs.renameSync(away, folder);
  h.write(path.join(folder, 'site.css'), 'body { color: blue; }');
  const revised = launch();
  assert.equal(revised.url, first.url);
  assert.notEqual(revised.upload, first.upload);
  const changed = h.run(`${first.slug}-p3`, '0', revised.url, revised.upload);
  assert.equal(changed.reused, false);
  assert.notEqual(changed.capture, captured.capture);
  assert.equal(fs.readFileSync(path.join(captured.capture, '.loop-upload/site.css'), 'utf8'), 'body { color: green; }');
  assert.equal(fs.readFileSync(path.join(changed.capture, '.loop-upload/site.css'), 'utf8'), 'body { color: blue; }');
  assert.equal(h.captures(), 2);
});

const finding = { owner_repo: 'data-liberation-agent', severity: 'blocker', check: 'capture_source_unready', signature: 'abc' };

test('a new chain reuses the capture an earlier chain of the site kept', (t) => {
  const h = harness(t);
  const first = h.run('site-s1-p1');
  assert.deepEqual([first.reused, first.recapture_reason, first.package, first.capture], [false, 'no_kept_capture', pkg('v2.0.0'), h.kept]);
  const second = h.run('site-s2-p1');
  assert.deepEqual([second.reused, second.recapture_reason, second.log, second.capture], [true, null, null, h.kept]);
  assert.equal(h.captures(), 1);
});

test('a client release alone reuses the capture and names the client that made it', (t) => {
  const h = harness(t);
  h.keep();
  const output = h.run('site-s2-p1');
  assert.deepEqual([output.reused, output.package], [true, pkg('v1.0.0')]);
});

test('a capture kept under a chain slug is taken over, the newest of that site only', (t) => {
  const h = harness(t);
  const legacy = (slug, over, at) => h.write(path.join(h.runs, `${slug}-capture`, 'capture-receipt.json'), h.receipt(over), at);
  legacy('site-s1', { summary: 'old' }, days(3));
  legacy('site-s2', { summary: 'new' }, days(2));
  legacy('other-s1', { source: { url: 'https://other.example/' } });
  assert.equal(h.run('site-s3-p1').reused, true);
  assert.equal(JSON.parse(fs.readFileSync(path.join(h.kept, 'capture-receipt.json'))).summary, 'new');
  assert.ok(fs.existsSync(path.join(h.runs, 'site-s2-capture')), 'a pass still reading the slug copy keeps it');
});

test('missing routes, changed options and age each recapture, and keep the replaced capture', (t) => {
  for (const [reason, over, at] of [
    ['capture_routes_missing', { discoveryDiagnostics: [{ code: 'route_capture_failed', url: `${url}a/` }] }],
    ['capture_options_changed', { captureOptions: {} }],
    ['capture_too_old', {}, days(8)],
  ]) {
    const h = harness(t);
    h.keep(over, at);
    const output = h.run('site-s2-p1');
    assert.deepEqual([output.reused, output.recapture_reason], [false, reason]);
    assert.match(output.log, /site-s2-p1-capture\.log$/);
    assert.ok(fs.existsSync(path.join(`${h.kept}-previous`, 'capture-receipt.json')));
  }
  const h = harness(t);
  h.keep({}, days(8));
  assert.equal(h.run('site-s2-p1', '30').reused, true, 'the maximum age is an input');
});

test('capture-owned blockers of the last evaluate recapture once', (t) => {
  const h = harness(t);
  h.keep({}, days(2));
  h.evaluated('site-s1-p1', [finding], days(1));
  const output = h.run('site-s2-p1');
  assert.deepEqual([output.reused, output.recapture_reason, output.recapture_detail], [false, 'capture_findings_recorded', ['capture_source_unready:abc']]);
  // The earlier evaluate measured the replaced capture.
  assert.equal(h.run('site-s2-p2').reused, true);
  // Found again in the new capture: recapturing did not clear it.
  const later = new Date(Date.now() + 5e3);
  h.evaluated('site-s2-p2', [finding], later);
  assert.equal(h.run('site-s2-p3').reused, true);
  h.evaluated('site-s2-p3', [finding, { ...finding, signature: 'def' }], new Date(later.getTime() + 5e3));
  assert.deepEqual(h.run('site-s2-p4').recapture_detail, ['capture_source_unready:def']);
});

test('advisories and other owners\' findings do not recapture', (t) => {
  const h = harness(t);
  h.keep({}, days(2));
  h.evaluated('site-s1-p1', [{ ...finding, severity: 'advisory' }, { ...finding, owner_repo: 'blocks-engine' }], days(1));
  assert.equal(h.run('site-s2-p1').reused, true);
});

test('a merged client fix for a finding of this site recaptures once a release carries it', (t) => {
  const h = harness(t);
  h.keep();
  h.release('v1.0.0');
  h.triaged('site-s1-p1');
  assert.equal(h.run('site-s2-p1').reused, true, 'merged, not released');
  h.release('v2.0.0');
  const output = h.run('site-s2-p2');
  assert.deepEqual([output.reused, output.recapture_reason, output.recapture_detail], [false, 'client_fix_released', { pr: `${client}/pull/8`, issue, release: 'v2.0.0' }]);
  assert.equal(h.run('site-s2-p3').reused, true, 'the new capture holds the fix');
});
