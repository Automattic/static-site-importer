import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { cancelledAt, decide, isGuidance, resolvePending, stopChanges, toolsChangeSince } from '../supervise.mjs';

test('a site hold is not supervisor guidance, but a release is', () => {
  assert.equal(isGuidance('Decision: hold https://a.test/'), false);
  assert.equal(isGuidance('Decision: release https://a.test/'), true);
});

test('the supervisor relaunches a stopped chain only on change, and stops after two relaunches without progress', () => {
  const last = { at: '2026-11-29T18:09:05.035Z', instance: 'wf-a', iteration: 4, solved: false, blocker_count: 1, occurrences: 20 };
  const chain = (over = {}, tail = { instance: 'wf-a', status: 'succeeded' }) => ({ slug: 's-s18', n: 18, last: { ...last, ...over }, tail });
  const relaunched = { launched: 's-s18', before: { blocker_count: 1, occurrences: 20 } };
  for (const [name, input, action, slug, strikes] of [
    ['no chain yet', { chain: null }, 'none'],
    ['stopped, nothing changed', { chain: chain() }, 'report'],
    ['a tracked issue changed', { chain: chain(), changes: ['x closed'] }, 'launch', 's-s19'],
    ['a pass failed on mechanics', { chain: chain({}, { instance: 'wf-b', status: 'failed' }) }, 'launch', 's-s19'],
    ['the same failure, already retried', { chain: chain({}, { instance: 'wf-b', status: 'failed' }), memory: { retried: 's-s18' } }, 'report'],
    ['a retry of an earlier chain does not use up this chain\'s retry', { chain: chain({}, { instance: 'wf-b', status: 'failed' }), memory: { retried: 's-s17' } }, 'launch', 's-s19'],
    ['cancelled on purpose', { chain: chain({}, { instance: 'wf-b', status: 'cancelled' }) }, 'report'],
    ['solved', { chain: chain({ solved: true, blocker_count: 0 }), changes: ['x closed'] }, 'report'],
    ['a phase budget overrun needs operator intervention, even after a release', { chain: chain({ step_budget_exceeded: { phase: 'import', elapsed_seconds: 3600.2 } }), changes: ['importer v2 released'] }, 'report'],
    ['a relaunch that reduced blockers', { chain: chain({ occurrences: 12 }), changes: ['x closed'], memory: { ...relaunched, strikes: 1 } }, 'launch', 's-s19', 0],
    ['a first relaunch without progress', { chain: chain(), changes: ['x closed'], memory: relaunched }, 'launch', 's-s19', 1],
    ['a second relaunch without progress halts', { chain: chain(), changes: ['x closed'], memory: { ...relaunched, strikes: 1 } }, 'report', undefined, 2],
    ['halted, still no guidance', { chain: chain(), changes: ['x closed'], memory: { strikes: 2 } }, 'report', undefined, 2],
    ['guidance lifts the halt', { chain: chain(), changes: ['guidance on x'], guided: true, memory: { strikes: 2 } }, 'launch', 's-s19', 0],
    ['an unknown-count relaunch does not strike', { chain: chain({ blocker_count: null, occurrences: null }), changes: ['x closed'], memory: { ...relaunched, strikes: 1 } }, 'launch', 's-s19', 1],
    ['a measured relaunch with no reduction strikes', { chain: chain(), changes: ['x closed'], memory: { ...relaunched, strikes: 0 } }, 'launch', 's-s19', 1],
    ['a linking tools fix lifts a measured halt', { chain: chain(), changes: ['loop tools changed (abc)', 'tools fix https://github.com/Automattic/static-site-importer/pull/3603 links https://github.com/Automattic/blocks-engine/issues/6975'], guided: true, tooled: true, memory: { strikes: 2 } }, 'launch', 's-s19', 0],
    ['an unrelated tools change keeps a measured halt', { chain: chain(), changes: ['loop tools changed (abc)'], tooled: true, memory: { strikes: 2 } }, 'report', undefined, 2],
    ['a tools change on an unmeasured, halted site relaunches', { chain: chain({ blocker_count: null }), changes: ['loop tools changed (abc)'], tooled: true, memory: { strikes: 2 } }, 'launch', 's-s19', 0],
    ['a launch that never scored is retried once', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'failed' } }, memory: { launched: 's-s19' } }, 'launch', 's-s19'],
    ['and then reported', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'failed' } }, memory: { launched: 's-s19', retried: 's-s19' } }, 'report'],
    ['the relaunched instance of a retried chain failing again is reported', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-d', status: 'failed' } }, memory: { launched: 's-s19', instance: 'wf-d', retried: 's-s19' } }, 'report'],
    ['a pending chain is retried even after a scored chain\'s retry', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'failed' } }, memory: { launched: 's-s19', retried: 's-s18' } }, 'launch', 's-s19'],
    ['a launch cancelled before it scored is held as stopped', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'cancelled' } }, memory: { launched: 's-s19' } }, 'report'],
    ['a launch cancelled before any chain scored is held as stopped', { chain: null, pending: { slug: 's-s0', tail: { instance: 'wf-c', status: 'cancelled' } }, memory: { launched: 's-s0' } }, 'report'],
    ['a launch cancelled before it scored, nothing changed since, is held as stopped', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'cancelled' } }, changes: [], memory: { launched: 's-s19', instance: 'wf-c' } }, 'report'],
    ['a launch cancelled before it scored relaunches as a new slug on a tools change since', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'cancelled' } }, changes: ['loop tools changed (abc)'], tooled: true, memory: { launched: 's-s19', instance: 'wf-c' } }, 'launch', 's-s20'],
    ['a launch cancelled before it scored relaunches as a new slug on guidance since', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'cancelled' } }, changes: ['guidance on x'], guided: true, memory: { launched: 's-s19', instance: 'wf-c', strikes: 2 } }, 'launch', 's-s20', 0],
    ['a launch cancelled before any chain scored relaunches on a change since', { chain: null, pending: { slug: 's-s0', tail: { instance: 'wf-c', status: 'cancelled' } }, changes: ['capture client v2 released'], memory: { launched: 's-s0' } }, 'launch', 's-s1'],
    ['a halted site cancelled before it scored stays halted on an unrelated change', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'cancelled' } }, changes: ['x closed'], memory: { launched: 's-s19', strikes: 2 } }, 'report'],
    ['a newer scored chain supersedes a pending one', { chain: chain(), pending: { slug: 's-s12', tail: { instance: 'wf-c', status: 'cancelled' } }, memory: { launched: 's-s12', instance: 'wf-c' } }, 'report'],
    ['a newer running launch supersedes a pending one', { chain: null, pending: { slug: 's-s12', tail: { instance: 'wf-c', status: 'cancelled' } }, newer: { slug: 's-s13', tail: { instance: 'wf-e', status: 'running' } }, memory: { launched: 's-s12', instance: 'wf-c' } }, 'none'],
    ['a launch that ran out of budget before it scored is retried once', { chain: chain(), pending: { slug: 's-s19', tail: { instance: 'wf-c', status: 'budget_exhausted' } }, memory: { launched: 's-s19' } }, 'launch', 's-s19'],
  ]) {
    const decision = decide({ site: 's', ...input });
    assert.equal(decision.action, action, name);
    if (slug) assert.equal(decision.slug, slug, name);
    if (strikes !== undefined) assert.equal(decision.state.strikes, strikes, name);
    if (/cancelled before .*relaunches/.test(name)) {
      assert.match(decision.message, /was cancelled before its first score \(wf-c\); since then: /, name);
      assert.equal(decision.state.launched, slug, name);
    }
    if (/supersedes/.test(name)) {
      assert.doesNotMatch(decision.message ?? '', /s-s12/, name);
      assert.notEqual(decision.state.launched, 's-s12', name);
    }
  }
});

