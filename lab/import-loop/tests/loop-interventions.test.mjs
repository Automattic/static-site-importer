// The interventions derivation, driven end to end: scoreboard rows, confirm
// records and ledger lines in a runs directory, with GitHub and Homeboy faked
// as executables on PATH, must map to the human interventions the loop's
// reliability target counts — zero per solved site. The ops scripts that
// write the ledger, and the supervisor's default launcher, are exercised
// against the same fakes.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';

const loop = path.resolve(import.meta.dirname, '..');
const BE = 'Automattic/blocks-engine';
const pr = (n) => `https://github.com/${BE}/pull/${n}`;
const key = (n) => `${BE}#${n}`;
const HEADS = { a: '1111111111111111111111111111111111111111', b: '2222222222222222222222222222222222222222', c: '3333333333333333333333333333333333333333' };
const mergeRecord = (n, sha) => ({ github: BE, number: n, sha });
const row = (at, iteration, extra = {}) => ({ at, iteration, instance: `wf-import-findings-loop-${String(iteration).padStart(4, '0')}`, minutes: 30, blocker_count: 1, occurrences: 1, solved: false, cooks: [], merged: [], ...extra });
const counts = (merges = 0, pushes = 0, launches = 0, cancels = 0) => ({ human_merges: merges, human_pushes: pushes, human_launches: launches, human_cancels: cancels, human_interventions: merges + pushes + launches + cancels });

const writeRuns = (root, { chains = {}, confirms = [], ledger = [] }) => {
  const runs = path.join(root, 'runs');
  fs.mkdirSync(runs, { recursive: true });
  for (const [chain, rows] of Object.entries(chains)) fs.writeFileSync(path.join(runs, `${chain}-scoreboard.jsonl`), rows.map((r) => `${JSON.stringify(r)}\n`).join(''));
  for (const confirm of confirms) {
    const dir = path.join(runs, `${confirm.chain}-p${confirm.pass}-confirm`, confirm.dir ?? 'cook');
    fs.mkdirSync(dir, { recursive: true });
    fs.writeFileSync(path.join(dir, 'confirm.json'), JSON.stringify(confirm.doc));
  }
  if (ledger.length) fs.writeFileSync(path.join(runs, 'interventions.jsonl'), ledger.map((l) => `${JSON.stringify(l)}\n`).join(''));
  return runs;
};

