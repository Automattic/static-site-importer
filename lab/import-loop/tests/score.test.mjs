// score.mjs driven end to end: a pass's triage.json in, its scoreboard line
// and status page out. Homeboy and Studio are stand-ins that answer nothing,
// so every Homeboy read records null and retention finds no sites.
import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const score = new URL('../score.mjs', import.meta.url).pathname;

function runScore(t, triage) {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'score-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const bin = path.join(runs, 'bin');
  fs.mkdirSync(bin);
  fs.writeFileSync(path.join(bin, 'homeboy'), '#!/usr/bin/env bash\nexit 1\n', { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'studio'), '#!/usr/bin/env bash\nexit 1\n', { mode: 0o755 });
  fs.mkdirSync(path.join(runs, 'site-p1-triage'));
  fs.writeFileSync(path.join(runs, 'site-p1-triage', 'triage.json'), JSON.stringify(triage));
  const result = spawnSync('node', [score, '--instance', 'wf-test', '--runs', runs, '--slug', 'site', '--iteration', '1'], {
    cwd: path.dirname(score),
    encoding: 'utf8',
    env: { ...process.env, PATH: `${bin}:${process.env.PATH}`, IMPORT_LOOP_STUDIO: path.join(bin, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(runs, 'home'), HOMEBOY_STEP_OUTPUT: path.join(runs, 'step.json') },
  });
  assert.equal(result.status, 0, result.stderr);
  assert.doesNotMatch(result.stderr, /\[score\] skipped/);
  const board = fs.readFileSync(path.join(runs, 'site-scoreboard.jsonl'), 'utf8').trim().split('\n').map((l) => JSON.parse(l));
  return { line: board.at(-1), status: fs.readFileSync(path.join(runs, 'site-status.md'), 'utf8') };
}

test('the scoreboard lists each excepted issue once, in first-seen order', (t) => {
  const a = 'https://github.com/Automattic/blocks-engine/issues/6126';
  const b = 'https://github.com/Automattic/blocks-engine/issues/6107';
  const { line, status } = runScore(t, {
    continue: false,
    excepted: [
      { signature: '62c5ece57f35', issue_url: a },
      { signature: '7cbc29500fc7', issue_url: a },
      { signature: 'aaaaaaaaaaaa', issue_url: b },
    ],
  });
  assert.deepEqual(line.excepted, [a, b]);
  assert.match(status, new RegExp(`every remaining blocker is excepted \\(${a} ${b}\\)`));
});