test('a pending chain superseded by a newer chain is dropped and the newer chain followed', () => {
  const pending = { slug: 's-s12', tail: { instance: 'wf-c', status: 'cancelled' } };
  const memory = { launched: 's-s12', instance: 'wf-c', before: { blocker_count: 1 }, strikes: 1 };
  const last = { at: '2026-11-29T18:09:05.035Z', instance: 'wf-a', iteration: 4, solved: false, blocker_count: 1, occurrences: 20 };
  const scored = decide({ site: 's', chain: { slug: 's-s13', n: 13, last, tail: { instance: 'wf-a', status: 'succeeded' } }, pending, changes: ['x closed'], memory });
  assert.equal(scored.action, 'launch');
  assert.equal(scored.slug, 's-s14');
  assert.equal(scored.state.strikes, 1, 'a chain the supervisor did not launch settles no strike');
  const running = resolvePending({ chain: null, pending, newer: { slug: 's-s13', tail: { instance: 'wf-e', status: 'running' } }, memory });
  assert.deepEqual(running, { pending: null, memory: { strikes: 1 }, wait: true });
  const failed = resolvePending({ chain: null, pending, newer: { slug: 's-s13', tail: { instance: 'wf-e', status: 'failed' } }, memory });
  assert.deepEqual(failed.pending, { slug: 's-s13', tail: { instance: 'wf-e', status: 'failed' } });
  assert.equal(failed.memory.launched, 's-s13');
  const older = resolvePending({ chain: null, pending, newer: { slug: 's-s11', tail: { instance: 'wf-e', status: 'failed' } }, memory });
  assert.equal(older.pending, pending, 'an older launch does not supersede');
});

