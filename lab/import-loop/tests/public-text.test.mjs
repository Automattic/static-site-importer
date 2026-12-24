// SSI#4311: a site that is not a public demo is named on GitHub only by its id.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { cookHistory, CAP_NOTICE, DESIGN_NOTICE, designScope, loopCookNote, ownIssue, REROUTE_NOTICE, rerouteScope, REWORK_NOTE } from '../lib.mjs';
import { ghRunner } from '../gh.mjs';
import { importedNames } from '../imported-names.mjs';
import { importReceiptLog } from '../performance.mjs';
import { declareSite, namesInDiff, namingRule, publicId, publicText, redact, siteId, siteSecret, SITE_SECRET } from '../public-text.mjs';
import { issueEffects } from '../triage-issues.mjs';

const loop = new URL('../', import.meta.url);
const repos = JSON.parse(fs.readFileSync(new URL('repos.json', loop)));
const demos = JSON.parse(fs.readFileSync(new URL('sites.json', loop)));
const github = repos['static-site-importer'].github;
const secret = 'a'.repeat(64);
const site = 'https://example-bakery.test/';
const id = siteId(site, secret);
const NAME = /example-?bakery/i;
const tmp = (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'public-text-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  return root;
};

test('redact names a private site by its id and leaves other text alone', () => {
  assert.match(id, /^site-[0-9a-f]{12}$/);
  assert.notEqual(siteId(site, 'b'.repeat(64)), id);
  const same = (text) => [text, text];
  const cases = {
    [site]: [
      ['Pass 2 on https://example-bakery.test/ refuted it', `Pass 2 on ${id} refuted it`],
      ['HTTP://WWW.Example-Bakery.TEST/Menu?x=1', `${id}/Menu?x=1`],
      ['https%3A%2F%2Fexample-bakery.test%2Fmenu', `${id}%2Fmenu`],
      ['https%3A%2F%2Fexample%2Dbakery%2Etest', id],
      ['{"site":"https:\\/\\/example-bakery.test\\/"}', `{"site":"${id}"}`],
      ['mail info@example-bakery.test, or //cdn.example-bakery.test:8080/a.png', `mail info@${id}, or //cdn.${id}/a.png`],
      ['`/captures/example-bakery/home` img.example-bakery-logo', `\`/captures/${id}/home\` img.${id}-logo`],
      ['evidence cut at https://example-bak', `evidence cut at ${id}`],
      // Without a recorded title the host's name still matches in any spelling, and takes the word around it.
      ['.example-bakery-xkfsfx ssi-example-bakery "Example Bakery" /examplebakerycommunity99747/', `.${id}-xkfsfx ssi-${id} "${id}" /${id}/`],
      same('the bakery example, and an example of a bakery'),
      same('https://example.test/ and https://bakery.test/'),
      same(`already ${id}, https://github.com/${github}/issues/7`),
    ],
    // A short or ordinary label is the site's name only as a path segment.
    'https://art.test/': [
      ['art.test: `/art/` and /blog/art', `${siteId('https://art.test/', secret)}: \`/${siteId('https://art.test/', secret)}/\` and /blog/${siteId('https://art.test/', secret)}`],
      same('start of the art block in lab/art/x, part-art and </art>'),
    ],
    'https://signature.test/': [same('Loop signature: `123456abcdef` {"signature":"x"}'), same('<!-- import-loop:reroute-scope {"from":"x"} -->')],
    // A site is its URL: one with a path keeps nothing of it.
    'https://example-bakery.test/shop/': [['at https://example-bakery.test/shop/cakes', `at ${siteId('https://example-bakery.test/shop/', secret)}/cakes`]],
    // Public demos keep their URL; so does a demo's host for its neighbours.
    [demos.bizcasual.url]: [same(`on ${demos.bizcasual.url} and startbootstrap`)],
    'https://startbootstrap.github.io/other/': [
      ['https://startbootstrap.github.io/other/ is not a demo', `${siteId('https://startbootstrap.github.io/other/', secret)} is not a demo`],
      same(demos.agency.url),
    ],
  };
  for (const [url, table] of Object.entries(cases)) for (const [text, expected] of table) {
    assert.equal(redact(text, { site: url, secret }), expected);
    assert.equal(redact(expected, { site: url, secret }), expected, 'an id is stable');
  }
});