// GitHub (`gh pr view`) and Homeboy (`agent-task history`, `runs list`,
// `runs show`, `workflow cancel`) as executables on PATH, backed by one JSON fixture each.
const fakeBoundary = (root, github = {}, history = {}, entities = []) => {
  const bin = path.join(root, 'bin');
  fs.mkdirSync(bin, { recursive: true });
  fs.writeFileSync(path.join(root, 'gh-fixture.json'), JSON.stringify(github));
  fs.writeFileSync(path.join(root, 'homeboy-fixture.json'), JSON.stringify({ history, entities }));
  fs.writeFileSync(path.join(bin, 'gh'), `#!/bin/sh
url=
for arg in "$@"; do case $arg in https://github.com/*) url=$arg ;; esac; done
exec node -e 'const pr = JSON.parse(require("node:fs").readFileSync(process.env.INTERVENTIONS_GH, "utf8"))[process.argv[1]];
if (!pr) { console.error("no gh fixture for " + process.argv[1]); process.exit(1); }
console.log(JSON.stringify({ state: pr.state ?? "OPEN", mergedAt: pr.mergedAt ?? null, headRefOid: pr.head ?? null }));' "$url"
`);
  fs.writeFileSync(path.join(bin, 'homeboy'), `#!/bin/sh
if [ "$1 $2" = "\${INTERVENTIONS_FAIL_COMMAND:-}" ]; then
  printf '%s\\n' "$INTERVENTIONS_FAIL_OUTPUT"
  exit 1
fi
if [ "$1 $2" = "runs list" ]; then
  exec node -e 'const f = JSON.parse(require("node:fs").readFileSync(process.env.INTERVENTIONS_HOMEBOY, "utf8"));
console.log(JSON.stringify({ data: { entities: f.entities ?? [] } }));'
fi
if [ "$1 $2" = "agent-task history" ]; then
  url=
  for arg in "$@"; do case $arg in https://github.com/*) url=$arg ;; esac; done
  exec node -e 'const f = JSON.parse(require("node:fs").readFileSync(process.env.INTERVENTIONS_HOMEBOY, "utf8"));
console.log(JSON.stringify({ data: { entries: (f.history ?? {})[process.argv[1]] ?? [] } }));' "$url"
fi
if [ "$1 $2" = "runs show" ]; then
  exec node -e 'const f = JSON.parse(require("node:fs").readFileSync(process.env.INTERVENTIONS_HOMEBOY, "utf8")).entities ?? [];
const run = f.find((e) => e.instance === process.argv[1]) ?? {};
console.log(JSON.stringify({ data: { status: run.status, inputs: { slug: run.slug }, children: f.filter((e) => e.parent === process.argv[1]).map((e) => e.instance) } }));' "$3"
fi
if [ "$1 $2" = "workflow cancel" ]; then
  printf '%s\n' "$3" >> "\${INTERVENTIONS_CANCELS:?INTERVENTIONS_CANCELS unset}"
  exec node -e 'console.log(JSON.stringify({ data: {} }));'
fi
exit 1
`);
  for (const name of ['gh', 'homeboy']) fs.chmodSync(path.join(bin, name), 0o755);
  return { PATH: `${bin}:${process.env.PATH}`, INTERVENTIONS_GH: path.join(root, 'gh-fixture.json'), INTERVENTIONS_HOMEBOY: path.join(root, 'homeboy-fixture.json') };
};

const report = (runs, env, since) => JSON.parse(execFileSync('node', [path.join(loop, 'loop-health.mjs'), '--runs', runs, ...(since ? ['--since', since] : []), '--json'], { env: { ...process.env, ...env }, encoding: 'utf8' }));

// A tools checkout launch.sh can check its ref out of, with run.sh faked to
// record its arguments and start a workflow instance.
const buildPin = (root) => {
  const pin = path.join(root, 'pin');
  const loopDir = path.join(pin, 'lab', 'import-loop');
  fs.cpSync(loop, loopDir, { recursive: true, filter: (source) => !source.includes(`${path.sep}tests`) });
  fs.writeFileSync(path.join(loopDir, 'run.sh'), `#!/bin/sh\necho "$@" > ${JSON.stringify(path.join(root, 'run-args'))}\necho wf-import-findings-loop-0123456789ab\n`);
  fs.chmodSync(path.join(loopDir, 'run.sh'), 0o755);
  for (const script of ['launch.sh', 'cancel.sh']) fs.chmodSync(path.join(loopDir, 'ops', script), 0o755);
  const date = { GIT_AUTHOR_DATE: '2001-01-01T00:00:00Z', GIT_COMMITTER_DATE: '2001-01-01T00:00:00Z' };
  for (const argv of [['init', '-q', '-b', 'main'], ['add', '-A'], ['-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', 'tools'], ['remote', 'add', 'origin', pin], ['fetch', '-q', 'origin']]) execFileSync('git', ['-C', pin, ...argv], { env: { ...process.env, ...date }, stdio: 'ignore' });
  return { pin, loopDir };
};

