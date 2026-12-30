// SSI#3766: Homeboy stopped posting Cook notes, so a Cook that ended without a
// pull request left nothing on its issue: its decision (`Decision: accept`,
// `check-right reroute ...`) was lost and the next pass Cooked the item again.
// The cook_note step posts the loop's own note from the Cook's review form, and
// every reader takes it like the Homeboy note it replaces.
import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { cookHistory, cookNoteOf, designScope, COOK_NOTE, DESIGN_NOTICE } from '../lib.mjs';
import { stoppedCook } from '../triage-history.mjs';
import { isGuidance } from '../supervise.mjs';
import { declareSite } from '../public-text.mjs';

const loop = path.resolve(import.meta.dirname, '..');
const fixtures = path.join(import.meta.dirname, 'fixtures', 'cook-note');
const instance = 'wf-import-findings-loop-c74ac757232e';
const site = 'https://sdnunca.test/';
const toolsIssue = 'https://github.com/Automattic/static-site-importer/issues/3700';
const ownerIssue = 'https://github.com/Automattic/blocks-engine/issues/6126';
const reworkPr = 'https://github.com/Automattic/blocks-engine/pull/6200';
const cook = (n) => `${instance}-cook-i1-n${n}-a1`;

// Stand-ins for the two CLIs the step calls: homeboy answers from recorded
// envelopes, gh keeps each task's comments in a state file.
const FAKE_HOMEBOY = `#!/usr/bin/env node
const fs = require('fs'), path = require('path');
const dir = process.env.FAKE_DIR, [a, b, id] = process.argv.slice(2);
const read = (f) => JSON.parse(fs.readFileSync(path.join(dir, f), 'utf8'));
if (a === 'runs' && b === 'show') { process.stdout.write(JSON.stringify({ data: read('run.json') })); process.exit(0); }
if (a === 'agent-task' && b === 'status') { process.stdout.write(JSON.stringify({ data: { terminal_outcome: read('status.json')[id] ?? null } })); process.exit(0); }
if (a === 'agent-task' && b === 'review') { process.stdout.write(fs.readFileSync(read('reviews.json')[id], 'utf8')); process.exit(0); }
process.exit(1);
`;
const FAKE_GH = `#!/usr/bin/env node
const fs = require('fs'), path = require('path');
const state = path.join(process.env.FAKE_DIR, 'comments.json');
const all = fs.existsSync(state) ? JSON.parse(fs.readFileSync(state, 'utf8')) : {};
const [kind, op, url, , body] = process.argv.slice(2);
if (kind === 'api') { process.stdout.write('loop-bot\\n'); process.exit(0); }
if (op === 'view') { process.stdout.write(JSON.stringify({ comments: all[url] || [] })); process.exit(0); }
if (op === 'comment') {
  all[url] = [...(all[url] || []), { author: { login: 'loop-bot' }, authorAssociation: 'NONE', createdAt: '2026-12-05T09:30:00Z', body }];
  fs.writeFileSync(state, JSON.stringify(all));
  fs.appendFileSync(path.join(process.env.FAKE_DIR, 'posts.log'), kind + ' ' + url + '\\n');
  process.exit(0);
}
process.exit(1);
`;

