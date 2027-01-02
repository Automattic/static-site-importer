import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { captureIdentity, compareCells } from '../corpus.mjs';

const cell = (failures = [], verified = true) => ({ route: '/', width: 390, verified, pass: verified && !failures.length, scores: [{ state: 'default', profile: 'desktop', pass: !failures.length, failures }] });
test('corpus compares classes per state: regression, improvement, unmeasured', () => {
  const failed = cell(['text 12 chars !== source 20']);
  assert.deepEqual(compareCells([cell()], [failed]).regressions, ['/@390']);
  assert.deepEqual(compareCells([failed], [cell()]).improvements, ['/@390']);
  assert.deepEqual(compareCells([failed], [cell(['text 15 chars !== source 20'])]).regressions, []);
  assert.deepEqual(compareCells([failed], [cell(['text 15 chars !== source 20', 'text 18 chars !== source 30'])]).regressions, ['/@390']);
  assert.deepEqual(compareCells([cell()], [cell([], false)]), { regressions: ['/@390'], improvements: [], unmeasured: ['/@390'] });
  assert.deepEqual(compareCells([cell([], false)], [cell([], false)]), { regressions: [], improvements: [], unmeasured: ['/@390'] });
  assert.deepEqual(compareCells([cell()], []).regressions, ['/@390']);
  const unknown = cell(); unknown.pass = false; unknown.scores[0].pass = false;
  assert.deepEqual(compareCells([cell()], [unknown]).regressions, ['/@390']);
});

test('a corpus refutation confirm records reworks only that head and its matching captures', async (t) => {
  const { corpusNote, corpusRefutation } = await import('../corpus-check.mjs');
  const regressed = [{ site: 'legacy-demo', cells: ['/@390'] }];
  const comments = [{ body: 'unrelated' }, { body: corpusNote('a'.repeat(40), regressed, '/c/.baselines/t-r') }];
  assert.deepEqual(corpusRefutation(comments, 'a'.repeat(40)), regressed);
  assert.equal(corpusRefutation(comments, 'b'.repeat(40)), null);
  assert.equal(corpusRefutation([{ body: 'unrelated' }], 'a'.repeat(40)), null);

  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-note-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const measured = [regressed[0].site, 'unchanged-demo', 'missing-demo'].map((site) => {
    const capture = path.join(root, site, 'capture');
    fs.mkdirSync(capture, { recursive: true });
    fs.writeFileSync(path.join(capture, 'capture-receipt.json'), '{}');
    return { site, cells: ['/@390'], capture: captureIdentity(capture) };
  });
  const [changed, unchanged, missing] = measured;
  fs.writeFileSync(path.join(root, changed.site, 'capture', 'capture-receipt.json'), '{"recaptured":true}');
  fs.rmSync(path.join(root, missing.site), { recursive: true });
  const refusal = (sites) => [{ body: corpusNote('a'.repeat(40), sites, '/c/.baselines/t-r') }];
  assert.deepEqual(corpusRefutation(refusal(measured), 'a'.repeat(40), root), [unchanged, missing]);
  assert.equal(corpusRefutation(refusal([changed]), 'a'.repeat(40), root), null);
  assert.deepEqual(corpusRefutation(comments, 'a'.repeat(40), root), regressed);
  assert.deepEqual(corpusRefutation(refusal(measured), 'a'.repeat(40)), measured);
});

test('a confirmed head names each blocker it ran further past its limit once', async () => {
  const { warningsNote } = await import('../corpus-check.mjs');
  const css = { signature: 'e0097a4a7dd7', before: 1, after: 1, delta: 0, excess: { before: 1070.4, after: 1094.4 } };
  const other = { signature: '62da5af65317', before: 1, after: 1, delta: 0, excess: { before: 5, after: 9 } };
  const note = warningsNote('a'.repeat(40), 'https://example.com/', [css, other, { ...css }], [{ signature: 'e0097a4a7dd7', check: 'theme_css_weight', subject: 'theme_css_weight' }]);
  assert.deepEqual(note.split('\n').filter((line) => line.startsWith('- ')), [
    '- theme_css_weight `e0097a4a7dd7`: 1 occurrence, 1070.4 -> 1094.4 past the limit',
    '- `62da5af65317`: 1 occurrence, 5 -> 9 past the limit',
  ]);
});

test('a corpus replay posts failure for regressions, error when unmeasured, success otherwise', async () => {
  const { corpusStatus } = await import('../corpus-check.mjs');
  const sites = ['agency', 'bizcasual'];
  assert.deepEqual(corpusStatus({ failing: [{ corpus: [{ site: 'bizcasual', cells: ['/@390', '/@768'] }] }], reasons: [] }, sites), { state: 'failure', description: 'worse on bizcasual (2)' });
  assert.equal(corpusStatus({ failing: [], reasons: ['corpus replay could not measure: x'] }, sites).state, 'error');
  assert.deepEqual(corpusStatus({ failing: [], reasons: [] }, sites), { state: 'success', description: 'no regression on 2 corpus sites' });
  assert.deepEqual(corpusStatus({ failing: [], reasons: [] }, []), { state: 'error', description: 'No corpus sites were measured.' });
});

test('an unmeasured corpus replay leaves the pull request pending, not failed', async () => {
  const { prHealth } = await import('../lib.mjs');
  const status = (context, state) => ({ context, state });
  for (const [check, failed, pending] of [
    [status('import-loop/corpus', 'ERROR'), [], ['import-loop/corpus']],
    [status('import-loop/corpus', 'FAILURE'), ['import-loop/corpus'], []],
    [status('ci/other', 'ERROR'), ['ci/other'], []],
  ]) {
    const health = prHealth({ statusCheckRollup: [check] });
    assert.deepEqual([health.failed.map((c) => c.name), health.pending], [failed, pending]);
  }
});

test('A pull request is replayed only when it changes a candidate path', async () => {
  const { touchesCandidate } = await import('../corpus-pr.mjs');
  const { readFileSync } = await import('node:fs');
  const importer = JSON.parse(readFileSync(new URL('../repos.json', import.meta.url), 'utf8'))['static-site-importer'].candidate.paths;
  for (const [files, replayed] of [
    [[{ path: 'lab/import-loop/editor.mjs' }], false], // SSI#3282: a check change, measured as noise
    [[{ path: 'includes/class-importer.php' }, { path: 'tests/x.php' }], true],
    [[{ path: 'static-site-importer.php' }], true],
    [[{ path: 'composer.json' }], true],
    [[{ path: 'composer.lock' }], true],
    [[{ path: 'includes-extra/x.php' }], false],
  ]) assert.equal(touchesCandidate(files, importer), replayed);
});