const cases = {
  'a merge the loop landed through its confirm is not a human merge': {
    chains: { 'alpha-s1': [
      row('2026-12-03T11:00:00Z', 1, { cooks: [{ pr: pr(10), terminal: 'published' }] }),
      row('2026-12-03T12:00:00Z', 2, { solved: true, blocker_count: 0, occurrences: 0, merged: [key(10)] }),
    ] },
    confirms: [{ chain: 'alpha-s1', pass: 2, doc: { merged: [key(10)], merge: [mergeRecord(10, HEADS.a)], confirmed: [{ pr: key(10), head: HEADS.a }] } }],
    github: { [pr(10)]: { state: 'MERGED', mergedAt: '2026-12-03T11:08:00Z', head: HEADS.a } },
    history: { [pr(10)]: [{ kind: 'cook', candidate_head_sha: HEADS.a }, { kind: 'landing', state: 'merged', candidate_head_sha: HEADS.a }] },
    since: '2026-12-03',
    expect: {
      totals: counts(),
      solved_sites: 1,
      rate: 0,
      also: (health) => { assert.equal(health.merged_fixes, 1); assert.equal(health.solved_chains, 1); assert.equal('boundary_errors' in health, false); },
    },
  },
  'a merged Cook pull request absent from every confirm merged list is a human merge': {
    chains: { 'alpha-s1': [
      row('2026-12-03T11:00:00Z', 1, { cooks: [{ pr: pr(10), terminal: 'published' }] }),
      row('2026-12-03T12:00:00Z', 2, { solved: true, blocker_count: 0, occurrences: 0 }),
    ] },
    github: { [pr(10)]: { state: 'MERGED', mergedAt: '2026-12-03T11:08:00Z', head: HEADS.a } },
    history: { [pr(10)]: [{ kind: 'cook', candidate_head_sha: HEADS.a }] },
    since: '2026-12-03',
    expect: {
      totals: counts(1),
      solved_sites: 1,
      rate: 1,
      interventions: [{ kind: 'merge', chain: 'alpha-s1', site: 'alpha', pr: pr(10), merged_at: '2026-12-03T11:08:00Z', evidence: /merged 2026-12-03T11:08:00Z outside the loop/ }],
      by_chain: { 'alpha-s1': counts(1) },
      by_site: { alpha: counts(1) },
    },
  },
  'a ship landing exempts the merge, but a head the loop did not record is a human push': {
    chains: { 'alpha-s1': [row('2026-12-03T11:00:00Z', 1, { cooks: [{ pr: pr(11), terminal: 'published' }] })] },
    github: { [pr(11)]: { state: 'MERGED', mergedAt: '2026-12-03T12:00:00Z', head: HEADS.b } },
    history: { [pr(11)]: [{ kind: 'cook', candidate_head_sha: HEADS.a }, { kind: 'landing', state: 'merged', candidate_head_sha: HEADS.a }] },
    since: '2026-12-03',
    expect: {
      totals: counts(0, 1),
      solved_sites: 0,
      rate: null,
      interventions: [{ kind: 'push', chain: 'alpha-s1', site: 'alpha', pr: pr(11), sha: HEADS.b, evidence: new RegExp(`head ${HEADS.b} is neither a Cook publication nor a landing update`) }],
    },
  },
  'a head the boundary records nothing about is listed unverified, not counted': {
    chains: { 'alpha-s1': [row('2026-12-03T11:00:00Z', 1, { cooks: [{ pr: pr(12), terminal: 'published' }] })] },
    github: { [pr(12)]: { state: 'OPEN', head: HEADS.c } },
    history: { [pr(12)]: [] },
    since: '2026-12-03',
    expect: {
      totals: counts(),
      solved_sites: 0,
      rate: null,
      interventions: [],
      unverified: [{ kind: 'push', chain: 'alpha-s1', site: 'alpha', pr: pr(12), sha: HEADS.c, evidence: /cannot be attributed/ }],
    },
  },
  'ledger launches and cancels: a site’s first launch and the supervisor’s own relaunches are not interventions': {
    chains: {
      'beta-s1': [row('2026-12-03T09:30:00Z', 1)],
      'beta-s2': [row('2026-12-03T13:00:00Z', 1, { solved: true, blocker_count: 0, occurrences: 0 })],
    },
    ledger: [
      { at: '2026-12-03T09:00:00Z', action: 'launch', slug: 'beta-s1', instance: 'wf-b1', by: 'human' },
      { at: '2026-12-03T10:00:00Z', action: 'launch', slug: 'beta-s2', instance: 'wf-b2', by: 'supervisor' },
      { at: '2026-12-04T09:00:00Z', action: 'launch', slug: 'beta-s3', instance: 'wf-b3', by: 'human' },
      { at: '2026-12-04T10:00:00Z', action: 'cancel', slug: 'beta-s3', instance: 'wf-b3', by: 'human', reason: 'halted' },
    ],
    since: '2026-12-03',
    expect: {
      totals: counts(0, 0, 1, 1),
      solved_sites: 1,
      rate: 2,
      interventions: [
        { kind: 'launch', chain: 'beta-s3', site: 'beta', instance: 'wf-b3', at: '2026-12-04T09:00:00Z', evidence: /"action":"launch"/ },
        { kind: 'cancel', chain: 'beta-s3', site: 'beta', instance: 'wf-b3', at: '2026-12-04T10:00:00Z', evidence: /"action":"cancel"/ },
      ],
      by_chain: { 'beta-s1': counts(), 'beta-s2': counts(), 'beta-s3': counts(0, 0, 1, 1) },
      by_site: { beta: counts(0, 0, 1, 1) },
    },
  },
  '--since bounds merges and ledger lines': {
    chains: { 'gamma-s1': [row('2026-12-05T00:00:00Z', 1, { cooks: [{ pr: pr(13), terminal: 'published' }] })] },
    github: { [pr(13)]: { state: 'MERGED', mergedAt: '2026-12-02T00:00:00Z', head: HEADS.a } },
    history: { [pr(13)]: [{ kind: 'cook', candidate_head_sha: HEADS.a }] },
    ledger: [
      { at: '2026-12-01T00:00:00Z', action: 'cancel', slug: 'gamma-s1', instance: 'wf-old', by: 'human' },
      { at: '2026-12-06T00:00:00Z', action: 'cancel', slug: 'gamma-s1', instance: 'wf-g1', by: 'human' },
    ],
    since: '2026-12-03',
    expect: {
      totals: counts(0, 0, 0, 1),
      solved_sites: 0,
      rate: null,
      interventions: [{ kind: 'cancel', chain: 'gamma-s1', site: 'gamma', instance: 'wf-g1', at: '2026-12-06T00:00:00Z', evidence: /"action":"cancel"/ }],
    },
  },
};

