import test from 'node:test';
import assert from 'node:assert/strict';
import { compareCells } from '../corpus.mjs';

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

test('a corpus refutation confirm records reworks that head only', async () => {
  const { corpusNote, corpusRefutation } = await import('../corpus-check.mjs');
  const regressed = [{ site: 'bizcasual', cells: ['/@390'] }];
  const comments = [{ body: 'unrelated' }, { body: corpusNote('a'.repeat(40), regressed, '/c/.baselines/t-r') }];
  assert.deepEqual(corpusRefutation(comments, 'a'.repeat(40)), regressed);
  assert.equal(corpusRefutation(comments, 'b'.repeat(40)), null);
  assert.equal(corpusRefutation([{ body: 'unrelated' }], 'a'.repeat(40)), null);
});

test('a corpus replay posts failure for regressions, error when unmeasured, success otherwise', async () => {
  const { corpusStatus } = await import('../corpus-check.mjs');
  const sites = ['agency', 'bizcasual'];
  assert.deepEqual(corpusStatus({ failing: [{ corpus: [{ site: 'bizcasual', cells: ['/@390', '/@768'] }] }], reasons: [] }, sites), { state: 'failure', description: 'worse on bizcasual (2)' });
  assert.equal(corpusStatus({ failing: [], reasons: ['corpus replay could not measure: x'] }, sites).state, 'error');
  assert.deepEqual(corpusStatus({ failing: [], reasons: [] }, sites), { state: 'success', description: 'no regression on 2 corpus sites' });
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

// SSI#3557: a tools head starts only while its estimated wall time fits the
// budget; the estimate is the longest head measured so far in the run.
test('corpus-pr defers a head whose estimated wall time exceeds the remaining budget', async () => {
  const { admitHeads } = await import('../corpus-pr.mjs');
  let clock = 0;
  const started = [];
  const minutes = (n) => n * 60_000;
  const { measured, deferred } = await admitHeads(['a', 'b', 'c'], {
    deadline: minutes(100), defaultMs: minutes(40), now: () => clock,
    measure: async (head) => { started.push(head); clock += minutes(45); },
  });
  // a fits the 40-minute default; b fits a's 45 minutes (45 + 45 <= 100); c does not (90 + 45).
  assert.deepEqual(started, ['a', 'b']);
  assert.deepEqual(measured.map((m) => [m.head, m.seconds]), [['a', 2700], ['b', 2700]]);
  assert.deepEqual(deferred, ['c']);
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

// SSI#3657: heads replayed concurrently get the same verdicts, statuses and
// summary order as one after another, and trunk is rechecked once per site.
test('a concurrent corpus replay posts the same statuses as a serial one', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { corpusCheck, corpusStatus } = await import('../corpus-check.mjs');
  const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk/php-transformer', reimport: { ssi_zip: '' } };
  // Each head's replays answer from its transformer: h1 regresses and repeats,
  // h2 flickers, h3 is clean, h4 regresses a cell trunk shows too.
  const answers = {
    '/h1': [['/@390'], ['/@390']], '/h2': [['/@390'], []], '/h3': [[]], '/h4': [['/@768'], ['/@768']], '/trunk/php-transformer': [['/@768']],
  };
  const run = async (concurrency) => {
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
      const { summary } = await corpusCheck({ corpus: root, triage, here: '/x', log: () => {}, runCorpus, heads, concurrency });
      return { statuses: heads.map((h) => corpusStatus(h.verdict, summary.sites)), order: summary.heads.map((h) => h.pr), trunk: calls.filter((c) => c.startsWith('/trunk')).length, peak };
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  };
  const serial = await run(1), concurrent = await run(2);
  assert.equal(serial.peak, 1);
  assert.equal(concurrent.peak, 2);
  assert.deepEqual(concurrent.statuses, serial.statuses);
  assert.deepEqual(concurrent.order, serial.order);
  assert.equal(concurrent.trunk, 1);
  assert.deepEqual(serial.statuses.map((s) => s.state), ['failure', 'success', 'success', 'success']);
  assert.match(serial.statuses[3].description, /pre-existing on trunk: sdnunca/);
});

// SSI#4041: a CPU regression against a baseline recorded under another load
// stands only when the head is also slower than its base in pairs: trunk's
// transformer, or the importer sources the head was merged onto (SSI#4063).
test('corpus CPU: a repeated regression is settled by alternating pairs', async () => {
  const fs = await import('node:fs');
  const os = await import('node:os');
  const path = await import('node:path');
  const { corpusCheck, corpusStatus } = await import('../corpus-check.mjs');
  const { pairedCpu } = await import('../compile-cpu.mjs');
  const cpu = 'import_cpu_ms_per_page';
  // Uneven machine load over a head's own cost.
  const loaded = (cost) => {
    let n = 0;
    return (pair) => pairedCpu({ ...pair, compile: async (side) => 1000 * [1.4, 1, 1.1, 1.3, 1][n++ % 5] * (side === pair.head ? cost : 1) });
  };
  const broken = async () => { throw new Error('no kept payload'); };
  for (const [name, { cells = [cpu], keep = true, importer, measure }, state] of [
    ['same speed as trunk', { measure: loaded(1) }, 'success'],
    ['5% slower', { measure: loaded(1.05) }, 'success'],
    ['25% slower', { measure: loaded(1.25) }, 'failure'],
    ['same speed with a regressed page', { cells: ['/@390', cpu], measure: loaded(1) }, 'failure'],
    ['no kept artifact', { keep: false, measure: loaded(1) }, 'failure'],
    ['compile fails', { measure: broken }, 'failure'],
    ['importer head, same speed as its base', { importer: '/importer', keep: false, measure: loaded(1) }, 'success'],
    ['importer head, 25% slower than its base', { importer: '/importer', keep: false, measure: loaded(1.25) }, 'failure'],
    ['importer head whose import fails', { importer: '/importer', measure: broken }, 'failure'],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'ssi-corpus-cpu-'));
    try {
      const baseline = path.join(root, '.baselines', `${'t'.repeat(12)}-v1.0.0`), kept = path.join(root, 'kept');
      const run = path.join(kept, 'site/wp-content/static-site-importer/direct-artifact-imports/.ssi-artifact-run-direct-1');
      fs.mkdirSync(baseline, { recursive: true });
      fs.mkdirSync(run, { recursive: true });
      fs.writeFileSync(path.join(run, 'artifact.json'), '{}');
      fs.writeFileSync(path.join(baseline, 'agency.json'), '{}');
      fs.writeFileSync(path.join(baseline, '.recorded.json'), JSON.stringify({ unmeasured: [] }));
      const triage = { trunk: 't'.repeat(40), bases: { 'static-site-importer': 'v1.0.0' }, transformer: '/trunk', reimport: { ssi_zip: '' } };
      const runCorpus = (mode, args) => ({ sites: [{ site: 'agency', regressions: args.includes('/trunk') && !importer ? [] : args.includes('--importer-source') || args.includes('/head') ? cells : [], ...(keep ? { kept_path: kept } : {}) }] });
      const verdict = { failing: [], reasons: [] };
      const pairsOf = [];
      const measureCpu = (pair) => { pairsOf.push([pair.base, pair.head, pair.input]); return measure(pair); };
      const { summary } = await corpusCheck({ corpus: root, triage, here: '/x', log: () => {}, runCorpus, measureCpu, heads: [{ verdict, key: 'pr', transformer: importer ? '/trunk' : '/head', ...(importer ? { importer, importerBase: '/importer-base' } : {}) }] });
      const status = corpusStatus(verdict, summary.sites);
      assert.equal(status.state, state, `${name}: ${status.description}`);
      assert.deepEqual(pairsOf, importer ? [['/importer-base', importer, path.join(root, 'agency', 'capture')]] : keep ? [['/trunk', '/head', run]] : [], name);
      if (state === 'success') assert.match(status.description, /1 flaky: agency/, name);
      if (cells.length > 1) assert.match(status.description, /worse on agency \(1\)/, name);
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  }
});