// SSI#3297: a fixture replay of corpusCheck with a recorded trunk baseline, the
// runner answering each corpus.mjs call from a queue of replay reports.
async function fixtureCheck(replays) {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { corpusCheck } = await import('../corpus-check.mjs');
  const { corpusStatus } = await import('../corpus-check.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-check-'));
  const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk/php-transformer', reimport: { ssi_zip: '' } };
  const baseline = path.join(root, '.baselines', `${'t'.repeat(12)}-v1.0.0`);
  fs.mkdirSync(baseline, { recursive: true });
  for (const site of ['agency', 'sdnunca']) fs.writeFileSync(path.join(baseline, `${site}.json`), '{}');
  fs.writeFileSync(path.join(baseline, '.recorded.json'), JSON.stringify({ unmeasured: [] }));
  const calls = [];
  const runCorpus = (mode, args) => { calls.push({ mode, blocksEngine: args[args.indexOf('--blocks-engine') + 1], sites: args[args.indexOf('--sites') + 1] }); return replays.shift(); };
  const verdict = { failing: [], reasons: [] };
  try {
    const { summary } = await corpusCheck({ corpus: root, triage, here: '/x', log: () => {}, runCorpus, heads: [{ verdict, key: 'pr', transformer: '/head/php-transformer' }] });
    return { status: corpusStatus(verdict, summary.sites), calls };
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
}
const report = (regressions) => ({ sites: [{ site: 'agency', regressions: [] }, { site: 'sdnunca', regressions }] });

test('a replay with no sites cannot pass on the strength of a recorded baseline', async () => {
  const { status } = await fixtureCheck([{ sites: [] }]);
  assert.deepEqual(status, { state: 'error', description: 'No corpus sites were measured.' });
});

test('a cell that regresses once and not on recheck is flaky, and the head passes', async () => {
  const { status, calls } = await fixtureCheck([report(['/@390']), { sites: [{ site: 'sdnunca', regressions: [] }] }, { sites: [{ site: 'sdnunca', regressions: [] }] }]);
  assert.deepEqual(status, { state: 'success', description: 'no regression on 2 corpus sites (1 flaky: sdnunca)' });
  // The recheck re-measures only the regressed site, on the head and on trunk.
  assert.deepEqual(calls.slice(1), [{ mode: 'replay', blocksEngine: '/head/php-transformer', sites: 'sdnunca' }, { mode: 'replay', blocksEngine: '/trunk/php-transformer', sites: 'sdnunca' }]);
});

test('a regression the head repeats while trunk stays put fails the head', async () => {
  const { status } = await fixtureCheck([report(['/@390']), { sites: [{ site: 'sdnunca', regressions: ['/@390'] }] }, { sites: [{ site: 'sdnunca', regressions: [] }] }]);
  assert.deepEqual(status, { state: 'failure', description: 'worse on sdnunca (1)' });
});

test('a regression trunk also shows on recheck is pre-existing on trunk, not flaky', async () => {
  const { status } = await fixtureCheck([report(['/@390', '/@768']), { sites: [{ site: 'sdnunca', regressions: ['/@390', '/@768'] }] }, { sites: [{ site: 'sdnunca', regressions: ['/@768'] }] }]);
  assert.deepEqual(status, { state: 'failure', description: 'worse on sdnunca (1) (1 pre-existing on trunk: sdnunca)' });
});

test('a cell that flips and one trunk shows too are both counted, and neither fails the head', async () => {
  const { status } = await fixtureCheck([report(['/@390', '/@768']), { sites: [{ site: 'sdnunca', regressions: ['/@768'] }] }, { sites: [{ site: 'sdnunca', regressions: ['/@768'] }] }]);
  assert.deepEqual(status, { state: 'success', description: 'no regression on 2 corpus sites (1 flaky: sdnunca; 1 pre-existing on trunk: sdnunca)' });
});