test('a chain cancelled before its first score, listed without a finish time, relaunches on a later tools change', () => {
  // Shaped like `homeboy runs list --kind workflow`: no finished_at or updated_at.
  const tail = { created_at_ms: 1796856548024, instance: 'wf-import-findings-loop-59cc51d7dafe', iteration: 1, parent: null, status: 'cancelled', workflow: 'import-findings-loop' };
  const since = cancelledAt(tail);
  assert.equal(since, 1796856548024);
  assert.equal(toolsChangeSince(`${Math.floor(since / 1000) - 60} 0123abcd`, since), null, 'an earlier tools commit is no change');
  const tools = toolsChangeSince(`${Math.floor(since / 1000) + 3600} 52cfc0a9`, since);
  assert.equal(tools, 'loop tools changed (52cfc0a9)');
  const decision = decide({ site: 'sdnunca', chain: null, pending: { slug: 'sdnunca-s28', tail }, changes: [tools], tooled: true, memory: { launched: 'sdnunca-s28', instance: tail.instance } });
  assert.equal(decision.action, 'launch');
  assert.equal(decision.slug, 'sdnunca-s29');
});

test('a halted, unmeasured chain with its own open fix relaunches to confirm and land it; without one it stays stopped', () => {
  const last = { at: '2026-11-29T18:09:05.035Z', instance: 'wf-a', iteration: 4, solved: false, blocker_count: null, occurrences: null };
  const chain = { slug: 's-s18', n: 18, last, tail: { instance: 'wf-a', status: 'succeeded' } };
  const fix = { pr: 'https://github.com/Automattic/static-site-importer/pull/1', head: 'abc' };
  const halted = { strikes: 2 };

  const land = decide({ site: 's', chain, fixes: [fix], memory: halted });
  assert.equal(land.action, 'launch');
  assert.equal(land.slug, 's-s19');
  assert.deepEqual(land.land, [fix.pr]);
  assert.equal(land.state.strikes, 0);

  assert.equal(decide({ site: 's', chain, memory: halted }).action, 'report', 'halted, no fix');
  assert.match(decide({ site: 's', chain }).message, /nothing it depends on has changed/, 'stopped, no fix');
  // Once per head: the same head does not relaunch again; a new head does.
  const settled = { ...land.state, launched: undefined, before: undefined, strikes: 2 };
  assert.equal(decide({ site: 's', chain, fixes: [fix], memory: settled }).action, 'report');
  assert.equal(decide({ site: 's', chain, fixes: [{ ...fix, head: 'def' }], memory: settled }).action, 'launch');
  // A measured pass lands through its own chain; the fix list is not consulted.
  assert.equal(decide({ site: 's', chain: { ...chain, last: { ...last, blocker_count: 1, occurrences: 3 } }, fixes: [fix] }).action, 'report');
});