test('redact knows the site by its title and theme slug, in any spelling', () => {
  const X = '<id>';
  const same = (text) => [text, text];
  const tables = [
    { site: 'https://examplebakery.test/', names: ['Example Bakery'], cases: [
      ['.example-bakery-xkfsfx > .wp-block-ssi-example-bakery', `.${X}-xkfsfx > .wp-block-ssi-${X}`],
      ['example-bakery-group-attribute example_bakery EXAMPLE  BAKERY', `${X}-group-attribute ${X} ${X}`],
      ['Example%20Bakery %252Fexample%2520bakery Ex\u00e1mple Bak&eacute;ry ex%C3%A1mple-bakery', `${X} %252F${X} ${X} ${X}`],
      ['/examplebakerycommunity99747/ and wpExampleBakeryLogo', `/${X}/ and ${X}`],
      ['the Example oven', `the ${X} oven`],
      same('the bakery menu, a counterexample, examples'),
    ] },
    // A title that shares nothing with the host, with a tagline.
    { site: 'https://qmb-online.test/', names: ['Café Quillmere', 'Café Quillmere | Fresh Bread', 'cafe-quillmere-fresh-bread'], cases: [
      ['.cafe-quillmere-fresh-bread-a1b2 .cafe-quillmere-hero', `.${X}-a1b2 .${X}-hero`],
      ['CAFÉ QUILLMERE, Quillmere and quillmereshop', `${X}, ${X} and ${X}`],
      same('wp-block-cafe, a café with fresh bread'),
    ] },
    // Only ordinary words: the whole title as a token, never one word or a part of a longer one.
    { site: 'https://qmb-online.test/', names: ['Green Valley'], cases: [
      ['.green-valley-hero "Green Valley"', `.${X}-hero "${X}"`],
      same('green or valley, evergreen valleys, greenvalleys'),
    ] },
    // Under eight letters: whole tokens only.
    { site: 'https://acme.test/', names: ['Acme Ltd'], cases: [['acme-logo ACME .acme_x', `${X}-logo ${X} .${X}_x`], same('acmeware pacme')] },
    // What names no site.
    { site: 'https://qmb-online.test/', names: ['Home'], cases: [same('/home/ Home')] },
  ];
  for (const { site: url, names, cases } of tables) for (const [text, expected] of cases) {
    const posted = expected.replaceAll(X, siteId(url, secret));
    assert.equal(redact(text, { site: url, names, secret }), posted);
    assert.equal(redact(posted, { site: url, names, secret }), posted, 'an id is stable');
  }
  // A selector rewritten in a predicate matches the page rewritten with it.
  const options = { site: 'https://qmb-online.test/', names: ['Café Quillmere'], secret };
  const [, selector] = redact('const s = ".cafe-quillmere-xk";', options).match(/"\.(.*)"/);
  assert.ok(redact('<div class="cafe-quillmere-xk">', options).includes(`class="${selector}"`));
});

test('the names come from the capture and the import receipt', (t) => {
  const root = tmp(t), capture = path.join(root, 'capture'), imported = path.join(root, 'site');
  assert.deepEqual(importedNames({ capture, site: imported }), []);
  fs.mkdirSync(path.join(capture, 'website'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'website', 'index.html'), '<title>Bread | Quillmere</title><meta property="og:site_name" content="Quillmere Bakery">');
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ title: 'Bread | Quillmere', entrypoint: 'website/index.html', websiteRoot: 'website' }));
  fs.mkdirSync(path.dirname(importReceiptLog(imported)), { recursive: true });
  fs.writeFileSync(importReceiptLog(imported), `${JSON.stringify({ schema: 'static-site-importer/import-cli-receipt/v1', status: 'completed', response: { success: true, result: { theme_name: 'Bread | Quillmere', theme_slug: 'bread-quillmere-2' } } })}\n`);
  assert.deepEqual(importedNames({ capture, site: imported }), ['Quillmere Bakery', 'Bread | Quillmere', 'bread-quillmere']);
});