for (const [name, c] of Object.entries(cases)) {
  test(name, () => {
    const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'loop-interventions-')));
    try {
      const runs = writeRuns(root, c);
      const health = report(runs, fakeBoundary(root, c.github ?? {}, c.history ?? {}), c.since);
      assert.equal(health.human_merges, c.expect.totals.human_merges);
      assert.equal(health.human_pushes, c.expect.totals.human_pushes);
      assert.equal(health.human_launches, c.expect.totals.human_launches);
      assert.equal(health.human_cancels, c.expect.totals.human_cancels);
      assert.equal(health.human_interventions, c.expect.totals.human_interventions);
      assert.equal(health.solved_sites, c.expect.solved_sites);
      assert.equal(health.interventions_per_solved_site, c.expect.rate);
      assert.equal(health.interventions.length, c.expect.interventions?.length ?? 0);
      for (const [i, want] of (c.expect.interventions ?? []).entries()) {
        const got = health.interventions[i];
        for (const field of ['kind', 'chain', 'site', 'pr', 'sha', 'instance', 'at', 'merged_at']) if (want[field] !== undefined) assert.equal(got[field], want[field]);
        assert.match(got.evidence, want.evidence);
      }
      if (c.expect.by_chain) assert.deepEqual(health.interventions_by_chain, c.expect.by_chain);
      if (c.expect.by_site) assert.deepEqual(health.interventions_by_site, c.expect.by_site);
      assert.equal(health.unverified_heads.length, c.expect.unverified?.length ?? 0);
      for (const [i, want] of (c.expect.unverified ?? []).entries()) {
        const got = health.unverified_heads[i];
        for (const field of ['kind', 'chain', 'site', 'pr', 'sha']) if (want[field] !== undefined) assert.equal(got[field], want[field]);
        assert.match(got.evidence, want.evidence);
      }
      c.expect.also?.(health);
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  });
}