// Issue #3790: a stopped chain relaunches only when something its stop depended
// on changed. A Homeboy upgrade counts for a pass Homeboy's mechanics failed; a
// trunk or release counts for a stop_unchanged or idle chain one of whose
// blockers that repository owns.
test('a Homeboy upgrade or a trunk move relaunches only the chain whose stop depended on it', () => {
  const engine = 'blocks-engine';
  const importer = 'static-site-importer';
  const last = { at: '2026-12-09T20:00:00Z', instance: 'wf-a', iteration: 7, solved: false, blocker_count: 3, occurrences: 9, cook_failures: { gave_up: 1, gate_failed: 2 } };
  const succeeded = { instance: 'wf-a', status: 'succeeded' };
  const unchanged = { bases: { [engine]: 'trunk1', [importer]: 'release1' }, continue: true, idle: null, tracked: [{ repo: engine }, { repo: engine }, { repo: engine }] };
  const same = { bases: { [engine]: 'trunk1', [importer]: 'release1' } };
  const upgrade = ['Homeboy upgraded (homeboy 0.538.7)'];
  for (const [name, { line = {}, tail = succeeded, triage = unchanged, live = same, changes = [] }, action] of [
    ['an upgrade after Cooks that ran normally stays stopped', { changes: upgrade }, 'report'],
    ['an upgrade after a Cook Homeboy mechanics stopped relaunches', { line: { cook_failures: { mechanics: 1 } }, changes: upgrade }, 'launch'],
    ['an upgrade after a failed step relaunches', { tail: { instance: 'wf-b', status: 'failed' }, changes: upgrade }, 'launch'],
    ['an upgrade after an unreproduced Cook stays stopped', { line: { cook_failures: { unreproduced: 1 } }, changes: upgrade }, 'report'],
    ['the owning trunk moving relaunches a stop_unchanged chain', { live: { bases: { ...same.bases, [engine]: 'trunk2' } } }, 'launch'],
    ['the owning trunk moving relaunches an idle chain', { line: { idle: true }, triage: { ...unchanged, continue: false, idle: { heads: [] } }, live: { bases: { ...same.bases, [engine]: 'trunk2' } } }, 'launch'],
    ['a release of a repository owning no blocker leaves a stop_unchanged chain stopped', { live: { bases: { ...same.bases, [importer]: 'release2' } } }, 'report'],
    ['the owning trunk moving leaves a chain stopped for another reason stopped', { triage: { ...unchanged, continue: false }, live: { bases: { ...same.bases, [engine]: 'trunk2' } } }, 'report'],
  ]) {
    const chain = { slug: 's-s27', n: 27, last: { ...last, ...line }, tail };
    // A failed step is retried once on its own; this chain used its retry.
    const decision = decide({ site: 's', chain, changes: [...changes, ...stopChanges(triage, live)], memory: { retried: 's-s27' } });
    assert.equal(decision.action, action, name);
    if (action === 'launch') assert.equal(decision.slug, 's-s28', name);
  }
});