test('the secret is created once, readable by its owner only', (t) => {
  const runs = tmp(t);
  const first = siteSecret(runs);
  assert.equal(siteSecret(runs), first);
  assert.equal(fs.statSync(path.join(runs, SITE_SECRET)).mode & 0o777, 0o600);
  assert.deepEqual(fs.readdirSync(runs), [SITE_SECRET]);
});

test('a diff names the site by file and line, in added lines only', () => {
  const diff = ['diff --git a/a.php b/a.php', '--- a/a.php', '+++ b/a.php', '@@ -3,3 +3,4 @@', ' keep', '-// example-bakery.test', '+// fixed', '+// from example-bakery.test', ' example-bakery',
    'diff --git a/x b/fixtures/example-bakery.html', 'new file mode 100644', '--- /dev/null', '+++ b/fixtures/example-bakery.html', '@@ -0,0 +1 @@', '+<p>menu</p>', ''].join('\n');
  assert.deepEqual(namesInDiff(diff, { site, secret }), [{ file: 'a.php', line: 5 }, { file: 'fixtures/example-bakery.html', line: null }]);
  const added = (text, names) => namesInDiff(`--- a/a\n+++ b/a\n@@ -0,0 +1 @@\n+${text}\n`, { site: 'https://qmb-online.test/', names, secret }).length;
  for (const text of ['.cafe-quillmere-xk {}', '// Quillmere', 'quillmereshop99']) assert.equal(added(text, ['Café Quillmere']), 1, text);
  assert.equal(added('.wp-block-cafe {}', ['Café Quillmere']), 0);
  assert.equal(added('a green valley', ['Green Valley']), 0, 'ordinary words are no ground to refuse');
  assert.deepEqual(namesInDiff('--- a/a\n+++ b/a\n@@ -0,0 +1 @@\n+get("/art/")\n', { site: 'https://art.test/', secret }), [], 'a word is no ground to refuse');
});

test('history matches the site by its id and by the URL posted before', (t) => {
  declareSite({ site, runs: tmp(t) });
  t.after(() => declareSite({ site: null }));
  const other = 'https://other-site.test/';
  const from = `https://github.com/${github}/issues/1`;
  const instance = 'wf-import-findings-loop-0123456789ab';
  const history = (url, posted = (text) => text) => cookHistory([
    { body: `${REROUTE_NOTICE}\n${rerouteScope({ site: url, from })}` },
    { body: `${DESIGN_NOTICE}\n${designScope({ site: url, instance })}\nDesign round 1 on ${url}: reason.` },
    { body: loopCookNote(`${instance}-1`, 'Decision: narrow', { site: url, instance }) },
    { body: `${REWORK_NOTE}\nPass 2 on ${url} refuted x at head.` },
    { body: `${CAP_NOTICE}\nIt counts as an accepted exception to ${url}'s import.` },
  ].map(({ body }) => ({ body: posted(body) })), site);
  const byUrl = history(site);
  assert.deepEqual(byUrl, { failed: 2, designs: 1, accepted: true, reroutedFrom: [from] });
  assert.deepEqual(history(site, publicText), byUrl);
  assert.doesNotMatch(publicText(rerouteScope({ site, from })), NAME);
  assert.equal(history(other).accepted, false);

  const signature = '123456abcdef';
  const hit = (number, url) => ({ url: `${number}`, number, state: 'open', repository: { name: 'static-site-importer' }, author: { login: 'bot' }, body: publicText(`${rerouteScope({ site: url, from })}\nLoop signature: \`${signature}\``) });
  assert.equal(ownIssue([hit(1, other), hit(2, site)], signature, site, ['static-site-importer'], ['bot']).number, 2);
  assert.equal(ownIssue([{ ...hit(3, other), body: `${rerouteScope({ site, from })}\nLoop signature: \`${signature}\`` }], signature, site, ['static-site-importer'], ['bot']).number, 3);
});