test('ops scripts report Homeboy refusals on stderr without recording an intervention', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'loop-interventions-refusal-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const runs = path.join(root, 'runs');
  const env = { ...process.env, ...fakeBoundary(root, {}, {}, [{ instance: 'wf-demo', status: 'running', slug: 'demo' }]), LOOP_RUNS_DIR: runs, LOOP_ENV: path.join(root, 'env') };
  const summary = 'Homeboy refused the request';
  for (const [script, arg, command, output] of [
    ['launch.sh', 'demo', 'runs list'],
    ['cancel.sh', 'wf-demo', 'runs show'],
    ['cancel.sh', 'wf-demo', 'workflow cancel'],
    ['cancel.sh', 'wf-demo', 'workflow cancel', summary], // Non-JSON stdout.
  ]) {
    const result = spawnSync('bash', [path.join(loop, 'ops', script), arg], {
      env: { ...env, INTERVENTIONS_FAIL_COMMAND: command, INTERVENTIONS_FAIL_OUTPUT: output ?? JSON.stringify({ summary }) }, encoding: 'utf8', timeout: 5000,
    });
    assert.ifError(result.error);
    assert.equal(result.status, 1, command);
    assert.equal(result.stdout, '', command);
    assert.equal(result.stderr, `${script}: ${summary}\n`, command);
    assert.equal(fs.existsSync(path.join(runs, 'interventions.jsonl')), false, command);
  }
});

