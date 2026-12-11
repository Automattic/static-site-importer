// Homeboy runs every step and Cook. A chain whose Cook Homeboy refused before
// dispatch stopped with its blocker unchanged, and the supervisor waited on
// tools, releases or guidance only: the Homeboy fix never relaunched it. Only
// such a chain relaunches on an upgrade (supervisor.test.mjs covers the rest).
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';

const loop = path.resolve(import.meta.dirname, '..');
const old = new Date('2001-01-01T00:00:00Z');

test('the supervisor relaunches a chain Homeboy mechanics stopped once Homeboy is upgraded', () => {
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'supervisor-homeboy-')));
  try {
    const tools = path.join(root, 'pin', 'lab', 'import-loop');
    fs.cpSync(loop, tools, { recursive: true, filter: (src) => !src.includes(`${path.sep}tests`) });
    // The tools checkout last changed long before the chain scored.
    const repo = path.join(root, 'repo');
    fs.mkdirSync(path.join(repo, 'lab', 'import-loop'), { recursive: true });
    fs.writeFileSync(path.join(repo, 'lab', 'import-loop', 'x'), '');
    const date = { GIT_AUTHOR_DATE: old.toISOString(), GIT_COMMITTER_DATE: old.toISOString() };
    for (const argv of [['init', '-q', '-b', 'main'], ['add', '-A'], ['-c', 'user.email=t@localhost', '-c', 'user.name=t', 'commit', '-qm', 'tools'], ['remote', 'add', 'origin', repo], ['fetch', '-q', 'origin']]) execFileSync('git', ['-C', repo, ...argv], { env: { ...process.env, ...date } });
    const bin = path.join(root, 'bin');
    fs.mkdirSync(bin);
    fs.writeFileSync(path.join(bin, 'gh'), `#!/bin/sh\necho '{"tagName":"v1","publishedAt":"${old.toISOString()}"}'\n`, { mode: 0o755 });
    const homeboy = path.join(bin, 'homeboy');
    fs.writeFileSync(homeboy, '#!/bin/sh\n[ "$1" = --version ] && { echo "homeboy 9.9.9"; exit; }\necho \'{"data":{"entities":[]}}\'\n', { mode: 0o755 });
    const launcher = path.join(root, 'launch.sh');
    fs.writeFileSync(launcher, '#!/bin/sh\necho wf-import-findings-loop-0123456789ab\n', { mode: 0o755 });
    const runs = path.join(root, 'runs');
    fs.mkdirSync(runs);
    fs.writeFileSync(path.join(runs, 'site-s1-scoreboard.jsonl'), `${JSON.stringify({ at: '2010-01-01T00:00:00Z', iteration: 3, instance: 'wf-import-findings-loop-aaaaaaaaaaaa', solved: false, blocker_count: 1, occurrences: 1, cook_failures: { mechanics: 1 } })}\n`);
    const out = path.join(root, 'out.json');
    const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: out };
    const tick = () => {
      execFileSync('node', [path.join(tools, 'supervise.mjs'), '--sites', 'site', '--runs', runs, '--launcher', launcher, '--repo', repo], { env, stdio: 'ignore' });
      return JSON.parse(fs.readFileSync(out, 'utf8')).decisions[0];
    };
    // Homeboy unchanged since the chain scored: the chain waits.
    fs.utimesSync(homeboy, old, old);
    assert.equal(tick().action, 'report');
    // Homeboy upgraded since: relaunch, saying why.
    fs.utimesSync(homeboy, new Date(), new Date());
    const decision = tick();
    assert.equal(decision.action, 'launch');
    assert.match(decision.message, /Homeboy upgraded \(homeboy 9\.9\.9\)/);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
