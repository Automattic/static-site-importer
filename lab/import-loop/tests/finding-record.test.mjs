// SSI#4314: the page content of a site that is no public demo stays out of
// GitHub. The loop keeps the full finding, issue text and Cook decisions in its
// runs directory and reads them back from there.
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { after, before, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { warningsNote } from '../corpus-check.mjs';
import { publicDecision, reasonFacts } from '../finding-record.mjs';
import { issueBody } from '../import-failure.mjs';
import { LOOP_DISCLOSURE } from '../lib.mjs';
import { declareSite } from '../public-text.mjs';
import { sweep } from '../retain.mjs';

const repo = fileURLToPath(new URL('../../../', import.meta.url));
const repos = JSON.parse(fs.readFileSync(new URL('../repos.json', import.meta.url), 'utf8'));
const demos = JSON.parse(fs.readFileSync(new URL('../sites.json', import.meta.url), 'utf8'));
const client = JSON.parse(fs.readFileSync(new URL('../compare-client.json', import.meta.url), 'utf8'));
const PRIVATE = 'https://plumwick-lantern.test/';
const DEMO = demos.bizcasual.url;
const ISSUE = `https://github.com/${repos['blocks-engine'].github}/issues/7`;
const signature = '123456abcdef';
const HEADING = 'Forty lanterns above the plum orchard';
const ROUTE = '/orchard-evenings/';
const ASSET = 'https://cdn.imagined-assets.test/lantern-row.webp';
const FAILURE = 'heading 212px !== source 96';
const SUBJECT = 'section.orchard-hero > h2';
const CONTENT = [HEADING, 'orchard-evenings', ASSET, FAILURE, SUBJECT, '<h2', '<marquee'];
const REASON = `The import renders "${HEADING}" at ${ROUTE} with ${ASSET}; the output is right.`;

let tools;
// The loop's own checkout with one more predicate, so a real reduction runs without WordPress.
before(() => {
  tools = fs.mkdtempSync(path.join(os.tmpdir(), 'record-tools-'));
  for (const dir of ['lab', 'lib', 'tools', 'package.json']) fs.cpSync(path.join(repo, dir), path.join(tools, dir), { recursive: true });
  fs.symlinkSync(path.join(repo, 'node_modules'), path.join(tools, 'node_modules'));
  fs.writeFileSync(path.join(tools, 'lab/import-loop/predicates/marquee_kept.mjs'), `
    import fs from 'node:fs';
    process.exit(/<marquee[^>]*><h2>.*orchard/.test(fs.readFileSync(process.argv[3], 'utf8')) ? 0 : 1);
  `);
  const git = (...argv) => execFileSync('git', ['-C', tools, '-c', 'user.name=loop', '-c', 'user.email=loop@example.test', '-c', 'commit.gpgsign=false', ...argv]);
  git('init', '-q');
  git('add', 'lab', 'lib', 'tools', 'package.json');
  git('commit', '-qm', 'tools');
});
after(() => fs.rmSync(tools, { recursive: true, force: true }));

const FAKE_GH = `#!/usr/bin/env node
const fs = require('fs'), path = require('path');
const a = process.argv.slice(2), dir = process.env.FAKE_DIR, file = path.join(dir, 'issue.json');
const issue = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
const say = (value) => console.log(typeof value === 'string' ? value : JSON.stringify(value));
const save = (value) => fs.writeFileSync(file, JSON.stringify(value));
const option = (name) => a[a.indexOf(name) + 1];
const log = (text) => fs.appendFileSync(path.join(dir, 'sent.jsonl'), JSON.stringify(text) + '\\n');
const author = { login: 'loop-bot' };
if (a[0] === 'api') say(a[1] === '--hostname' ? 'loop-bot' : 'f'.repeat(40));
else if (a[0] === 'search') say(issue ? [issue] : []);
else if (a[1] === 'list') say([]);
else if (a[1] === 'create') {
  const body = fs.readFileSync(option('--body-file'), 'utf8');
  log(option('--title')); log(body);
  save({ url: '${ISSUE}', number: 7, state: 'open', repository: { name: 'blocks-engine' }, author, body, comments: [] });
  say('${ISSUE}');
} else if (a[1] === 'comment') {
  log(option('--body'));
  save({ ...issue, comments: [...issue.comments, { author, createdAt: new Date().toISOString(), body: option('--body') }] });
} else if (a[1] === 'view') say({ closedByPullRequestsReferences: [], ...issue });
else { console.error('Unexpected gh call: ' + a.join(' ')); process.exit(1); }
`;
const FAKE_HOMEBOY = `#!/usr/bin/env node
const a = process.argv.slice(2);
console.log(JSON.stringify({ data: a[0] === 'runs' ? { steps: { cook: { items: [{ run_id: 'cook-1' }] } } }
  : a[1] === 'status' ? { terminal_outcome: { kind: 'no_change' } } : { review_form: { summary: process.env.FAKE_SUMMARY } } }));
`;

function loop(t, site) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'finding-record-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const bin = path.join(root, 'bin'), runs = path.join(root, 'runs');
  fs.mkdirSync(bin);
  fs.writeFileSync(path.join(bin, 'gh'), FAKE_GH, { mode: 0o755 });
  fs.writeFileSync(path.join(bin, 'homeboy'), FAKE_HOMEBOY, { mode: 0o755 });
  const clone = (name) => path.join(runs, 'clones', repos[name].github.split('/')[1]);
  for (const name of new Set(['blocks-engine', 'static-site-importer', client.owner_repo])) execFileSync('git', ['init', '-q', clone(name)]);
  const capture = path.join(root, new URL(site).hostname);
  fs.mkdirSync(path.join(capture, 'website', ROUTE), { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ producer: { name: 'data-liberation-agent', version: '0.49.4' } }));
  const page = `<!doctype html><html><body><p>Unrelated words</p><marquee class="row"><h2>${HEADING}</h2><img src="${ASSET}"></marquee></body></html>`;
  for (const route of ['/', ROUTE]) fs.writeFileSync(path.join(capture, 'website', route, 'index.html'), page);
  const plugin = 'static-site-importer/static-site-importer.php';
  fs.mkdirSync(path.join(root, 'static-site-importer'));
  fs.writeFileSync(path.join(root, plugin), '<?php\n/**\n * Version: 1.2.3\n */\n');
  execFileSync('zip', ['-q', path.join(root, 'release.zip'), plugin], { cwd: root });
  const findings = path.join(root, 'findings.json');
  fs.writeFileSync(findings, JSON.stringify({ url: site, findings: [{
    signature, stage: 'visual', check: 'marquee_kept', subject: SUBJECT, owner_repo: 'blocks-engine', severity: 'blocker', measured: true,
    occurrences: [390, 1440].map((width) => ({ route: ROUTE, width, evidence: { count: 3, of: 40, failures: [FAILURE], image: ASSET } })),
  }] }));
  const trunk = 'e'.repeat(40);
  const env = { ...process.env, PATH: `${bin}${path.delimiter}${process.env.PATH}`, FAKE_DIR: root, LOOP_RUNS_DIR: runs, HOMEBOY_STEP_OUTPUT: path.join(root, 'step.json'), IMPORT_LOOP_STUDIO: path.join(root, 'studio'), FAKE_SUMMARY: `Decision: check-wrong\n${REASON}` };
  const run = (script, ...argv) => {
    const result = spawnSync(process.execPath, [path.join(tools, 'lab/import-loop', script), ...argv], { encoding: 'utf8', env });
    assert.equal(result.status, 0, result.stderr);
    return result;
  };
  const sent = () => fs.readFileSync(path.join(root, 'sent.jsonl'), 'utf8').trim().split('\n').map(JSON.parse);
  const issue = (change) => { const file = path.join(root, 'issue.json'), now = JSON.parse(fs.readFileSync(file, 'utf8')); if (change) fs.writeFileSync(file, JSON.stringify(change(now))); return now; };
  const pass = (n) => {
    const work = path.join(runs, `site-p${n}-triage`);
    fs.mkdirSync(path.join(work, `engine-${trunk}`, 'php-transformer'), { recursive: true });
    run('triage.mjs', '--findings', findings, '--source', root, '--blocks-engine', clone('blocks-engine'), '--trunk', trunk, '--ssi-zip', path.join(root, 'release.zip'), '--iteration', String(n), '--work', work);
    const triage = JSON.parse(fs.readFileSync(path.join(work, 'triage.json'), 'utf8'));
    const [cook] = triage.cook_items;
    const input = cook?.provider_evidence.map((value) => JSON.parse(value)).find(({ id }) => id === 'finding');
    return { triage, work, cook, prompt: cook && fs.readFileSync(cook.prompt.slice(1), 'utf8'), input: input && fs.readFileSync(input.source, 'utf8') };
  };
  const note = (n) => run('cook-note.mjs', '--instance', 'wf-1', '--triage', path.join(runs, `site-p${n}-triage`, 'triage.json'));
  return { root, runs, pass, note, sent, issue };
}