test('ops scripts record launches and cancellations; the supervisor launches through launch.sh --by supervisor', () => {
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'loop-interventions-ops-')));
  try {
    const { loopDir } = buildPin(root);
    const runs = path.join(root, 'runs');
    fs.mkdirSync(runs);
    fs.writeFileSync(path.join(runs, 'site-one-s1-scoreboard.jsonl'), `${JSON.stringify(row('2026-12-03T00:00:00Z', 1, { instance: 'wf-import-findings-loop-aaaaaaaaaaaa' }))}\n`);
    const cancels = path.join(root, 'cancels');
    const env = { ...fakeBoundary(root, {}, {}, []), INTERVENTIONS_CANCELS: cancels, LOOP_RUNS_DIR: runs, LOOP_ENV: path.join(root, 'env') };
    // The operator's env file supplies defaults; the environment wins.
    fs.writeFileSync(path.join(root, 'env'), `LOOP_RUNS_DIR=${path.join(root, 'elsewhere')}\n`);
    const lines = () => fs.readFileSync(path.join(runs, 'interventions.jsonl'), 'utf8').trim().split('\n').map((l) => JSON.parse(l));
    const run = (script, ...argv) => execFileSync('bash', [path.join(loopDir, 'ops', script), ...argv], { env: { ...process.env, ...env }, encoding: 'utf8' });
    // A human launch records by "human" with the instance it started.
    assert.equal(run('launch.sh', 'site-one'), 'wf-import-findings-loop-0123456789ab\n');
    assert.deepEqual({ ...lines()[0], at: '…' }, { at: '…', action: 'launch', slug: 'site-one', instance: 'wf-import-findings-loop-0123456789ab', by: 'human' });
    // The supervisor's own relaunch records by "supervisor".
    run('launch.sh', '--by', 'supervisor', 'site-one', 'site-one-s2');
    assert.deepEqual({ ...lines()[1], at: '…' }, { at: '…', action: 'launch', slug: 'site-one-s2', instance: 'wf-import-findings-loop-0123456789ab', by: 'supervisor' });
    assert.equal(fs.readFileSync(path.join(root, 'run-args'), 'utf8').trim(), 'site-one site-one-s2');
    // A running chain refuses a launch and writes no line.
    fs.writeFileSync(path.join(root, 'homeboy-fixture.json'), JSON.stringify({ history: {}, entities: [{ instance: 'wf-running', parent: null, status: 'running', workflow: 'import-findings-loop' }] }));
    assert.throws(() => run('launch.sh', 'site-one'), /still running/);
    assert.equal(lines().length, 2);
    // Cancel walks to the newest child instance and records it, by chain slug or instance.
    fs.writeFileSync(path.join(root, 'homeboy-fixture.json'), JSON.stringify({ history: {}, entities: [
      { instance: 'wf-import-findings-loop-aaaaaaaaaaaa', parent: null, status: 'succeeded', workflow: 'import-findings-loop', slug: 'site-one-s1' },
      { instance: 'wf-parent', parent: 'wf-import-findings-loop-aaaaaaaaaaaa', status: 'succeeded', workflow: 'import-findings-loop', slug: 'site-one-s1' },
      { instance: 'wf-child', parent: 'wf-parent', status: 'running', workflow: 'import-findings-loop', slug: 'site-one-s1' },
    ] }));
    assert.equal(run('cancel.sh', 'site-one-s1', '2 passes no reduction'), 'cancelled site-one-s1: wf-child\n');
    assert.equal(fs.readFileSync(cancels, 'utf8').trim(), 'wf-child');
    assert.deepEqual({ ...lines()[2], at: '…' }, { at: '…', action: 'cancel', slug: 'site-one-s1', instance: 'wf-child', by: 'human', reason: '2 passes no reduction' });
    // Any instance in the chain resolves it too.
    run('cancel.sh', 'wf-parent');
    assert.equal(lines()[3].slug, 'site-one-s1');
    assert.equal(lines().length, 4);
    // A chain whose newest instance already ended refuses, with no line.
    fs.writeFileSync(path.join(root, 'homeboy-fixture.json'), JSON.stringify({ history: {}, entities: [{ instance: 'wf-import-findings-loop-aaaaaaaaaaaa', parent: null, status: 'succeeded', slug: 'site-one-s1' }, { instance: 'wf-child', parent: 'wf-import-findings-loop-aaaaaaaaaaaa', status: 'cancelled', workflow: 'import-findings-loop', slug: 'site-one-s1' }] }));
    assert.throws(() => run('cancel.sh', 'site-one-s1'), /already ended/);
    assert.equal(lines().length, 4);
    // The supervisor launches through ops/launch.sh --by supervisor.
    fs.writeFileSync(path.join(root, 'homeboy-fixture.json'), JSON.stringify({ history: {}, entities: [] }));
    fs.writeFileSync(path.join(runs, '.supervisor.json'), JSON.stringify({ sites: { site: { launched: 'site-s9', instance: 'wf-import-findings-loop-ffffffffffff' } }, reported: [] }));
    const out = path.join(root, 'out.json');
    const superviseEnv = { ...process.env, ...env, HOMEBOY_STEP_OUTPUT: out };
    delete superviseEnv.IMPORT_LOOP_STUDIO;
    execFileSync('node', [path.join(loopDir, 'supervise.mjs'), '--sites', 'site', '--runs', runs, '--repo', root], { env: superviseEnv, stdio: 'ignore' });
    const launched = lines()[4];
    assert.deepEqual({ ...launched, at: '…' }, { at: '…', action: 'launch', slug: 'site-s9', instance: 'wf-import-findings-loop-0123456789ab', by: 'supervisor' });
    assert.equal(fs.readFileSync(path.join(root, 'run-args'), 'utf8').trim(), 'site site-s9');
    const { decisions } = JSON.parse(fs.readFileSync(out, 'utf8'));
    assert.equal(decisions[0].action, 'launch');
    assert.match(decisions[0].message, /Mechanics failure/);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