test('the supervisor holds a repeated tools crash until the tools change and retries other failures once', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'supervisor-tools-crash-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const at = '2020-01-01T00:00:00Z';
  const git = (...argv) => execFileSync('git', ['-C', root, ...argv], { encoding: 'utf8', env: { ...process.env, GIT_AUTHOR_DATE: at, GIT_COMMITTER_DATE: at } }).trim();
  git('init', '-q', '-b', 'main');
  git('remote', 'add', 'origin', root);
  const tool = 'lab/import-loop/triage.mjs';
  fs.mkdirSync(path.join(root, path.dirname(tool)), { recursive: true });
  const commit = (file, text) => {
    fs.writeFileSync(path.join(root, file), text);
    git('add', file);
    git('-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', text);
    return git('rev-parse', 'HEAD');
  };
  const sha = commit(tool, 'base');
  const unrelated = commit('README.md', 'unrelated');
  const changed = commit(tool, 'fix');
  const dir = `${root}/loops/${sha}/lab/import-loop`;
  const instance = 'wf-import-findings-loop-0123456789ab';
  const tail = { instance, workflow: 'import-findings-loop', status: 'failed' };
  const attempts = [1, 2, 3].map((attempt) => ({ attempt, status: 'failed', job_id: `job-${attempt}` }));
  const executable = (name, script) => fs.writeFileSync(path.join(root, name), `#!/bin/sh\n${script}\n`, { mode: 0o755 });
  executable('homeboy', `case "$*" in
  'runs list --kind workflow') echo '${JSON.stringify({ data: { entities: [tail] } })}' ;;
  'runs show ${instance} --format json') cat "$RUNS/record.json"; exit 1 ;;
  'runs artifact show ${instance} '*) cat "$RUNS/$5" ;;
  --version) echo 'homeboy v2' ;;
  *) exit 2 ;;
esac`);
  fs.utimesSync(path.join(root, 'homeboy'), new Date(at), new Date(at));
  executable('gh', `echo '{"tagName":"v2","publishedAt":"2021-01-01T00:00:00Z"}'`);
  executable('launch', `echo '${instance}'`);
  const crash = `ReferenceError: measuredOwner is not defined\n    at finish (file://${dir}/triage.mjs:404:39)\n    at process.processTicksAndRejections (node:internal/process/task_queues:104:5)`;
  const external = `Error: connection reset\n    at request (/tmp/client.mjs:17:5)\n    at finish (file://${dir}/triage.mjs:404:39)`;
  for (const [name, pending, errors, held, inline] of [
    ['scored tools crash', false, [crash, crash, crash], true, true],
    ['unscored tools crash', true, [crash, crash, crash], true],
    ['outside the snapshot', true, [external, external, external], false],
    ['different attempt errors', true, [crash, external, crash], false],
    ['stack from another snapshot', true, Array(3).fill(crash.replace(sha, changed)), false],
    ['missing attempt evidence', true, [crash, null, crash], false],
  ]) {
    git('reset', '--hard', unrelated);
    const runs = fs.mkdtempSync(path.join(root, 'runs-'));
    const out = path.join(runs, 'out.json');
    const state = path.join(runs, '.supervisor.json');
    const env = { ...process.env, PATH: `${root}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: out, RUNS: runs };
    const tick = () => {
      const stdout = execFileSync(process.execPath, [path.resolve(import.meta.dirname, '../supervise.mjs'), '--sites', 's', '--runs', runs, '--launcher', path.join(root, 'launch'), '--repo', root], { env, encoding: 'utf8' });
      return { ...JSON.parse(fs.readFileSync(out, 'utf8')).decisions[0], stdout };
    };
    const steps = [
      { key: `${instance}/tools/1/1`, status: 'succeeded', output: { commit: sha, dir } },
      { key: `${instance}/triage/1/3`, status: 'failed', attempt: 3, attempts: inline ? attempts.map((attempt, i) => ({ ...attempt, error: errors[i] })) : attempts },
    ];
    fs.writeFileSync(path.join(runs, 'record.json'), JSON.stringify({ success: false, data: { ...tail, steps } }));
    if (!inline) errors.forEach((error, i) => {
      if (error) fs.writeFileSync(path.join(runs, `workflow-exec-job-${i + 1}-stderr`), `[triage] attempt log ${i + 1}\n${error}\n\nNode.js v24.18.0\n`);
    });
    if (pending) fs.writeFileSync(state, JSON.stringify({ sites: { s: { launched: 's-s1', instance } }, reported: [] }));
    else fs.writeFileSync(path.join(runs, 's-s1-scoreboard.jsonl'), JSON.stringify({ at, instance, iteration: 1, blocker_count: 1 }));
    const first = tick();
    if (held) {
      assert.equal(first.action, 'report', name);
      assert.match(first.stdout, /deterministic tools crash.*triage.*Waiting for the loop tools to change/, name);
      assert.equal(tick().stdout, '', `${name}: reports once`);
      git('reset', '--hard', changed);
      const next = tick();
      assert.equal(next.action, 'launch', name);
      assert.equal(next.slug, 's-s2', name);
    } else {
      assert.equal(first.action, 'launch', name);
      assert.equal(first.slug, 's-s1', name);
      assert.match(first.message, /retrying once/, name);
      assert.match(tick().message, /not retrying/, name);
    }
  }
});

test('the supervisor skips the slug of a cancelled launch that never scored', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'supervisor-next-slug-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const at = '2020-01-01T00:00:00Z';
  const git = (...argv) => execFileSync('git', ['-C', root, ...argv], { env: { ...process.env, GIT_AUTHOR_DATE: at, GIT_COMMITTER_DATE: at } });
  git('init', '-q', '-b', 'main');
  git('-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', 'base', '--allow-empty');
  git('remote', 'add', 'origin', root);

  const scored = { instance: 'wf-import-findings-loop-aaaaaaaaaaaa', workflow: 'import-findings-loop', status: 'cancelled' };
  const unscored = { slug: 'agency-s6', instance: 'wf-import-findings-loop-bbbbbbbbbbbb', by: 'human' };
  fs.writeFileSync(path.join(root, 'agency-s5-scoreboard.jsonl'), JSON.stringify({ at, iteration: 1, instance: scored.instance, blocker_count: 1, occurrences: 1 }));
  fs.writeFileSync(path.join(root, 'interventions.jsonl'), [
    { action: 'launch', slug: 'agency-s5', instance: scored.instance, by: 'supervisor' },
    { action: 'launch', ...unscored },
    { action: 'cancel', ...unscored },
  ].map((entry) => JSON.stringify(entry)).join('\n') + '\n');

  // The newer chain is recorded in the ledger but no longer listed by Homeboy.
  const executable = (name, script) => fs.writeFileSync(path.join(root, name), `#!/bin/sh\n${script}\n`, { mode: 0o755 });
  executable('homeboy', `echo '${JSON.stringify({ data: { entities: [scored] } })}'`);
  fs.utimesSync(path.join(root, 'homeboy'), new Date(at), new Date(at));
  executable('gh', `echo '{"tagName":"v2","publishedAt":"2021-01-01T00:00:00Z"}'`);
  executable('launch', 'printf "%s\\n" "$@" > "$LAUNCH_ARGS"\necho wf-import-findings-loop-0123456789ab');

  const env = { ...process.env, PATH: `${root}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'out.json'), LAUNCH_ARGS: path.join(root, 'launch-args') };
  execFileSync(process.execPath, [path.resolve(import.meta.dirname, '../supervise.mjs'), '--sites', 'agency', '--runs', root, '--launcher', path.join(root, 'launch'), '--repo', root], { env });
  const [decision] = JSON.parse(fs.readFileSync(env.HOMEBOY_STEP_OUTPUT, 'utf8')).decisions;
  assert.equal(decision.action, 'launch');
  assert.equal(decision.slug, 'agency-s7');
  assert.deepEqual(fs.readFileSync(env.LAUNCH_ARGS, 'utf8').trimEnd().split('\n'), ['--by', 'supervisor', 'agency', 'agency-s7']);
});

test('the supervisor relaunches an unlisted scored chain with its recorded URL', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'supervisor-url-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const tools = path.resolve(import.meta.dirname, '..');
  const site = 'unlisted-site';
  const url = 'https://example.test/source/?a=1&b=2';
  const sites = JSON.parse(fs.readFileSync(path.join(tools, 'sites.json'), 'utf8'));
  assert.ok(!Object.hasOwn(sites, site));

  const at = '2020-01-01T00:00:00Z';
  const git = (...argv) => execFileSync('git', ['-C', root, ...argv], { env: { ...process.env, GIT_AUTHOR_DATE: at, GIT_COMMITTER_DATE: at } });
  git('init', '-q', '-b', 'main');
  git('-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', 'base', '--allow-empty');
  git('remote', 'add', 'origin', root);

  const scored = { instance: 'wf-import-findings-loop-aaaaaaaaaaaa', workflow: 'import-findings-loop', status: 'succeeded' };
  const tail = { ...scored, instance: 'wf-import-findings-loop-bbbbbbbbbbbb', parent: scored.instance, status: 'failed' };
  const executable = (name, script) => fs.writeFileSync(path.join(root, name), `#!/bin/sh\n${script}\n`, { mode: 0o755 });
  executable('homeboy', `case "$*" in
  'runs list --kind workflow') echo '${JSON.stringify({ data: { entities: [scored, tail] } })}' ;;
  'runs show ${tail.instance} --format json') echo '${JSON.stringify({ success: false, data: { ...tail, inputs: { url, slug: `${site}-s1` } } })}'; exit 1 ;;
  *) exit 2 ;;
esac`);
  fs.utimesSync(path.join(root, 'homeboy'), new Date(at), new Date(at));
  executable('gh', `echo '{"tagName":"v1","publishedAt":"${at}"}'`);
  executable('launch', 'printf "%s\\n" "$@" > "$LAUNCH_ARGS"\necho wf-import-findings-loop-0123456789ab');
  fs.writeFileSync(path.join(root, `${site}-s1-scoreboard.jsonl`), JSON.stringify({ at, iteration: 1, instance: scored.instance, solved: false, blocker_count: 1, occurrences: 1 }));

  const env = { ...process.env, PATH: `${root}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'out.json'), LAUNCH_ARGS: path.join(root, 'launch-args') };
  execFileSync(process.execPath, [path.join(tools, 'supervise.mjs'), '--sites', site, '--runs', root, '--launcher', path.join(root, 'launch'), '--repo', root], { env });
  const [decision] = JSON.parse(fs.readFileSync(env.HOMEBOY_STEP_OUTPUT, 'utf8')).decisions;
  assert.equal(decision.action, 'launch');
  assert.equal(decision.slug, `${site}-s2`);
  assert.deepEqual(fs.readFileSync(env.LAUNCH_ARGS, 'utf8').trimEnd().split('\n'), ['--by', 'supervisor', url, `${site}-s2`]);
});

test('the supervisor watches excepted issues for owning-repo fixes and held PRs for releases', (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'supervisor-owner-fix-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const old = '2001-01-01T00:00:00Z';
  const stopped = '2010-01-01T00:00:00Z';
  const after = '2010-01-02T00:00:00Z';
  const git = (...argv) => execFileSync('git', ['-C', root, ...argv], { env: { ...process.env, GIT_AUTHOR_DATE: old, GIT_COMMITTER_DATE: old } });
  git('init', '-q', '-b', 'main');
  git('-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', 'base', '--allow-empty');
  git('remote', 'add', 'origin', root);

  const tools = path.resolve(import.meta.dirname, '..');
  const github = 'Automattic/blocks-engine';
  const issue = `https://github.com/${github}/issues/6126`;
  const pr = `https://github.com/${github}/pull/8298`;
  const pulls = path.join(root, 'pulls.json');
  const executable = (name, script) => fs.writeFileSync(path.join(root, name), `#!/bin/sh\n${script}\n`, { mode: 0o755 });
  executable('gh', `case "$1 $2" in
  "issue view") echo '{"state":"OPEN","comments":[]}' ;;
  "release view") echo '{"tagName":"v1","publishedAt":"${old}"}' ;;
  "api --hostname") echo bot ;;
  "pr view") cat '${root}/pr-comments.json' ;;
  "pr list")
    if [ "$4" = '${github}' ]; then
      [ "$5 $6 $7 $8" = '--state merged --base trunk' ] || exit 1
      cat "$OWNER_PULLS"
    else
      echo '[]'
    fi ;;
  *) exit 1 ;;
esac`);
  executable('homeboy', `echo '{"data":{"entities":[]}}'`);
  fs.utimesSync(path.join(root, 'homeboy'), new Date(old), new Date(old));
  executable('launch', 'echo wf-import-findings-loop-0123456789ab');

  const runs = path.join(root, 'runs');
  const triage = path.join(runs, 'site-s30-p1-triage');
  fs.mkdirSync(triage, { recursive: true });
  const item = { issue_url: issue, repo: 'blocks-engine', excepted: { reason: 'accepted by design round' } };
  fs.writeFileSync(path.join(triage, 'triage.json'), JSON.stringify({ continue: false, idle: null, tracked: [item], excepted: [{ issue_url: issue, ...item.excepted }] }));
  fs.writeFileSync(path.join(runs, 'site-s30-scoreboard.jsonl'), JSON.stringify({ at: stopped, iteration: 1, instance: 'wf-a', solved: false, blocker_count: 1, occurrences: 1, excepted: [issue] }));
  const out = path.join(root, 'out.json');
  const env = { ...process.env, PATH: `${root}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: out, OWNER_PULLS: pulls };
  for (const [name, details, strikes, action] of [
    ['a Refs mention after the stop', { body: 'Refs: #6126', mergedAt: after }, 2, 'launch'],
    ['a full issue URL among multiple Refs', { body: `Refs #6107, \`${issue}\``, mergedAt: after }, 0, 'launch'],
    ['a closing reference after the stop', { closingIssuesReferences: [{ url: issue }], mergedAt: after }, 0, 'launch'],
    ['an unrelated merged PR', { body: 'Refs #61260\nDiscussed #6126 in review.', mergedAt: after }, 0, 'report'],
    ['a linking PR merged before the stop', { body: `Refs ${issue}`, mergedAt: old }, 0, 'report'],
  ]) {
    fs.writeFileSync(pulls, JSON.stringify([{ url: pr, ...details }]));
    fs.writeFileSync(path.join(runs, '.supervisor.json'), JSON.stringify({ sites: { site: { strikes } }, reported: [] }));
    execFileSync('node', [path.join(tools, 'supervise.mjs'), '--sites', 'site', '--runs', runs, '--launcher', path.join(root, 'launch'), '--repo', root], { env });
    const [decision] = JSON.parse(fs.readFileSync(out, 'utf8')).decisions;
    assert.equal(decision.action, action, name);
    if (action === 'launch') {
      assert.equal(decision.slug, 'site-s31', name);
      assert.ok(decision.message.includes(`${pr} links ${issue}`), name);
    }
  }

  fs.writeFileSync(pulls, '[]');
  fs.writeFileSync(path.join(triage, 'triage.json'), JSON.stringify({ continue: false, tracked: [{ ...item, held_on: [pr] }] }));
  for (const [body, login, createdAt, action] of [
    ['Decision: hold', 'bot', after, 'report'],
    ['Decision: release', 'outsider', after, 'report'],
    ['Decision: release', 'bot', old, 'report'],
    ['Decision: release', 'bot', after, 'launch'],
  ]) {
    fs.writeFileSync(path.join(root, 'pr-comments.json'), JSON.stringify({ comments: [{ body, author: { login }, createdAt }] }));
    fs.writeFileSync(path.join(runs, '.supervisor.json'), JSON.stringify({ sites: {}, reported: [] }));
    execFileSync('node', [path.join(tools, 'supervise.mjs'), '--sites', 'site', '--runs', runs, '--launcher', path.join(root, 'launch'), '--repo', root], { env });
    const [decision] = JSON.parse(fs.readFileSync(out, 'utf8')).decisions;
    assert.equal(decision.action, action, `${body} by ${login} at ${createdAt}`);
    if (action === 'launch') assert.ok(decision.message.includes(`release on ${pr}`));
  }
});