test('a private site\'s issue carries computed facts only; its Cook and later rounds get everything', (t) => {
  const { runs, pass, note, sent, issue } = loop(t, PRIVATE);
  const first = pass(1);
  const [title, body] = sent();
  for (const text of sent()) for (const content of CONTENT) assert.ok(!text.includes(content), `${content} in: ${text}`);
  assert.match(title, /^marquee kept: finding 123456abcdef on site-[0-9a-f]{12}$/);
  assert.match(body, /visual\/marquee_kept found 2 cell\(s\) on site-[0-9a-f]{12}/);
  assert.match(body, /\| 390 \| 1 \| count 3, of 40, failures 1 \|/);
  assert.match(body, /Loop signature: `123456abcdef`/);
  assert.ok(body.split('\n').includes(LOOP_DISCLOSURE));

  const record = JSON.parse(first.input);
  const kept = record.texts[record.issue_text].body;
  for (const content of CONTENT) assert.ok(JSON.stringify(kept).includes(JSON.stringify(content).slice(1, -1)), `${content} reaches the Cook`);
  assert.deepEqual(record.finding.occurrences.map(({ route }) => route), [ROUTE, ROUTE]);
  assert.match(kept, /## Reduced page[\s\S]*PREDICATE_TARGET=/);
  assert.match(first.prompt, /provider evidence `finding`/);
  assert.match(first.prompt, /invented content with the same structure/);

  // The Cook's decision is posted, its reasoning is kept.
  note(1);
  const posted = sent().at(-1);
  assert.match(posted, /^<!-- import-loop:cook-note cook-1 .*\nDecision: check-wrong\n/);
  for (const content of CONTENT) assert.ok(!posted.includes(content), content);

  // The next round reads the decision's full text and reuses the kept page.
  const before = sent().length;
  issue((now) => ({ ...now, comments: now.comments.map((comment) => ({ ...comment, body: comment.body.replace('Decision: check-wrong', 'Decision: narrow') })) }));
  const second = pass(2);
  assert.match(second.triage.tracked[0].rerouted_from, /issues\/7$/, 'the kept decision decides, not the posted line');
  const rerouted = sent().slice(before).join('\n');
  for (const content of CONTENT) assert.ok(!rerouted.includes(content), content);
  assert.match(rerouted, /> Decision: check-wrong/);
  const [id] = fs.readdirSync(path.join(runs, 'findings'));
  const now = JSON.parse(fs.readFileSync(path.join(runs, 'findings', id, `${signature}.json`), 'utf8'));
  assert.ok(now.texts[now.issue_text].body.includes(REASON), 'the tools issue\'s kept text quotes the full reason');
});

test('a later round\'s prompt holds an earlier Cook\'s full decision, and the kept page is its repro', (t) => {
  const { runs, pass, note, issue } = loop(t, PRIVATE);
  pass(1);
  note(1);
  // A scopeless note decides nothing: the finding is cooked again on its issue.
  const plain = (text) => text.replace(/^(<!-- import-loop:cook-note \S+) \{.*?\}/, '$1');
  issue((now) => ({ ...now, comments: now.comments.map((comment) => ({ ...comment, body: plain(comment.body) })) }));
  const [id] = fs.readdirSync(path.join(runs, 'findings'));
  const file = path.join(runs, 'findings', id, `${signature}.json`);
  const record = JSON.parse(fs.readFileSync(file, 'utf8'));
  for (const text of Object.values(record.texts)) text.body = plain(text.body);
  fs.writeFileSync(file, JSON.stringify(record));
  const second = pass(2);
  assert.ok(second.prompt.includes(REASON));
  const { repro } = second.triage.tracked[0];
  assert.ok(repro, 'the kept page is the acceptance repro');
  assert.match(fs.readFileSync(path.join(path.dirname(repro), 'source.html'), 'utf8'), /<marquee.*orchard/);
  // Without a record the issue is read as posted, as before records.
  fs.rmSync(path.join(runs, 'findings'), { recursive: true });
  assert.equal(pass(3).triage.tracked[0].repro, null);
});

test('a public demo\'s issue and Cook notes carry the full text', (t) => {
  const { pass, note, sent } = loop(t, DEMO);
  const { work } = pass(1);
  const [title, body] = sent();
  assert.equal(title, `marquee kept: ${SUBJECT}`);
  assert.equal(body, fs.readFileSync(path.join(work, signature, 'issue.md'), 'utf8'));
  for (const content of [HEADING, ROUTE, ASSET, FAILURE, '## Reduced page', 'PREDICATE_TARGET=']) assert.ok(body.includes(content), content);
  assert.doesNotMatch(body, /import-loop:kept/);
  note(1);
  assert.equal(sent().at(-1), `<!-- import-loop:cook-note cook-1 {"site":"${DEMO}","instance":"wf-1"} -->\nDecision: check-wrong\n${REASON}`);
});

test('an import failure\'s facts leave out the quoted errors', () => {
  const error = `Fatal error: cannot place ${ASSET}`;
  const inputs = { capture: { id: 'c'.repeat(40) }, importer: { id: 'v1.2.3' }, transformer: { id: 'e'.repeat(40) } };
  const at = { failure: { url: PRIVATE, attempts: 2, error, inputs }, signature, owner: 'blocks-engine', tools: 'abc', untrustedData: String, disclosure: LOOP_DISCLOSURE,
    bisect: { status: 'inconclusive', reason: 'no single input', probes: [{ axis: 'capture', from: 'a', to: 'b', outcome: 'failed', subject: error, reproduces: true }] } };
  assert.ok(issueBody(at).split(error).length === 3);
  const facts = issueBody({ ...at, facts: true });
  assert.ok(!facts.includes(ASSET));
  assert.match(facts, /\| capture \| `a` \| `b` \| failed \| yes \|/);
});

test('a confirmed head\'s warnings name a private site\'s blockers by check, a demo\'s by subject too', (t) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'record-warnings-'));
  t.after(() => { declareSite({ site: null }); fs.rmSync(runs, { recursive: true, force: true }); });
  const note = (site) => {
    declareSite({ site, runs });
    return warningsNote('a'.repeat(40), site, [{ signature, after: 2, excess: { before: 5, after: 9 } }], [{ signature, check: 'marquee_kept', subject: SUBJECT }]).split('\n').at(-1);
  };
  assert.equal(note(PRIVATE), `- marquee_kept \`${signature}\`: 2 occurrences, 5 -> 9 past the limit`);
  assert.equal(note(DEMO), `- marquee_kept (${SUBJECT}) \`${signature}\`: 2 occurrences, 5 -> 9 past the limit`);
});