function stage(root, { runStep = 'cook', argStep, reworkOutcome = { kind: 'gate_refused' }, url } = {}) {
  const bin = path.join(root, 'bin');
  const dir = path.join(root, 'fake');
  fs.mkdirSync(bin);
  fs.mkdirSync(dir);
  fs.writeFileSync(path.join(bin, 'homeboy'), FAKE_HOMEBOY, { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'gh'), FAKE_GH, { mode: 0o755 });
  // Four Cooks: two stopped without a pull request, one published, one
  // reworked a pull request and stopped.
  fs.writeFileSync(path.join(dir, 'run.json'), JSON.stringify({ steps: { [runStep]: { items: [0, 1, 2, 3].map((n) => ({ run_id: cook(n), outcome: 'succeeded' })) } } }));
  fs.writeFileSync(path.join(dir, 'status.json'), JSON.stringify({
    [cook(0)]: { kind: 'no_change' },
    [cook(1)]: { kind: 'agent_declined' },
    [cook(2)]: { kind: 'published', pr: 'https://github.com/Automattic/blocks-engine/pull/6300' },
    [cook(3)]: reworkOutcome,
  }));
  fs.writeFileSync(path.join(dir, 'reviews.json'), JSON.stringify({
    [cook(0)]: path.join(fixtures, 'review-check-right.json'),
    [cook(1)]: path.join(fixtures, 'review-accept.json'),
    [cook(3)]: path.join(fixtures, 'review-accept.json'),
  }));
  const triage = path.join(root, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ url, cook_items: [
    { signature: 'a', issue_url: toolsIssue, task_url: toolsIssue },
    { signature: 'b', issue_url: ownerIssue, task_url: ownerIssue },
    { signature: 'c', issue_url: ownerIssue, task_url: ownerIssue },
    { signature: 'd', issue_url: ownerIssue, task_url: reworkPr },
  ] }));
  const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, FAKE_DIR: dir, HOMEBOY_STEP_OUTPUT: path.join(root, 'out.json') };
  const run = () => {
    execFileSync('node', [path.join(loop, 'cook-note.mjs'), '--instance', instance, '--triage', triage, ...(argStep ? ['--step', argStep] : [])], { env, stdio: 'ignore' });
    return JSON.parse(fs.readFileSync(env.HOMEBOY_STEP_OUTPUT, 'utf8'));
  };
  const comments = () => JSON.parse(fs.readFileSync(path.join(dir, 'comments.json'), 'utf8'));
  const posts = () => fs.readFileSync(path.join(dir, 'posts.log'), 'utf8').trim().split('\n');
  return { run, comments, posts };
}