test('every gh write carries the id: issue, reroute, status and pull request text', (t) => {
  const root = tmp(t);
  const sent = [];
  const send = ghRunner({ run: (argv) => {
    if (argv[1] === 'view') return JSON.stringify({ url: argv[2], number: 9, state: 'OPEN', author: { login: 'bot' }, comments: [] });
    const file = argv.indexOf('--body-file');
    sent.push(file < 0 ? argv : [...argv, fs.readFileSync(argv[file + 1], 'utf8')]);
    return `https://github.com/${github}/issues/9`;
  } });
  declareSite({ site, runs: root });
  t.after(() => declareSite({ site: null }));
  const effects = issueEffects({ here: fileURLToPath(loop), args: { work: root }, result: { url: site }, repos, trunk: 'a'.repeat(40), reimport: { capture: root }, dryRun: false, log() {}, disclosure: 'AI', allowlist: ['bot'], run: send });
  const finding = { signature: '123456abcdef', stage: 'import', check: 'page_weight', subject: `img on ${site}`, occurrences: [{ route: '/example-bakery/', width: 1440, evidence: { image: `${'x'.repeat(570)} https://www.example-bakery.test/a.png` } }] };
  effects.fileIssue(finding, repos['static-site-importer'], `On ${site}`);
  const target = `https://github.com/${github}/issues/9`;
  const reroute = () => effects.reroute(finding, { url: `https://github.com/${github}/issues/1` }, { repo: 'static-site-importer', note: `Decision: reroute ${target}\nSeen on ${site}`, issue: target });
  reroute();
  send('api', `repos/${github}/statuses/abc`, '-f', 'state=failure', '-f', `description=worse on ${site}`);
  send('pr', 'close', `https://github.com/${github}/pull/3`, '--comment', `Closing for ${site}`);
  assert.equal(sent.length, 5);
  for (const argv of sent) {
    assert.doesNotMatch(argv.filter((arg) => !arg.startsWith(root)).join('\n'), NAME);
    assert.match(argv.join('\n'), new RegExp(publicId()));
  }
  assert.match(fs.readFileSync(path.join(root, finding.signature, 'issue.md'), 'utf8'), NAME, 'the local file keeps the URL');
  assert.match(namingRule().join(), new RegExp(publicId()));
  assert.match(namingRule().join(), /generated class names.*invented/);
});