test('a posted decision holds the decision and a target the loop knows', () => {
  for (const [text, line] of [
    [`Decision: accept, because ${HEADING}`, 'Decision: accept'],
    [`Decision: reroute blocks-engine ${HEADING}`, 'Decision: reroute blocks-engine'],
    [`Decision: reroute ${ISSUE} for ${ROUTE}`, 'Decision: reroute Automattic/blocks-engine#7'],
    [`Decision: check-right reroute blocks-engine\n${REASON}`, 'Decision: check-right reroute blocks-engine'],
    [`Decision: reroute orchard-evenings`, null],
    [REASON, null],
  ]) assert.equal(publicDecision(text), line, text);
  assert.equal(reasonFacts('an earlier Cook rerouted it to orchard-evenings, where it came from'), 'an earlier Cook rerouted it to an unknown repository, where it came from');
});

test('retention keeps a finding\'s record while one of its issues is open', (t) => {
  const runs = fs.mkdtempSync(path.join(os.tmpdir(), 'record-retention-'));
  t.after(() => fs.rmSync(runs, { recursive: true, force: true }));
  const dir = path.join(runs, 'findings', 'site-0123456789ab');
  fs.mkdirSync(dir, { recursive: true });
  const old = new Date(Date.now() - 30 * 86400e3);
  const write = (name, issues, at = old) => { const file = path.join(dir, `${name}.json`); fs.writeFileSync(file, JSON.stringify({ issues })); fs.utimesSync(file, at, at); };
  write('open', ['closed-1', 'open-1']);
  write('closed', ['closed-1']);
  write('unreadable', ['gone']);
  write('recent', ['closed-1'], new Date());
  fs.utimesSync(dir, old, old);
  fs.utimesSync(path.dirname(dir), old, old);
  const gh = (_issue, _view, url) => { if (url === 'gone') throw new Error('HTTP 502'); return JSON.stringify({ state: url.split('-')[0].toUpperCase() }); };
  assert.deepEqual(sweep(runs, 2, 7, gh).expired, [path.join('findings', 'site-0123456789ab', 'closed.json')]);
  assert.deepEqual(fs.readdirSync(dir).sort(), ['open.json', 'recent.json', 'unreadable.json']);
});