test('a baseline that measures no site errors every head and is announced once, with the reason', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { corpusCheck } = await import('../corpus-check.mjs');
  const { corpusStatus } = await import('../corpus-check.mjs');
  const { baselineDownNotice } = await import('../corpus-pr.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-down-'));
  const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk/php-transformer', reimport: { ssi_zip: '' } };
  const why = 'agency: capture_producer_missing: agency/capture/capture-receipt.json records no producer';
  const verdict = { failing: [], reasons: [] };
  try {
    const { summary } = await corpusCheck({ corpus: root, triage, here: '/x', log: () => {}, runCorpus: () => ({ sites: [{ site: 'agency', unmeasured: [why.slice('agency: '.length)] }] }), heads: [{ verdict, key: 'pr', transformer: '/head/php-transformer' }] });
    assert.deepEqual(corpusStatus(verdict, summary.sites), { state: 'error', description: `the corpus has no measured baseline at ${'t'.repeat(12)}-v1.0.0` });
    const notice = baselineDownNotice(summary);
    assert.equal(notice.title, 'Import loop corpus gate is down');
    assert.ok(notice.body.includes(why), notice.body);
    assert.equal(baselineDownNotice(summary), null);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

function releaseRepo(t) {
  const clone = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-release-'));
  t.after(() => fs.rmSync(clone, { recursive: true, force: true }));
  const git = (...args) => execFileSync('git', ['-C', clone, ...args], { encoding: 'utf8' }).trim();
  git('init', '-qb', 'trunk');
  git('config', 'user.name', 'Corpus fixture');
  git('config', 'user.email', 'corpus@example.test');
  git('config', 'commit.gpgsign', 'false');
  const commit = (file, value) => {
    fs.mkdirSync(path.dirname(path.join(clone, file)), { recursive: true });
    fs.writeFileSync(path.join(clone, file), value);
    git('add', file);
    git('commit', '-qm', value);
    return git('rev-parse', 'HEAD');
  };
  return { clone, git, commit };
}

test('corpus-pr selects the newest open release request from the last 50 trunk commits', async (t) => {
  const { selectReleaseRequest, CONTEXT } = await import('../corpus-pr.mjs');
  const { clone, git, commit } = releaseRepo(t);
  const outsideWindow = commit('README', 'old');
  for (let i = 0; i < 46; i++) commit('README', `filler ${i}`);
  const older = commit('README', 'older');
  const newer = commit('README', 'newer');
  const finished = commit('README', 'finished');
  const trunk = commit('README', 'ordinary');
  git('switch', '-qc', 'off-trunk');
  const offTrunk = commit('README', 'not on trunk');
  const requested = { context: CONTEXT, state: 'pending', description: 'release: measure this commit' };
  for (const [open, expected] of [
    [[[older, [requested]], [newer, [{ ...requested, context: 'other' }, requested]]], [newer, older]],
    [[[older, [requested]]], [older]],
    [[], []],
  ]) {
    const statuses = new Map([
      [outsideWindow, [requested]], [offTrunk, [requested]],
      [finished, [{ ...requested, state: 'success' }, requested]],
      [trunk, [{ ...requested, description: 'replaying the frozen capture corpus' }, requested]],
      ...open,
    ]);
    const [winner, ...superseded] = expected;
    const read = [], posted = [];
    const selected = selectReleaseRequest(clone, trunk, (sha) => { read.push(sha); return statuses.get(sha) || []; }, (...status) => posted.push(status));
    assert.equal(selected, winner);
    assert.deepEqual(posted, superseded.map((sha) => [sha, 'error', 'superseded by a newer release request']));
    assert.equal(read.length, 50);
    assert.equal(read[0], trunk);
    assert.ok(!read.includes(offTrunk) && !read.includes(outsideWindow));
  }
});

test('corpus-pr splits the release and pull request cadences', async (t) => {
  const { runCorpusPr, CONTEXT } = await import('../corpus-pr.mjs');
  const { clone, commit, git } = releaseRepo(t);
  const superseded = commit('README', 'superseded release');
  git('tag', 'php-transformer-v1.0.0');
  git('remote', 'add', 'origin', clone);
  const older = commit('README', 'older release');
  const trunk = commit('README', 'new release');
  const docs = commit('README', 'docs pull request');
  const repo = { github: 'Automattic/blocks-engine', branch: 'trunk', candidate: { slot: 'transformer', paths: ['php-transformer'] } };
  for (const [measure, requests, extraArgs, expected] of [
    ['releases', true, ['--budget-minutes=0'], ['setup', 'scan', 'supersede', 'prepare']],
    ['releases', true, ['--budget-minutes=0', '--dry-run'], ['setup', 'scan', 'prepare']],
    ['releases', true, [], ['setup', 'scan', 'supersede', 'prepare', 'release-pending', 'release-success']],
    ['releases', false, [], ['setup', 'scan']],
    ['pull-requests', true, [], ['setup', 'list', 'pr-status', 'pr-status', 'pr-status', 'pr-status', 'pr-status', 'docs-success']],
    ['pull-requests', 'arriving', [], ['setup', 'list', 'pr-status', 'pr-status', 'pr-status', 'pr-status', 'pr-status']],
    ['unknown', true, [], []],
  ]) {
    const calls = [];
    let docsReads = 0;
    const setup = () => {
      calls.push('setup');
      return {
        repos: { 'blocks-engine': repo }, trunk, clone: () => clone,
        tip: () => { assert.equal(measure, 'pull-requests'); return trunk; },
        work: clone, claims: { hold: (dir) => dir },
        prepare: (replayOut, { withTrunk }) => {
          assert.equal(withTrunk, measure === 'pull-requests');
          calls.push('prepare');
          const zip = path.join(replayOut, 'static-site-importer.zip');
          fs.writeFileSync(zip, 'test importer zip');
          return { release: 'v1.0.0', triage: { reimport: { ssi_zip: zip } } };
        },
      };
    };
    const github = (...args) => {
      if (args[0] === 'pr') {
        calls.push('list');
        return JSON.stringify([trunk, older, superseded, docs].map((headRefOid) => ({ headRefOid, url: headRefOid, files: [], author: { login: 'github-actions[bot]' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' } })));
      }
      if (args[1].includes('/commits/')) {
        const sha = args[1].split('/')[4];
        if (measure === 'pull-requests') calls.push('pr-status');
        else if (sha === trunk) calls.push('scan');
        if (sha === superseded) return JSON.stringify([{ context: CONTEXT, state: 'error', description: 'superseded by a newer release request' }]);
        const requested = sha === docs ? ++docsReads > 1 && requests === 'arriving' : Boolean(requests);
        return JSON.stringify(requested ? [{ context: CONTEXT, state: 'pending', description: 'release: measure' }] : []);
      }
      if (measure === 'pull-requests') {
        assert.equal(args[1], `repos/${repo.github}/statuses/${docs}`);
        assert.ok(args.includes('state=success'));
        calls.push('docs-success');
        return;
      }
      if (args[1] === `repos/${repo.github}/statuses/${older}`) {
        assert.ok(args.includes('description=superseded by a newer release request'));
        calls.push('supersede');
      } else {
        assert.equal(args[1], `repos/${repo.github}/statuses/${trunk}`);
        if (args.includes('state=pending')) {
          assert.ok(args.some((arg) => arg.startsWith('description=release:')));
          calls.push('release-pending');
        } else {
          assert.ok(args.includes('state=success'));
          assert.ok(args.includes('description=changes no transformer path; nothing to replay'));
          calls.push('release-success');
        }
      }
    };
    const run = () => runCorpusPr(['--corpus', clone, '--runs', clone, '--measure', measure, ...extraArgs], { setup, github, allowlist: ['github-actions[bot]'] });
    if (measure === 'unknown') await assert.rejects(run, /--measure must be releases or pull-requests/);
    else {
      const result = await run();
      assert.equal(result.pending, measure === 'releases' && requests ? 1 : 0);
      assert.deepEqual(result.measured.map(({ state }) => state), expected.includes('release-success') ? ['success'] : []);
      assert.equal(result.deferred.length, result.pending - result.measured.length);
      assert.ok(!fs.readdirSync(clone).some((name) => name.startsWith('replay-')));
    }
    assert.deepEqual(calls, expected, measure);
  }
});

test('a release compares with its latest ancestor release, also on recheck after trunk advances', async (t) => {
  const { prepareReleaseHead } = await import('../corpus-pr.mjs');
  const { prepareCorpusCheck, corpusStatus } = await import('../corpus-check.mjs');
  const { clone, commit, git } = releaseRepo(t);
  const file = 'php-transformer/example.php';
  commit(file, 'first release');
  git('tag', 'php-transformer-v1.9.0');
  const base = commit(file, 'last release');
  git('tag', '-am', 'Last release', 'php-transformer-v1.10.0');
  const docs = commit('README', 'docs only');
  const candidate = commit(file, 'requested change');
  const trunk = commit(file, 'later change');
  git('tag', 'php-transformer-v1.11.0');
  git('switch', '-qc', 'off-trunk', base);
  commit(file, 'not on trunk');
  git('tag', 'php-transformer-v1.12.0');
  const repo = { github: 'Automattic/blocks-engine', candidate: { paths: ['php-transformer'] } };
  const triage = { trunk, bases: { 'static-site-importer': 'v2.0.0' }, transformer: '/trunk/php-transformer', reimport: { ssi_zip: '/importer.zip' } };
  const work = path.join(clone, 'work');
  const scratch = path.join(work, 'replay');
  const claims = { hold: (dir) => dir };
  for (const [sha, expectedChange] of [[base, false], [docs, false], [candidate, true], [trunk, false]]) {
    const head = { repo, pr: { headRefOid: sha }, key: sha, releaseRequest: true, verdict: { failing: [], reasons: [] } };
    const releaseTriage = prepareReleaseHead(head, { clone, work, claims, triage, scratch });
    assert.equal(Boolean(releaseTriage), expectedChange);
    if (!releaseTriage) continue;
    assert.equal(releaseTriage.trunk, base);
    assert.equal(releaseTriage.bases, triage.bases);
    assert.equal(releaseTriage.reimport, triage.reimport);
    const corpus = path.join(clone, 'corpus');
    fs.mkdirSync(corpus);
    const summary = { heads: [] }, calls = [];
    const check = prepareCorpusCheck({ corpus, sites: 'agency', triage: releaseTriage, summary, log: () => {}, runCorpus: (mode, args) => {
      const source = fs.readFileSync(path.join(args[args.indexOf('--blocks-engine') + 1], 'example.php'), 'utf8');
      calls.push([mode, source]);
      if (mode === 'record') {
        const dir = args[args.indexOf('--baseline') + 1];
        fs.mkdirSync(dir, { recursive: true });
        fs.writeFileSync(path.join(dir, 'agency.json'), '{}');
      }
      return { sites: [{ site: 'agency', regressions: mode === 'record' ? [] : source === 'last release' ? ['/@768'] : ['/@390', '/@768'] }] };
    } });
    await check([head], 1);
    assert.deepEqual(calls, [['record', 'last release'], ['replay', 'requested change'], ['replay', 'requested change'], ['replay', 'last release']]);
    assert.deepEqual(corpusStatus(head.verdict, summary.sites, 'the last release'), { state: 'failure', description: 'worse on agency (1) (1 pre-existing on the last release: agency)' });
  }
});

test('release reuse requires the same shipped code, coverage and a green chain to the last release', async (t) => {
  const { corpusMeasurements } = await import('../corpus-measurements.mjs');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-measurements-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const tree = (name, code, testCode = '', version = '1.0.0') => {
    const dir = path.join(root, name);
    fs.mkdirSync(path.join(dir, 'src', 'tests'), { recursive: true });
    fs.mkdirSync(path.join(dir, 'resources'));
    for (const [file, text] of Object.entries({ 'src/code.php': code, 'src/tests/test.php': testCode, 'VERSION': version, 'php-transformer.php': ` * Version: ${version}\n`, 'composer.json': '{}' })) fs.writeFileSync(path.join(dir, file), text);
    return dir;
  };
  const base = tree('base', 'a'), trunk = tree('trunk', 'b'), measured = tree('measured', 'c');
  const different = tree('different', 'd'), testsOnly = tree('tests-only', 'c', 'changed');
  const versionOnly = tree('version-only', 'c', '', '1.0.1');
  const zip = (name, code, { version = '1.0.0', pin = '1.0.0', otherPin = '1.0.0', change = '' } = {}) => {
    const dir = path.join(root, name), plugin = path.join(dir, 'static-site-importer');
    const php = 'automattic/blocks-engine-php-transformer', figma = 'automattic/blocks-engine-figma-transformer';
    const rootPackage = 'chubes4/static-site-importer';
    const other = 'vendor-name/other-package';
    const packages = [{ name: php, version: pin }, { name: figma, version: pin }, { name: other, version: otherPin }];
    const suffix = pin === '1.0.0' ? 'a'.repeat(32) : 'b'.repeat(32);
    const archive = { name: figma, version: pin, source: { reference: suffix }, dist: {
      url: `https://github.com/Automattic/blocks-engine/archive/refs/tags/figma-transformer-v${pin}.zip`, reference: suffix,
    } };
    const installed = (key, version, indent = '        ', fields = '') => `${indent}'${key}' => array(\n${fields}${indent}    'version' => '${version}',\n${indent}    'reference' => 'ref-${version}',\n${indent}),\n`;
    const files = {
      'static-site-importer.php': ` * Version: ${version}\n${code}`,
      'composer.json': JSON.stringify({ name: rootPackage, require: { [figma]: pin }, repositories: [{ type: 'package', package: archive }] }),
      'composer.lock': JSON.stringify({ 'content-hash': suffix, packages, 'packages-dev': [] }),
      'vendor/autoload.php': `<?php\nreturn ComposerAutoloaderInit${suffix}::getLoader();\n`,
      'vendor/composer/installed.json': JSON.stringify({ packages, 'dev': false }),
      'vendor/composer/installed.php': `<?php return array(\n${installed('root', version, '    ', `        'name' => '${rootPackage}',\n`)}    'versions' => array(\n${installed(php, pin)}${installed(figma, pin)}${installed(rootPackage, version)}${installed(other, otherPin)}    ),\n);\n`,
      'vendor/composer/autoload_classmap.php': `<?php\nreturn array(\n    'LegacyFigma' => $vendorDir . '/${figma}/figma-transformer/${pin}.php',\n    'Other' => $vendorDir . '/${other}/src.php',\n);\n`,
      'vendor/composer/autoload_static.php': `<?php\nclass ComposerStaticInit${suffix}\n    'Automattic\\\\BlocksEngine\\\\PhpTransformer\\\\Code${pin.replaceAll('.', '')}' => __DIR__ . '/engine-compat.php',\n`,
      'vendor/composer/autoload_psr4.php': `<?php\nreturn array(\n    'Automattic\\\\BlocksEngine\\\\FigmaTransformer\\\\' => array($vendorDir . '/${figma}/figma-transformer/${pin}'),\n);\n`,
      [`vendor/${figma}/php-transformer/src/code.php`]: `engine ${pin}`,
      [`vendor/${other}/src.php`]: 'same code for all pins',
      'assets/host-acceptance/manifest.json': JSON.stringify({ version, sha256: 'bundle digest', node: change || '>=22' }),
    };
    for (const [file, text] of Object.entries(files)) {
      const dest = path.join(plugin, file);
      fs.mkdirSync(path.dirname(dest), { recursive: true });
      fs.writeFileSync(dest, text);
    }
    const file = path.join(dir, 'importer.zip');
    execFileSync('zip', ['-qr', file, 'static-site-importer'], { cwd: dir });
    return { reimport: { ssi_zip: file }, wordpress: '6.9' };
  };
  const importer = zip('ssi', 'a'), otherImporter = zip('other-ssi', 'b'), bumpedImporter = zip('bumped-ssi', 'a', { version: '1.0.1' });
  const bumpedEngine = zip('bumped-engine', 'a', { pin: '1.0.1' });
  const bumpedVendor = zip('bumped-vendor', 'a', { otherPin: '1.0.1' });
  const changedManifest = zip('changed-manifest', 'a', { change: '>=24' });
  const pr = 'https://github.com/Automattic/blocks-engine/pull/42';
  const releases = ['agency', 'bizcasual'];
  for (const [name, engine, ssi, baseline, covered, state, expected] of [
    ['same code', measured, importer, base, releases, 'green', true],
    ['one shipped byte differs', different, importer, base, releases, 'green', false],
    ['only a test file differs', testsOnly, importer, base, releases, 'green', true],
    ['only the engine pin moved', measured, bumpedEngine, base, releases, 'green', true],
    ['only version text differs', versionOnly, bumpedImporter, base, releases, 'green', true],
    ['another vendored package moved', measured, bumpedVendor, base, releases, 'green', false],
    ['host acceptance requirement changed', measured, changedManifest, base, releases, 'green', false],
    ['importer differs', measured, otherImporter, base, releases, 'green', false],
    ['site missing', measured, importer, base, ['agency'], 'green', false],
    ['baseline disconnected', measured, importer, different, releases, 'green', false],
    ['red record', measured, importer, base, releases, 'red', false],
    ['flaky record', measured, importer, base, releases, 'flaky', false],
    ['unreadable records', measured, importer, base, releases, 'corrupt', false],
    ['missing records', measured, importer, base, releases, 'missing', false],
  ]) await t.test(name, () => {
    const corpus = fs.mkdtempSync(path.join(root, 'corpus-'));
    const records = corpusMeasurements({ corpus, sites: releases.join(','), replayOut: root });
    const record = (transformer, base, sites, state) => records.recordReplay({ transformer, key: pr }, { ...importer, transformer: base },
      { metrics: sites.map((site) => ({ site })), flaky: state === 'flaky' ? [sites[0]] : [] }, sites, { state: state === 'red' ? 'failure' : 'success' });
    if (state !== 'missing') {
      record(trunk, base, releases, 'green');
      record(measured, trunk, covered, 'green');
      if (state === 'red' || state === 'flaky') record(measured, trunk, covered, state);
      if (state === 'corrupt') fs.writeFileSync(path.join(corpus, '.pr-measurements-v1.json'), '{');
    }
    assert.deepEqual(records.releaseStatus({ transformer: engine }, { ...ssi, transformer: baseline }),
      expected ? { state: 'success', description: 'same code as measured for Automattic/blocks-engine#42' } : undefined);
  });
});

test('corpus-pr runs solo heads alone and never jumps the queue', async () => {
  const { admitHeads, orderPending } = await import('../corpus-pr.mjs');
  const repo = { github: 'Automattic/blocks-engine' };
  const shipping = { repo, pr: { headRefOid: 'shipping' } };
  const other = { repo, pr: { headRefOid: 'other' } };
  const request = { repo, pr: { headRefOid: 'release' }, releaseRequest: true };
  const releaseQueue = orderPending([shipping, other, request], [{ repo: repo.github, head: 'shipping' }]);
  assert.deepEqual(releaseQueue, [request, shipping, other]);
  const minutes = (n) => n * 60_000;
  const client = { client: true }, transformer = {}, importer = {};
  for (const [queue, budget, started, firstDeferred, releaseAfter] of [
    [[client, transformer], 66, [], 0, 0],
    [[client, transformer], 66, [[client]], 1, 1],
    [[transformer, client, importer], 66, [[transformer], [client], [importer]], 3],
    [[client, transformer], 5, [], 0],
    [releaseQueue, 29, [], 0],
    [releaseQueue, 59, [[request]], 1],
    [releaseQueue, 60, [[request], [shipping, other]], 3],
  ]) {
    let clock = 0;
    const calls = [];
    const deferred = await admitHeads(queue, {
      deadline: minutes(budget), productMs: minutes(30), concurrency: 2, now: () => clock,
      measureClient: async (head) => { if (calls.length === releaseAfter) return false; calls.push([head]); clock += minutes(6); },
      measureProduct: async (heads) => { if (calls.length === releaseAfter) return false; calls.push(heads); clock += minutes(30); },
    });
    assert.deepEqual(calls, started);
    assert.deepEqual(deferred, queue.slice(firstDeferred));
  }
});

test('corpus-pr selects only eligible open heads', async (t) => {
  const { runCorpusPr, CONTEXT } = await import('../corpus-pr.mjs');
  const { clone, commit } = releaseRepo(t);
  const head = commit('includes/example.php', 'head'), child = commit('README', 'descendant');
  const repo = { github: 'Automattic/static-site-importer', branch: 'main', candidate: { slot: 'importer', paths: ['includes'] } };
  const pr = { number: 1, headRefOid: head, baseRefName: 'main', state: 'OPEN', url: 'pr1', author: { login: 'fixture' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' } };
  for (const [name, file, draft, state, descendant, named, queued, posted] of [
    ['tools only', 'lab/import-loop/corpus-pr.mjs', false, '', '', false, 0, 'success'],
    ['final success', 'lab/import-loop/corpus-pr.mjs', false, 'success', '', false, 0, undefined],
    ['final failure', 'lab/import-loop/corpus-pr.mjs', false, 'failure', '', false, 0, undefined],
    ['draft', 'includes/a.php', true, '', '', false, 0, undefined],
    ['covered by a verdict', 'includes/a.php', false, '', 'success', false, 0, undefined],
    ['covered by a replay', 'includes/a.php', false, '', 'pending', false, 0, undefined],
    ['named draft with a verdict', 'includes/a.php', true, 'success', '', true, 1, 'pending,error'],
  ]) {
    const first = { ...pr, isDraft: draft, files: [{ path: file }] };
    const posts = [];
    if (named) fs.mkdirSync(path.join(clone, 'heads', `static-site-importer-1-${head.slice(0, 8)}-own-on-${head.slice(0, 8)}`), { recursive: true });
    const result = await runCorpusPr(['--corpus', clone, '--runs', clone, '--measure', 'pull-requests', ...(named ? [`--pr=${repo.github}#1`] : ['--max=0'])], {
      allowlist: ['fixture'], watch: (_pr, stopped) => {
        const controller = new AbortController();
        const timer = setImmediate(() => { controller.abort(); stopped('pull request closed'); });
        return { signal: controller.signal, close: () => clearImmediate(timer) };
      },
      setup: () => ({ repos: { 'static-site-importer': repo }, trunk: head, clone: () => clone, tip: () => head, work: clone,
        claims: { hold: (dir) => dir }, prepare: (out) => ({ release: 'v1', triage: { trunk: head, bases: { 'static-site-importer': 'v1' }, transformer: clone, reimport: { ssi_zip: path.join(out, 'zip') } } }) }),
      github: (cmd, endpoint, ...args) => {
        if (cmd === 'pr') return JSON.stringify(named ? first : [first, ...(descendant ? [{ ...pr, number: 2, headRefOid: child, isDraft: true }] : [])]);
        if (endpoint.includes('/statuses?')) {
          const prior = endpoint.includes(head) ? state : descendant;
          return JSON.stringify(prior ? [{ context: CONTEXT, state: prior, description: prior === 'pending' ? 'replaying the frozen capture corpus' : 'verdict' }] : []);
        }
        if (endpoint.includes('/commits/')) return '{"commit":{"committer":{"date":"2026-01-01T00:00:00Z"}}}';
        posts.push(args);
      },
    });
    assert.equal(result.pending, queued, name);
    assert.deepEqual(posts.map((args) => args.find((arg) => arg.startsWith('state='))), posted ? posted.split(',').map((state) => `state=${state}`) : [], name);
    if (posted === 'success') assert.ok(posts[0].some((arg) => arg.startsWith('description=nothing to replay:')), name);
  }
});

test('corpus-pr clears obsolete replays without recording a verdict, including heads sharing a baseline run', async (t) => {
  const { runCorpusPr, watchReplay } = await import('../corpus-pr.mjs');
  const { headDir } = await import('../lib.mjs');
  const { once } = await import('node:events');
  const { clone, commit, git } = releaseRepo(t);
  const trunk = commit('README', 'trunk');
  const name = 'blocks-engine', repo = { github: 'Automattic/blocks-engine', branch: 'trunk', candidate: { slot: 'transformer', paths: ['php-transformer'] } };
  // Real package fingerprints, so a green verdict would be reusable (#4903).
  const engine = (dir, version) => {
    for (const sub of ['src', 'resources']) fs.mkdirSync(path.join(dir, sub), { recursive: true });
    for (const file of ['php-transformer.php', 'composer.json', 'VERSION', 'src/code.php']) fs.writeFileSync(path.join(dir, file), version);
    return dir;
  };
  const transformer = engine(path.join(clone, 'base'), 'base');
  const autoload = path.join(clone, 'static-site-importer/vendor/composer');
  fs.mkdirSync(autoload, { recursive: true });
  for (const file of ['autoload_classmap.php', 'autoload_static.php']) fs.writeFileSync(path.join(autoload, file), '<?php\n');
  const file = 'php-transformer/src/code.php';
  const prs = [1, 2].map((number) => {
    git('switch', '-qc', `pr-${number}`, trunk);
    return { number, headRefOid: commit(file, `head ${number}`), url: `https://github.com/${repo.github}/pull/${number}`,
      files: [{ path: file }], author: { login: 'fixture' }, isCrossRepository: false, headRepositoryOwner: { login: 'Automattic' } };
  });
  for (const [state, newHead, reason, keepFirst] of [
    ['OPEN', false, ''],
    ['MERGED', false, 'pull request merged'],
    ['CLOSED', false, 'pull request closed'],
    ['OPEN', true, 'pull request head changed'],
    ['CLOSED', false, 'pull request closed', true],
  ]) await t.test(keepFirst ? 'only the live peer stores a measurement' : reason || 'live heads store measurements', async () => {
    const obsolete = (pr) => Boolean(reason) && !(keepFirst && pr.number === 1);
    const work = fs.mkdtempSync(path.join(clone, 'work-'));
    const dirs = prs.map((pr) => engine(path.join(headDir({ repo: name }, pr, { base: trunk, work }), 'php-transformer'), pr.url));
    const posts = [], calls = [];
    let changed = false;
    const result = await runCorpusPr(['--corpus', work, '--runs', work, '--measure', 'pull-requests', '--sites', 'agency'], {
      allowlist: ['fixture'],
      setup: () => ({ repos: { [name]: repo }, trunk, clone: () => clone, tip: () => trunk, work, claims: { hold: (dir) => dir },
        prepare: (out) => {
          const zip = path.join(out, 'ssi.zip');
          execFileSync('zip', ['-qr', zip, 'static-site-importer'], { cwd: clone });
          return { release: 'v1', triage: { trunk, bases: { 'static-site-importer': 'v1' }, transformer, reimport: { ssi_zip: zip } } };
        } }),
      github: (cmd, endpoint, ...args) => {
        if (cmd === 'pr') return JSON.stringify(prs);
        if (endpoint.includes('/statuses?')) return '[]';
        if (endpoint.includes('/commits/')) return '{"commit":{"committer":{"date":"2026-01-01T00:00:00Z"}}}';
        posts.push([endpoint.split('/').at(-1), args[1], args[5]]);
      },
      watch: (pr, stopped) => watchReplay(pr, stopped, { interval: 1, read: () => changed && obsolete(pr)
        ? { state, headRefOid: newHead ? trunk : pr.headRefOid } : { state: 'OPEN', headRefOid: pr.headRefOid } }),
      runCorpus: async (mode, args, signal) => {
        const dir = args[args.indexOf('--blocks-engine') + 1];
        calls.push([mode, dir]);
        if (mode === 'record') {
          const baseline = args[args.indexOf('--baseline') + 1];
          fs.mkdirSync(baseline, { recursive: true });
          fs.writeFileSync(path.join(baseline, 'agency.json'), '{}');
        } else if (reason && dir === dirs[1]) {
          // The first replay returns a clean outcome before the watcher polls;
          // the second is still running when the PR state changes.
          changed = true;
          await once(signal, 'abort', { signal: AbortSignal.timeout(1000) });
        }
        return { sites: [{ site: 'agency', metrics: {} }] };
      },
    });
    assert.deepEqual(calls, [['record', transformer], ...dirs.map((dir) => ['replay', dir])]);
    const measurements = path.join(work, '.pr-measurements-v1.json');
    const live = prs.filter((pr) => !obsolete(pr)).map(({ url }) => url);
    if (!live.length) assert.equal(fs.existsSync(measurements), false);
    else assert.deepEqual(JSON.parse(fs.readFileSync(measurements, 'utf8')).map(({ pr }) => pr), live);
    for (const pr of prs) {
      assert.deepEqual(posts.filter(([sha]) => sha === pr.headRefOid).map(([, status, note]) => [status, note]), [
        ['state=pending', 'description=replaying the frozen capture corpus'],
        obsolete(pr) ? ['state=error', `description=replay stopped: ${reason}`] : ['state=success', 'description=no regression on 1 corpus sites'],
      ]);
    }
    assert.equal(result.corpus.heads.length, reason ? 1 : 2); // Even a clean outcome is discarded at publication if obsolete.
  });
});

// SSI#3657: a head a loop confirm is waiting to ship is replayed first, even
// when others have waited longer. The rest go longest waiting first (SSI#4046).
test('corpus-pr replays a head a confirm is shipping first, then the longest waiting', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { orderPending } = await import('../corpus-pr.mjs');
  const { clearLandings, recordLandings, waitingLandings } = await import('../lib.mjs');
  const head = (github, sha, waitingSince) => ({ repo: { github }, pr: { url: `https://github.com/${github}/pull/${sha}`, headRefOid: sha.repeat(40) }, waitingSince });
  const pending = [
    head('Automattic/blocks-engine', 'a', '2026-01-03T00:00:00Z'),
    head('Automattic/static-site-importer', 'b', '2026-01-01T00:00:00Z'),
    head('Automattic/blocks-engine', 'c', '2026-01-02T00:00:00Z'),
  ];
  const order = (landings) => orderPending(pending, landings).map((h) => h.pr.headRefOid[0]);
  assert.deepEqual(order([]), ['b', 'c', 'a']);
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-landings-'));
  try {
    assert.deepEqual(waitingLandings(runs), []);
    const records = recordLandings(runs, [{ repo: 'Automattic/blocks-engine', pr: pending[0].pr.url, head: 'a'.repeat(40) }]);
    // Another repository's head with the same SHA is not the one ship waits on.
    fs.writeFileSync(path.join(runs, 'landings', 'other.json'), JSON.stringify({ repo: 'Automattic/other', head: 'c'.repeat(40), recorded_at: new Date().toISOString() }));
    // A record older than any ship is stale.
    fs.writeFileSync(path.join(runs, 'landings', 'stale.json'), JSON.stringify({ repo: 'Automattic/blocks-engine', head: 'c'.repeat(40), recorded_at: '2020-01-01T00:00:00Z' }));
    const landings = waitingLandings(runs);
    assert.deepEqual(order(landings), ['a', 'b', 'c']);
    clearLandings(records);
    assert.deepEqual(order(waitingLandings(runs)), ['b', 'c', 'a']);
  } finally { fs.rmSync(runs, { recursive: true, force: true }); }
});

test('corpus-pr orders eligible heads by landing and waiting time, not draft status', async () => {
  const { orderPending } = await import('../corpus-pr.mjs');
  const head = (id, day, isDraft, tools = false) => ({
    repo: { github: tools ? 'Automattic/static-site-importer' : 'Automattic/blocks-engine' },
    pr: { headRefOid: id.repeat(40), isDraft }, tools,
    waitingSince: `2026-01-0${day}T00:00:00Z`,
  });
  const landing = head('a', 4, true);
  const ready = head('b', 3, false, true);
  const olderDraft = head('c', 1, true);
  const newerDraft = head('d', 2, true, true);
  const landings = [{ repo: landing.repo.github, head: landing.pr.headRefOid }];
  for (const { label, pending, expected } of [
    { label: 'a named draft landing goes first', pending: [olderDraft, ready, landing], expected: [landing, olderDraft, ready] },
    { label: 'a named draft keeps its wait time', pending: [newerDraft, ready, olderDraft], expected: [olderDraft, newerDraft, ready] },
  ]) {
    assert.deepEqual(orderPending(pending, landings).map(({ pr }) => pr.headRefOid), expected.map(({ pr }) => pr.headRefOid), label);
  }
});

// SSI#3657: heads replayed concurrently get the same verdicts, statuses and
// summary order as one after another, and trunk is rechecked once per site.
test('a concurrent corpus replay posts the same statuses as a serial one', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { corpusCheck, corpusStatus, prepareCorpusCheck } = await import('../corpus-check.mjs');
  const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk/php-transformer', reimport: { ssi_zip: '' } };
  // Each head's replays answer from its transformer: h1 regresses and repeats,
  // h2 flickers, h3 is clean, h4 regresses a cell trunk shows too.
  const answers = {
    '/h1': [['/@390'], ['/@390']], '/h2': [['/@390'], []], '/h3': [[]], '/h4': [['/@768'], ['/@768']], '/trunk/php-transformer': [['/@768']],
  };
  const run = async (concurrency, split = false) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-concurrent-'));
    const baseline = path.join(root, '.baselines', `${'t'.repeat(12)}-v1.0.0`);
    fs.mkdirSync(baseline, { recursive: true });
    for (const site of ['agency', 'sdnunca']) fs.writeFileSync(path.join(baseline, `${site}.json`), '{}');
    fs.writeFileSync(path.join(baseline, '.recorded.json'), JSON.stringify({ unmeasured: [] }));
    const seen = new Map(), calls = [];
    let active = 0, peak = 0;
    const runCorpus = async (mode, args) => {
      const be = args[args.indexOf('--blocks-engine') + 1];
      calls.push(be);
      const n = seen.get(be) || 0;
      seen.set(be, n + 1);
      active++; peak = Math.max(peak, active);
      await new Promise((resolve) => setTimeout(resolve, 5 * (5 - Number(be.slice(2)) || 1)));
      active--;
      const regressions = answers[be][Math.min(n, answers[be].length - 1)];
      return { sites: [{ site: 'agency', regressions: [] }, { site: 'sdnunca', regressions }].filter((s) => args.includes('agency,sdnunca') || s.site === 'sdnunca') };
    };
    const heads = ['/h1', '/h2', '/h3', '/h4'].map((t) => ({ verdict: { failing: [], reasons: [] }, key: t, transformer: t }));
    try {
      const options = { corpus: root, triage, here: '/x', log: () => {}, runCorpus };
      const summary = { status: 'checked', heads: [] };
      if (split) {
        const check = prepareCorpusCheck({ ...options, summary });
        await check(heads.slice(0, 2), concurrency);
        await check(heads.slice(2), concurrency);
      } else Object.assign(summary, (await corpusCheck({ ...options, heads, concurrency })).summary);
      return { statuses: heads.map((h) => corpusStatus(h.verdict, summary.sites)), order: summary.heads.map((h) => h.pr), trunk: calls.filter((c) => c.startsWith('/trunk')).length, peak };
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  };
  const serial = await run(1), concurrent = await run(2);
  assert.equal(serial.peak, 1);
  assert.equal(concurrent.peak, 2);
  assert.deepEqual(concurrent.statuses, serial.statuses);
  assert.deepEqual(concurrent.order, serial.order);
  assert.equal(concurrent.trunk, 1);
  assert.deepEqual(await run(2, true), concurrent, 'separate groups still share the trunk recheck');
  assert.deepEqual(serial.statuses.map((s) => s.state), ['failure', 'success', 'success', 'success']);
  assert.match(serial.statuses[3].description, /pre-existing on trunk: sdnunca/);
});

// SSI#4063: a regressed instruction count is measured once more on the head and
// once on its own base: trunk's transformer, or the importer sources the head
// was merged onto. It stands only when the head is worse than that base.
test('corpus instructions: a regression is rechecked against the head\'s own base', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { corpusCheck, corpusStatus } = await import('../corpus-check.mjs');
  const { metricRegressions } = await import('../corpus-metrics.mjs');
  const cell = 'import_instructions_per_page', old = '8.4.1 sha256:a', now = '8.4.2 sha256:b';
  const metrics = (count, php = now) => ({ import: { ms_per_page: 1, php, ...(count ? { instructions_per_page: count } : {}) } });
  const recounted = (label) => ({ baseline: label, measured: now, php: now });
  for (const [name, { base = 1000, head, importer, page = [], stored = metrics(1000), rerecords = true }, state, { calls, says } = {}] of [
    ['same count', { head: 1000 }, 'success', { calls: ['replay head'] }],
    ['transformer head, 5% more than trunk', { head: 1050 }, 'failure', { calls: ['replay head', 'replay head', 'replay base'] }],
    ['trunk counts as much today', { base: 1050, head: 1050 }, 'success', { says: /1 flaky: agency/ }],
    ['that, with a regressed page', { base: 1050, head: 1050, page: ['/@390'] }, 'failure', { says: /worse on agency \(1\)/ }],
    ['base goes uncounted', { base: 0, head: 1050 }, 'failure'],
    ['importer head, 5% more than its base', { head: 1050, importer: true }, 'failure', { calls: ['replay head', 'replay head', 'replay base'] }],
    ['importer head, its base is as slow', { base: 1050, head: 1050, importer: true }, 'success', { says: /1 flaky: agency/ }],
    ['baseline of another PHP build', { head: 1000, stored: metrics(2000, old) }, 'success', { calls: ['replay head', 'record base', 'replay head'] }],
    ['baseline without counts, slower head', { head: 1050, stored: metrics(0, null) }, 'failure', { calls: ['replay head', 'record base', 'replay head', 'replay head', 'replay base'] }],
    ['baseline that cannot be recorded again', { head: 1000, stored: metrics(2000, old), rerecords: false }, 'error', { says: /needs a rebaseline: agency/ }],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-instructions-'));
    try {
      const dir = path.join(root, '.baselines', `${'t'.repeat(12)}-v1.0.0`), file = path.join(dir, 'agency.json');
      fs.mkdirSync(dir, { recursive: true });
      fs.writeFileSync(file, JSON.stringify({ metrics: stored }));
      fs.writeFileSync(path.join(dir, '.recorded.json'), JSON.stringify({ unmeasured: [] }));
      const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk', reimport: { ssi_zip: '' } };
      const seen = [];
      const runCorpus = (mode, args) => {
        const side = args.includes('/head') ? 'head' : 'base', count = side === 'head' ? head : base;
        seen.push(`${mode} ${side}`);
        if (importer && mode === 'replay') assert.ok(args.includes(side === 'head' ? '--importer-source' : '/importer-base'), name);
        if (mode === 'record') { if (rerecords) fs.writeFileSync(file, JSON.stringify({ metrics: metrics(base) })); return { sites: [] }; }
        const before = JSON.parse(fs.readFileSync(file, 'utf8')).metrics, after = metrics(count);
        if (before.import.php !== now || !before.import.instructions_per_page) return { sites: [{ site: 'agency', rebaseline: recounted('old'), unmeasured: ['rebaseline'], metrics: after }] };
        return { sites: [{ site: 'agency', regressions: [...(side === 'head' ? page : []), ...metricRegressions(before, after)], metrics: after, baseline_metrics: before }] };
      };
      const verdict = { failing: [], reasons: [] };
      const { summary } = await corpusCheck({ corpus: root, triage, here: '/x', log: () => {}, runCorpus, heads: [{ verdict, key: 'pr', transformer: importer ? '/trunk' : '/head', ...(importer ? { importer: '/head', importerBase: '/importer-base' } : {}) }] });
      const status = corpusStatus(verdict, summary.sites);
      assert.equal(status.state, state, `${name}: ${status.description}`);
      if (calls) assert.deepEqual(seen, calls, name);
      if (says) assert.match(status.description, says, name);
      if (state === 'failure' && !page.length) assert.deepEqual(verdict.failing[0].corpus, [{ site: 'agency', cells: [cell] }], name);
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  }
});

// `studio.sh count`: PHP is started under perf as Studio starts it, and a
// machine that cannot count still imports, with the reason recorded.
test('studio.sh counts the PHP process of a WP-CLI command', { skip: process.platform !== 'linux' }, async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { spawnSync } = await import('node:child_process');
  const { siteImportTime } = await import('../performance.mjs');
  const receipt = '{"schema":"static-site-importer/import-cli-receipt/v1","response":{"artifact_run":{"progress":{"page_count":2},"phase_timings":{"compile_pages_seconds":0.1}}}}';
  const count = (lines) => `[ "$3" != -o ] && { echo '1,,instructions:u' >&2; exit; }; out=$4; while [ "$1" != -- ]; do shift; done; shift; status=0; COUNTED=1 "$@" || status=$?; printf '${lines}' > "$out"; exit $status`;
  for (const [name, { perf, fails }, expected] of [
    ['counted', { perf: count('300,,instructions:u,1,100.00,,\\n') }, { instructions: 300, instructions_per_page: 150, counted: '1' }],
    ['two kinds of core', { perf: count('300,,cpu_core/instructions:u/,1,60.00,,\\n100,,cpu_atom/instructions:u/,1,40.00,,\\n') }, { instructions: 400, instructions_per_page: 200, counted: '1' }],
    ['a failed import', { perf: count('300,,instructions:u,1,100.00,,\\n'), fails: '3' }, { instructions: 300, instructions_per_page: 150, counted: '1' }],
    ['a kernel that refuses', { perf: 'echo "<not supported>,,instructions:u" >&2' }, { unmeasured: /kernel\.perf_event_paranoid/, counted: '' }],
    ['no perf', { perf: 'exit 127' }, { unmeasured: /kernel\.perf_event_paranoid/, counted: '' }],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-count-'));
    try {
      const site = path.join(root, 'site'), records = path.join(site, '.studio-import'), bin = path.join(root, 'bin');
      fs.mkdirSync(records, { recursive: true });
      fs.mkdirSync(bin);
      fs.writeFileSync(path.join(bin, 'perf'), `#!/usr/bin/env bash\n${perf}\n`, { mode: 0o755 });
      // A Studio CLI that starts PHP with its own arguments and environment.
      fs.writeFileSync(path.join(root, 'wp.php'), `<?php if ( 'eval' === $argv[1] ) { eval( $argv[2] ); exit; } file_put_contents( '${records}/ran', json_encode( array( array_slice( $argv, 1 ), getenv( 'FROM_STUDIO' ), (string) getenv( 'COUNTED' ), getcwd() ) ) ); echo '${receipt}', PHP_EOL; exit( ${fails || 0} );`);
      fs.writeFileSync(path.join(root, 'studio'), `#!/usr/bin/env bash\ncd "\${2#--path=}"\nFROM_STUDIO='a b' php -d memory_limit=1G '${root}/wp.php' "\${@:3}"\n`, { mode: 0o755 });
      const run = spawnSync('bash', [new URL('../studio.sh', import.meta.url).pathname, 'count', path.join(records, 'instructions.json'), `--path=${site}`, 'static-site-importer', 'import', '--request=a b'], { encoding: 'utf8', env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, IMPORT_LOOP_STUDIO: path.join(root, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(root, 'home') } });
      assert.equal(run.status, Number(fails || 0), `${name}: ${run.stderr}`);
      const [argv, fromStudio, counted, cwd] = JSON.parse(fs.readFileSync(path.join(records, 'ran'), 'utf8'));
      assert.deepEqual([argv, fromStudio, counted, cwd], [['static-site-importer', 'import', '--request=a b'], 'a b', expected.counted, fs.realpathSync(site)], name);
      fs.writeFileSync(path.join(records, 'receipt.log'), run.stdout);
      const time = siteImportTime(site);
      assert.equal(time.instructions, expected.instructions, name);
      assert.equal(time.instructions_per_page, expected.instructions_per_page, name);
      if (expected.unmeasured) assert.match(time.instructions_unmeasured, expected.unmeasured, name);
      else assert.match(time.php, /^\d+\.\d+\.\S+ sha256:[0-9a-f]{12}$/, name);
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  }
});