test('the cook_note step posts one note per Cook that ended without a pull request, once', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-note-'));
  try {
    const { run, comments, posts } = stage(root);
    const first = run();
    assert.equal(first.posted, 3);
    assert.deepEqual(first.cooks.map((c) => c.result), ['posted', 'posted', 'skipped', 'posted']);
    const review = (file) => JSON.parse(fs.readFileSync(path.join(fixtures, file), 'utf8')).data.review_form.summary;
    assert.deepEqual(comments()[toolsIssue].map((c) => c.body), [`<!-- import-loop:cook-note ${cook(0)} -->\n${review('review-check-right.json')}`]);
    assert.deepEqual(comments()[ownerIssue].map((c) => c.body), [`<!-- import-loop:cook-note ${cook(1)} -->\n${review('review-accept.json')}`]);
    // A rework's note goes on the pull request it worked, as Homeboy's did.
    assert.deepEqual(comments()[reworkPr].map((c) => c.body), [`<!-- import-loop:cook-note ${cook(3)} -->\n${review('review-accept.json')}`]);
    assert.deepEqual(posts(), [`issue ${toolsIssue}`, `issue ${ownerIssue}`, `pr ${reworkPr}`]);

    // A rerun finds every note and posts nothing.
    const second = run();
    assert.equal(second.posted, 0);
    assert.deepEqual(second.cooks.map((c) => c.result), ['noted', 'noted', 'skipped', 'noted']);
    assert.equal(posts().length, 3);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

// SSI#3776: import-failure Cooks run in `cook_import_failed`; `--step` picks
// the Cook step whose items get notes, `cook` by default.
test('--step selects the Cook step whose Cooks get notes', () => {
  const cases = [
    { name: 'default reads the cook step', runStep: 'cook', argStep: undefined, step: 'cook', posted: 3 },
    { name: 'explicit cook step', runStep: 'cook', argStep: 'cook', step: 'cook', posted: 3 },
    { name: 'import-failure Cooks', runStep: 'cook_import_failed', argStep: 'cook_import_failed', step: 'cook_import_failed', posted: 3 },
    { name: 'another step\'s Cooks are not noted', runStep: 'cook', argStep: 'cook_import_failed', step: 'cook_import_failed', posted: 0 },
    { name: 'the default ignores import-failure Cooks', runStep: 'cook_import_failed', argStep: undefined, step: 'cook', posted: 0 },
    { name: 'infrastructure failure gets no note', step: 'cook', posted: 2, reworkOutcome: { kind: 'infrastructure', error_code: 'runner.lab_unavailable' }, reworkReason: 'infrastructure: runner.lab_unavailable' },
    { name: 'agent failure still gets a note', step: 'cook', posted: 3, reworkOutcome: { kind: 'agent_failed' } },
  ];
  for (const { name, runStep, argStep, step, posted, reworkOutcome, reworkReason } of cases) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-note-'));
    try {
      const { run, posts } = stage(root, { runStep, argStep, reworkOutcome });
      const out = run();
      assert.equal(out.step, step, name);
      assert.equal(out.posted, posted, name);
      assert.deepEqual(out.cooks.map((c) => c.result), posted ? ['posted', 'posted', 'skipped', reworkReason ? 'skipped' : 'posted'] : [], name);
      assert.equal(out.cooks.at(-1)?.reason, reworkReason, name);
      if (posted) assert.deepEqual(posts(), [`issue ${toolsIssue}`, `issue ${ownerIssue}`, ...(reworkReason ? [] : [`pr ${reworkPr}`])], name);
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  }
});

// A deliberate "blocked" verdict is an answer (here a reroute), though Homeboy
// settles it as infrastructure (Extra-Chill/homeboy#21290). Skipped, the next
// pass Cooked the same finding again and nothing was filed where it belongs.
test('a Cook settled as infrastructure gets its note when its form declares a verdict', () => {
  for (const [form, result] of [
    [{ completion: 'complete', no_change: { verdict: 'blocked', next_action: 'fix the capture' }, summary: 'Decision: reroute data-liberation-agent\nThe reference is wrong.' }, 'posted'],
    [{ completion: 'incomplete', no_change: { verdict: 'blocked' }, summary: 'Half a report.' }, 'skipped'],
    [{ completion: 'complete', summary: 'No verdict.' }, 'skipped'],
  ]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-note-'));
    try {
      const { run, comments } = stage(root, { url: site, reworkOutcome: { kind: 'infrastructure', error_code: 'terminal_without_delivery' } });
      const review = path.join(root, 'review.json');
      fs.writeFileSync(review, JSON.stringify({ data: { review_form: form } }));
      const reviews = path.join(root, 'fake', 'reviews.json');
      fs.writeFileSync(reviews, JSON.stringify({ ...JSON.parse(fs.readFileSync(reviews, 'utf8')), [cook(3)]: review }));
      assert.equal(run().cooks[3].result, result);
      if (result !== 'posted') continue;
      declareSite({ site, runs: path.dirname(root) });
      const { rerouted, failed } = cookHistory(comments()[reworkPr], site);
      assert.equal(rerouted?.repo, 'data-liberation-agent');
      assert.equal(failed, 0);
    } finally { declareSite({ site: null }); fs.rmSync(root, { recursive: true, force: true }); }
  }
});

test('a cook step note names the site and pass its decision counts for; an import failure\'s does not', () => {
  for (const [step, named] of [['cook', true], ['cook_import_failed', false]]) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-note-'));
    try {
      const { run, comments } = stage(root, { runStep: step, argStep: step, url: site });
      run();
      const [{ body }] = comments()[toolsIssue];
      // The site by its public id (public-text.test.mjs), never its URL.
      const { site: noted, ...scope } = JSON.parse(body.match(/^<!-- import-loop:cook-note \S+ (\{.*\}) -->\n/)?.[1] ?? '{}');
      assert.ok(body.startsWith(`<!-- import-loop:cook-note ${cook(0)} `), step);
      assert.match(noted ?? 'none', named ? /^site-[0-9a-f]{12}$/ : /^none$/, step);
      assert.deepEqual(scope, named ? { instance } : {}, step);
      // Every reader still finds it by its Cook id, and a rerun posts nothing.
      assert.equal(cookNoteOf(body, cook(0)), true);
      assert.equal(isGuidance(body), false);
      assert.equal(run().posted, 0);
    } finally { fs.rmSync(root, { recursive: true, force: true }); }
  }
});

test('a Cook Homeboy already noted gets no loop note', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-note-'));
  try {
    const { run, comments } = stage(root);
    const state = path.join(root, 'fake', 'comments.json');
    fs.writeFileSync(state, JSON.stringify({ [toolsIssue]: [{ author: { login: 'loop-bot' }, createdAt: '2026-12-05T09:10:00Z', body: `${COOK_NOTE}${cook(0)} -->\n**Summary:** stopped` }] }));
    assert.deepEqual(run().cooks.map((c) => c.result), ['noted', 'posted', 'skipped', 'posted']);
    assert.equal(comments()[toolsIssue].length, 1);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});

test('readers take the loop note exactly as the Homeboy note it replaces', () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'cook-note-'));
  try {
    const { run, comments } = stage(root);
    run();
    const posted = comments();
    // The same decision, as Homeboy used to write it under the same Cook id.
    const asHomeboy = (comment) => ({ ...comment, body: comment.body.replace(/^<!-- import-loop:cook-note (\S+) -->\n/, `${COOK_NOTE}$1 -->\n**Summary:** `) });
    const at = (minute, body) => ({ createdAt: `2026-12-05T09:${minute}:00Z`, body });

    // A tools-lane Cook's check-right reroute, no design round.
    const tools = posted[toolsIssue];
    // The note quotes its own body; everything else matches.
    const withoutNote = ({ rerouted, ...rest }) => ({ ...rest, rerouted: rerouted && { ...rerouted, note: undefined } });
    const checkRight = withoutNote(cookHistory(tools, site));
    assert.equal(checkRight.rerouted.repo, 'blocks-engine');
    assert.equal(checkRight.rerouted.issue, ownerIssue);
    assert.equal(checkRight.rerouted.checkRight, true);
    assert.deepEqual(checkRight, withoutNote(cookHistory(tools.map(asHomeboy), site)));

    // A design round's accept, scoped to this pass's instance.
    const design = at('20', `${DESIGN_NOTICE}\n${designScope({ site, instance })}\nDesign round 1 of 2.`);
    const owner = [design, ...posted[ownerIssue]];
    const accepted = cookHistory(owner, site);
    assert.equal(accepted.accepted, true);
    assert.deepEqual(accepted, cookHistory([design, ...posted[ownerIssue].map(asHomeboy)], site));

    // Notes from both eras count alike toward the cap.
    const stopped = (key, minute, loopNote) => at(minute, loopNote ? `<!-- import-loop:cook-note ${key} -->\nstopped` : `${COOK_NOTE}${key} -->\nstopped`);
    assert.equal(cookHistory([stopped('wf-x', '01', false), stopped('wf-y', '02', true)], site).failed, 2);

    // A stopped Cook's note anchors guidance by its Cook id; neither note is guidance.
    const outcome = { terminal: 'no_change', pass: path.join(root, 'none-p1'), signature: 'b', run: cook(1), at: '2026-12-05T09:00:00Z' };
    const before = at('10', 'Try narrowing the wrapper collapse.');
    assert.equal(stoppedCook(outcome, [before, ...posted[ownerIssue]]).guidanceAfterStop, false);
    assert.equal(stoppedCook(outcome, [before, ...posted[ownerIssue].map(asHomeboy)]).guidanceAfterStop, false);
    assert.equal(stoppedCook(outcome, [...posted[ownerIssue], at('40', 'Try narrowing the wrapper collapse.')]).guidanceAfterStop, true);
    assert.equal(isGuidance(posted[ownerIssue][0].body), false);
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