// The real CLIs, with stand-ins for GitHub and Homeboy only.
function commands(t, { summary = '', title = '', diff = '' } = {}) {
  const root = tmp(t), log = path.join(root, 'gh.jsonl');
  for (const repo of Object.values(repos)) execFileSync('git', ['init', '-q', path.join(root, 'clones', repo.github.split('/')[1])]);
  const sha = '1'.repeat(40), pr = `https://github.com/${github}/pull/1`, issue = `https://github.com/${github}/issues/1`;
  const fake = (name, source) => fs.writeFileSync(path.join(root, name), `#!/usr/bin/env node\nconst a = process.argv.slice(2), say = (v) => console.log(typeof v === 'string' ? v : JSON.stringify(v));\n${source}`, { mode: 0o755 });
  fake('gh', `
    require('node:fs').appendFileSync(${JSON.stringify(log)}, JSON.stringify(a) + '\\n');
    if (a.includes('user')) say('bot');
    else if (a[1] === 'list') say([{ number: 1, url: '${pr}', headRefOid: '${sha}', headRefName: 'fix-issue-1-loop', mergeable: 'MERGEABLE', author: { login: 'bot' }, isCrossRepository: false, headRepositoryOwner: { login: '${github.split('/')[0]}' } }]);
    else if (a[1] === 'diff') say(${JSON.stringify(diff)});
    else if (a[1] === 'view') say({ comments: [], headRefOid: '${sha}', isDraft: true, title: ${JSON.stringify(title)}, body: ${JSON.stringify(`Fixes ${site}`)} });`);
  fake('homeboy', `
    say({ data: a[0] === 'runs' ? { steps: { cook: { items: [{ run_id: 'cook-1' }] } } } : a[1] === 'status' ? { terminal_outcome: { kind: 'no_change' } } : { review_form: { summary: ${JSON.stringify(summary)} } } });`);
  const work = path.join(root, 'demo-p1-triage');
  fs.mkdirSync(work);
  const triage = path.join(work, 'triage.json');
  fs.writeFileSync(triage, JSON.stringify({ url: site, site_names: ['Quillmere Ovens'], runs: root, cook_items: [{ signature: 'x', issue_url: issue, task_url: issue }], reimport: { capture: root },
    tracked: [{ signature: 'x', issue_url: issue, repo: 'static-site-importer', lane: 'tools', tools_check: { head: sha, verdict: { pass: true } } }] }));
  const output = path.join(root, 'step.json');
  const run = (script, ...argv) => {
    execFileSync(process.execPath, [fileURLToPath(new URL(script, loop)), '--triage', triage, ...argv], { env: { ...process.env, PATH: `${root}${path.delimiter}${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: output }, stdio: 'pipe' });
    return { output: JSON.parse(fs.readFileSync(output)), calls: fs.readFileSync(log, 'utf8').trim().split('\n').map(JSON.parse), id: siteId(site, siteSecret(root)) };
  };
  return { run, confirm: () => run('confirm.mjs', '--blocks-engine', path.join(root, 'clones', 'blocks-engine'), '--work', path.join(root, 'confirm')) };
}

test('a Cook note is posted without the site', (t) => {
  const { calls, id: posted } = commands(t, { summary: 'Decision: accept\nWWW.EXAMPLE-BAKERY.TEST/menu shows .quillmere-ovens-x1 twice' }).run('cook-note.mjs', '--instance', 'wf-1');
  const [body] = calls.filter((a) => a[1] === 'comment').map((a) => a.at(-1));
  assert.ok(body.startsWith(`<!-- import-loop:cook-note cook-1 {"site":"${posted}","instance":"wf-1"} -->\nDecision: accept\n`));
  assert.doesNotMatch(body, /menu|quillmere|bakery/i);
});

test('confirm rewrites the pull request before it is ready, and refuses a diff that names the site', (t) => {
  const diff = (line) => `diff --git a/a.mjs b/a.mjs\n--- a/a.mjs\n+++ b/a.mjs\n@@ -1 +1,2 @@\n keep\n+${line}\n`;
  const clean = commands(t, { title: 'fix: menu on Example-Bakery.test', diff: diff('// fixed') }).confirm();
  assert.equal(clean.output.merge_count, 1);
  const patch = clean.calls.findIndex((a) => a.includes('PATCH'));
  assert.deepEqual(clean.calls[patch].slice(-4), ['-f', `title=fix: menu on ${clean.id}`, '-f', `body=Fixes ${clean.id}`]);
  assert.ok(patch < clean.calls.findIndex((a) => a[1] === 'ready'));

  const naming = commands(t, { diff: diff('// example-bakery.test') }).confirm();
  assert.equal(naming.output.merge_count, 0);
  assert.deepEqual(naming.output.refuted[0].cells[0].names, ['a.mjs:2']);
  assert.ok(!naming.calls.some((a) => a[1] === 'ready'));
  assert.match(naming.calls.find((a) => a[1] === 'comment').at(-1), /import-loop:names-site .*a\.mjs:2/);
});

test('text about no declared site is refused', () => {
  const script = `import { ghRunner } from ${JSON.stringify(new URL('gh.mjs', loop).href)}; const gh = ghRunner({ run: () => 'sent' }); gh('issue', 'view', '1'); try { gh('issue', 'comment', '1', '--body', 'x'); } catch (error) { console.log(error.message); }`;
  assert.match(execFileSync(process.execPath, ['--input-type=module', '-e', script], { encoding: 'utf8' }), /^gh_site_undeclared/);
});
