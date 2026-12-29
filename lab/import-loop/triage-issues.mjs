import fs from 'node:fs';
import path from 'node:path';
import { execFile, execFileSync, spawn } from 'node:child_process';
import { promisify } from 'node:util';
import { createHash } from 'node:crypto';
import { publicId } from './public-text.mjs';
import { findingFacts, keep, publicDecision, publish } from './finding-record.mjs';
import { carriesScope, checkRight, checkWrong, cookHistory, divergenceRecord, gh, linkedPullRequests, predicateEnv, refreshDivergenceRecord, relatedLines, reproEnv, rerouteCause, routeDocument, rerouteScope, trustedAuthor, untrustedData, REROUTE_NOTICE } from './lib.mjs';
import { quote } from './triage-gate.mjs';
import { completedAfter, TOOLS_LANE } from './decide.mjs';
import { candidateWidth, poolWidth, predicateSlots } from '../reduce-finding/concurrency.mjs';

const exec = promisify(execFile);
const probePage = (predicate, transformer, page, env) => new Promise((resolve) => {
  const child = spawn(process.execPath, [predicate, transformer, page], { env, stdio: 'ignore' });
  child.once('error', () => resolve(null));
  child.once('close', resolve);
});

const failuresOf = (evidence) => [...new Set(evidence?.failures || (evidence?.scores || []).flatMap((score) => score.failures || []))];
export const evidenceText = (evidence) => {
  const failures = failuresOf(evidence);
  return failures.length ? failures.join('; ') : JSON.stringify(evidence);
};

// The product prompt's ask before a reroute: find an open issue with the same
// cause in the target repository and name it, so the finding tracks there.
export const rerouteSearchGuidance = (repos) => `- Before you reroute, search the target repository's open issues for the same cause (for example \`gh issue list -R <owner/repo> --state open --search '<cause keywords>'\`, where \`<owner/repo>\` is one of ${Object.values(repos).map((repo) => `\`${repo.github}\``).join(', ')}), including issues other reroutes filed in this pass. When an open issue there names the same cause, name it in your decision as \`owner/repo#N\` or its URL (for example \`Decision: reroute ${Object.values(repos)[0]?.github ?? 'owner/repo'}#123\`): the loop then tracks this finding on that issue instead of filing a new one. Otherwise name only the repository.`;

// A product Cook's choices when the defect is not in `repo`, and the decision
// line it must report. `Decision: check-wrong` routes to the tools lane (lib.mjs
// `rerouteOf`). An ordinary Cook and a design round get the same text.
const moveChoices = (repos, repo) => [
  `- **check-wrong**: the import's output is correct for this site and the loop's check measures it wrongly; change nothing here. Say why the output is correct, what the check should accept instead, and the measured evidence (routes, widths, values). The loop routes it to its tools (\`${TOOLS_LANE.repo}/${TOOLS_LANE.path}\`) like a tools reroute and Cooks the check fix there.`,
  `- **reroute <repo>**: the defect originates in another repository's code path (one of ${Object.keys(repos).filter((name) => name !== repo).map((name) => `\`${name}\``).join(', ')}), or in the loop's own checks (\`${TOOLS_LANE.repo}/${TOOLS_LANE.path}\`, a check that mis-measures this finding); change nothing here, and give the evidence that places it there and what the fix there must do.`,
  rerouteSearchGuidance(repos),
];
const decisionLine = (lines, effect = '') => `Begin your final summary with exactly one of these lines, on its own line: ${lines.map((line) => `\`Decision: ${line}\``).join(', ').replace(/, ([^,]*)$/, ' or $1')}, where \`<repo>\` is one of the repository names above, an open issue in one of them (\`owner/repo#N\` or its URL), or \`${TOOLS_LANE.repo}/${TOOLS_LANE.path}\` for the loop's tools (for example \`Decision: reroute ${TOOLS_LANE.repo}/${TOOLS_LANE.path}\`). Follow it with the reason in one sentence. The loop reads only that exact line (not \`Decision this round:\` or a reroute without a repository): ${effect}\`check-wrong\` files or tracks a loop tools issue linking this one for this site with your summary as its evidence and cooks the check fix there, and \`reroute\` files it in that repository for this site with your summary as its diagnosis (or tracks it on the issue you name) (the loop tools reroute cooks it in the tools lane), so use them only when the evidence supports it.`;
// The choices of an ordinary product Cook, which may move a finding but not
// except it.
export const cookChoices = (repos, repo) => [
  'If the evidence shows there is nothing to fix in this repository, do not force a change. End this Cook without one and report one of these decisions, which the next pass acts on:',
  ...moveChoices(repos, repo),
  `Only when you change nothing for one of these reasons: ${decisionLine(['check-wrong', 'reroute <repo>'])}`,
];
// The design round's choices; `Decision: accept` excepts the finding.
export const designChoices = (repos, repo) => [
  '- **narrow**: fix the part of the finding that has a sound root-cause fix, and say which occurrences remain and why.',
  '- **approach**: the earlier attempts share a wrong approach; fix it a different way and say what changed.',
  '- **accept**: the output is imperfect and no sound fix exists in any code path; change nothing. The finding stays an exception on this site until guidance arrives.',
  ...moveChoices(repos, repo),
  decisionLine(['narrow', 'approach', 'accept', 'check-wrong', 'reroute <repo>'], '`accept` ends cooking for this finding, '),
];

// The tools-lane Cook's way back to the owner lane, for a measured finding a
// product Cook or guidance rerouted to the loop tools. `Decision: check-right`
// is the mirror of a product Cook's `check-wrong` (lib.mjs `rerouteOf`).
export const toolsChoices = (repos) => [
  `- **check-right**: on the current tools the check measures this finding correctly, so the occurrences are real import output and there is nothing left to change in the loop tools. Change nothing, and say which evidence shows the measurement is right (routes, widths, values). Begin your final summary with \`Decision: check-right\` on its own line, followed by the reason in one sentence: the loop returns the finding to the owner issue it was rerouted from, for this site, and Cooks it there. When the defect belongs to a different open issue, name it instead: \`Decision: check-right reroute <owner/repo#N>\` (or its URL; for example \`Decision: check-right reroute ${Object.values(repos).find((repo) => !/static-site-importer$/.test(repo.github))?.github ?? 'owner/repo'}#123\`), where the issue is in one of ${Object.values(repos).map((repo) => `\`${repo.github}\``).join(', ')}, and the loop tracks the finding there for this site.`,
];

export function issueEffects({ here, args, result, repos, trunk, transformer, reimport, dryRun, log, disclosure, allowlist = [], unreleased = () => null, run = gh }) {
  const reducer = path.join(here, '..', 'reduce-finding.mjs');
  // The issue a reroute decision names, read once per pass: null when it cannot
  // be read, a trusted account did not write it, or it is outside the
  // loop-owned repositories.
  const namedIssues = new Map();
  function namedIssue(url) {
    if (!namedIssues.has(url)) namedIssues.set(url, readNamed(url));
    return namedIssues.get(url);
  }
  function readNamed(url) {
    const [, owner, repo, , number] = new URL(url).pathname.split('/');
    if (repos[repo]?.github.toLowerCase() !== `${owner}/${repo}`.toLowerCase()) return null;
    let issue;
    try { issue = JSON.parse(run('issue', 'view', url, '--json', 'url,number,state,stateReason,closedAt,author,comments,closedByPullRequestsReferences')); } catch { return null; }
    if (!trustedAuthor(issue, allowlist)) return null;
    return { ...issue, url: issue.url || url, number: issue.number ?? Number(number), comments: issue.comments || [] };
  }
  // The fact cookHistory asks for each decision naming an issue: how it was
  // served, with the merged fix this pass's inputs still lack (`unreleased`,
  // lib.mjs `unreleasedFix`), or null.
  function servedBy(url, at) {
    const issue = namedIssue(url);
    if (!completedAfter(issue, at)) return null;
    return { url: issue.url, at: issue.closedAt, fixes: (issue.closedByPullRequestsReferences || []).map((ref) => ref.url), unreleased: unreleased(issue) };
  }
  // Track the finding on an existing issue for this site: a scoped note there,
  // and the reroute notice on the original. Both are posted once.
  function trackOn(finding, issue, target, { name, lane, basis, decision }) {
    const scoped = { site: result.url, from: issue.url, signature: finding.signature, ...(lane ? { path: lane } : {}) };
    const scope = rerouteScope(scoped);
    const known = target.comments.some((comment) => carriesScope(comment.body, scoped));
    if (!known && !dryRun) {
      const note = (quoted, body) => [
        REROUTE_NOTICE, scope,
        `The import loop tracks ${issue.url} here for ${result.url}, based on ${basis}:`, '',
        ...quoted.split('\n').map((line) => `> ${line}`), '',
        body,
      ].join('\n');
      run('issue', 'comment', target.url, '--body', publish(finding.signature, note(decision, siteFindingBody(finding)), note(decisionFacts(decision), publicFindingBody(finding)), target.url));
      run('issue', 'comment', issue.url, '--body', `${REROUTE_NOTICE}\nRerouted for ${result.url}: ${basis} placed the defect in ${repos[name].github}${lane ? ` (${lane})` : ''}, tracked at ${target.url}. Other sites keep this issue.\n\n${disclosure}`);
    }
    target.comments.push({ body: scope });
    log(`rerouted ${issue.url} -> ${target.url} for ${result.url} (existing issue)`);
    return { status: 'tracked', issue_url: target.url, ...(target.number ? { number: target.number } : {}), filed: false, rerouted_from: issue.url, tracks_existing: true };
  }
  // Issues this pass filed for repository-only reroutes, by target, lane, stage and cause.
  const filedReroutes = new Map();
  // A measurement or Cook placed the defect in another
  // repository on this site: file it there, scoped to this site. A decision
  // naming an open, trusted issue in a loop-owned repository tracks it there
  // instead, and a repository-only decision giving the same cause as one this
  // pass already filed tracks that issue. A decision whose named issue was
  // completed since does not get here (decide.mjs).
  function reroute(finding, issue, { repo: name, note, measured = false, path: lane, issue: named }) {
    const decision = (measured ? note : note.slice(note.search(/Decision:/i))).slice(0, 4000);
    // `Decision: check-wrong`: the output is correct and the check mis-measures it.
    // `Decision: check-right`: a tools-lane Cook found the check right, so the output is wrong.
    const basis = measured ? 'the measured stylesheet provenance' : checkWrong(decision) ? 'a Cook that found the output correct and the check wrong' : checkRight(decision) ? 'a tools-lane Cook that found the check right on the current tools' : 'an attribution';
    const existing = named && namedIssue(named);
    if (existing && String(existing.state).toLowerCase() === 'open') return trackOn(finding, issue, existing, { name, lane, basis, decision });
    const cause = !measured && !named ? rerouteCause(note) : '';
    const key = cause && JSON.stringify([name, lane || null, finding.stage, cause]);
    if (key && filedReroutes.has(key)) return trackOn(finding, issue, filedReroutes.get(key), { name, lane, basis, decision });
    const render = (quoted, body) => [
      rerouteScope({ site: result.url, from: issue.url, ...(lane ? { path: lane } : {}) }),
      '## Rerouted',
      '',
      `Rerouted from ${issue.url} for ${result.url} based on ${basis}:`,
      '',
      ...quoted.split('\n').map((line) => `> ${line}`),
      '',
      'The import loop tracks the finding here for that site; other sites keep the original issue.',
      '',
      body,
    ].join('\n');
    const entry = fileIssue(finding, repos[name], render(decision, siteFindingBody(finding)), { rerouted_from: issue.url }, render(decisionFacts(decision), publicFindingBody(finding)));
    if (entry.status === 'tracked') {
      if (key) filedReroutes.set(key, { url: entry.issue_url, number: entry.number, comments: [] });
      if (!dryRun) run('issue', 'comment', issue.url, '--body', `${REROUTE_NOTICE}\nRerouted for ${result.url}: ${basis} placed the defect in ${repos[name].github}${lane ? ` (${lane})` : ''}, tracked at ${entry.issue_url}. Other sites keep this issue.\n\n${disclosure}`);
      log(`rerouted ${issue.url} -> ${entry.issue_url} for ${result.url}`);
    }
    return entry;
  }

  const captureDocument = (cell) => routeDocument(path.join(reimport.capture, 'website'), cell);
  function unresolvedRoute(finding) {
    const missing = finding.occurrences.find((cell) => cell.route && !captureDocument(cell));
    return missing ? { status: 'untracked', reason: `unresolved route: no capture document for ${missing.source_route ?? missing.route}` } : null;
  }

  // One standalone HTML file per capture document, stylesheets inlined.
  const pages = new Map();
  function routePage(document) {
    if (!pages.has(document)) {
      const id = createHash('sha1').update(path.relative(reimport.capture, document)).digest('hex').slice(0, 12);
      const file = path.join(args.work, 'pages', `${id}.html`);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      execFileSync('node', [path.join(here, 'inline.mjs'), document, file], { stdio: 'ignore' });
      pages.set(document, file);
    }
    return pages.get(document);
  }
  const predicatePath = (check) => path.join(here, 'predicates', `${check}.mjs`);
  // The page a finding is checked and reduced on: the inlined route page, or the
  // capture's own route document when only that shows the defect. Blocks built
  // from capture evidence bind to the document's original structure, which
  // inlining rewrites (predicates/emits.mjs).
  const findingPages = new Map();
  function findingPage(finding, cell, env = predicateEnv(finding.subject, cell, result.site)) {
    const document = captureDocument(cell);
    if (!document) return null;
    const key = JSON.stringify([finding.signature, document, env.PREDICATE_TARGET]);
    if (!findingPages.has(key)) {
      const inlined = routePage(document);
      const predicate = predicatePath(finding.check);
      findingPages.set(key, (async () => {
        if (await probePage(predicate, transformer, inlined, env) === 0) return { page: inlined, inlined: true, reproduces: true };
        if (await probePage(predicate, transformer, document, env) === 0) return { page: document, inlined: false, reproduces: true };
        return { page: inlined, inlined: true, reproduces: false };
      })());
    }
    return findingPages.get(key);
  }
  const siteFinding = (finding) => !repos[finding.owner_repo]?.predicate_root || !fs.existsSync(predicatePath(finding.check));
  // The reduced page the acceptance gate decides on, or null: a page read back
  // from the issue must still reproduce, or no fix could pass the gate.
  async function acceptanceRepro(finding, issueBody, reduced) {
    if (finding.measured === false || siteFinding(finding)) return null;
    // The page is the section's first fence, with or without an info string.
    const body = issueBody?.replaceAll('\r\n', '\n');
    const saved = body?.match(/^## Reduced page [^\n]*\n(?:(?!## |```)[^\n]*\n)*(`{3,})[^`\n]*\n([\s\S]*?)\n\1`*[ \t]*$/m);
    if (!reduced && !saved) return null;
    const current = finding.occurrences.find((o) => o.route) || finding.occurrences[0];
    const recipe = saved ? body.slice(saved.index + saved[0].length).split('<details>')[0] : '';
    const assignment = recipe.match(/^PREDICATE_TARGET='(.*)' \\/m)?.[1];
    const target = assignment ? JSON.parse(assignment.replaceAll("'\\''", "'")) : undefined;
    const captureContext = /^ *PREDICATE_CAPTURE=/m.test(recipe);
    const dir = path.join(args.work, finding.signature, 'acceptance-repro');
    fs.mkdirSync(dir, { recursive: true });
    const page = path.join(dir, 'source.html');
    fs.writeFileSync(page, reduced ? fs.readFileSync(reduced) : saved[2]);
    const context = { check: finding.check, subject: finding.subject, cell: current, target, captureContext };
    if (!reduced) {
      const exit = await probePage(predicatePath(finding.check), transformer, page, reproEnv(context, result.site, reimport.capture));
      if (exit !== 0) {
        fs.rmSync(dir, { recursive: true, force: true });
        log(finding.signature, `no acceptance repro: the reduced page saved in the issue does not reproduce (predicate exit ${exit})`);
        return null;
      }
    }
    const repro = path.join(dir, 'repro.json');
    fs.writeFileSync(repro, JSON.stringify(context));
    return repro;
  }

  const git = (dir, ...command) => execFileSync('git', ['-C', dir, ...command], { encoding: 'utf8' }).trim();
  // Run only reduction work concurrently. Other record effects (tracking,
  // reopening, rerouting) are callbacks so all filing and dedupe stay ordered.
  async function reduceAndFile(jobs) {
    const slots = predicateSlots();
    const requestedCandidates = candidateWidth(slots >= 4 ? 2 : 1);
    const width = poolWidth(process.env.IMPORT_LOOP_REDUCTION_CONCURRENCY, Math.max(1, Math.floor(slots / requestedCandidates)));
    const pending = new Map();
    for (const job of jobs) {
      if (typeof job !== 'function' && !pending.has(job.signature)) pending.set(job.signature, job);
    }
    const findings = [...pending.values()];
    const workers = Math.min(width, findings.length);
    const concurrency = candidateWidth(Math.max(1, Math.min(2, Math.floor(slots / Math.max(1, workers)))));
    const prepared = new Map();
    let next = 0;
    const results = await Promise.allSettled(Array.from({ length: workers }, async () => {
      while (next < findings.length) {
        const finding = findings[next++];
        prepared.set(finding.signature, await prepareReduction(finding, concurrency));
      }
    }));
    for (const result of results) if (result.status === 'rejected') throw result.reason;

    const filed = new Map();
    const entries = [];
    for (const job of jobs) {
      if (typeof job === 'function') {
        entries.push(await job());
        continue;
      }
      if (filed.has(job.signature)) {
        const entry = filed.get(job.signature);
        entries.push(entry.status === 'tracked' ? { ...entry, filed: false } : entry);
        continue;
      }
      const record = prepared.get(job.signature);
      const entry = typeof record === 'function' ? record() : record;
      filed.set(job.signature, entry);
      entries.push(entry);
    }
    return entries;
  }

  async function prepareReduction(finding, concurrency) {
    const predicate = predicatePath(finding.check);
    const repo = repos[finding.owner_repo];
    if (!repo) return { status: 'untracked', reason: `no repository config for ${finding.owner_repo}` };
    const unresolved = unresolvedRoute(finding);
    if (unresolved) return unresolved;
    if (finding.measured === false || siteFinding(finding)) return () => fileIssue(finding, repo, siteFindingBody(finding));
    const dir = path.join(args.work, finding.signature);
    fs.mkdirSync(dir, { recursive: true });
    const occurrence = finding.occurrences.find((o) => o.route) || finding.occurrences[0];
    log?.(`reducing ${finding.signature} (${finding.check})`);
    const env = predicateEnv(finding.subject, occurrence, result.site);
    const selected = await findingPage(finding, occurrence, env);
    if (!selected) return { status: 'untracked', reason: 'no capture document for the predicate' };
    const { page, inlined, reproduces } = selected;
    if (!reproduces) return { status: 'untracked', reason: 'predicate does not reproduce on the captured page' };
    const output = path.join(dir, 'out');
    const reduced = path.join(output, 'source.html');
    try {
      await exec(process.execPath, [reducer, '--input', page, '--output', output,
        '--predicate', `${quote(process.execPath)} ${quote(predicate)} ${quote(transformer)} '{candidate}'`,
        '--stage', finding.stage, '--finding-check', finding.check, '--name', finding.signature,
        '--max-calls', inlined ? '1500' : '300', '--timeout-ms', String(2 * 3600 * 1000)],
      { encoding: 'utf8', maxBuffer: 64 << 20, env: { ...env, REDUCE_FINDING_CANDIDATE_CONCURRENCY: String(concurrency) } });
    } catch (error) {
      return { status: 'untracked', reason: `reduction failed: ${(error.stderr || error.message).slice(-300)}` };
    }
    if (!fs.existsSync(reduced) || await probePage(predicate, transformer, reduced, env) !== 0) return { status: 'untracked', reason: 'reduction failed: reduced page does not reproduce' };
    return () => fileReducedIssue(finding, repo, { reduced, output, predicate, env, inlined });
  }

  function fileReducedIssue(finding, repo, { reduced, output, predicate, env, inlined }) {
    const html = fs.readFileSync(reduced, 'utf8');
    const reduction = JSON.parse(fs.readFileSync(path.join(output, 'reduction.json'), 'utf8'));
    const body = [
      `## Finding`,
      '',
      `${finding.stage}/${finding.check} found ${finding.occurrences.length} route/width cell(s) on an imported site:`,
      '',
      untrustedData([`Subject: ${finding.subject}`, '', ...occurrenceTable(finding)].join('\n')),
      '',
      `## Reduced page (${Buffer.byteLength(html)} bytes)`,
      '',
      `Reduced from ${reduction.counts_before?.bytes ?? '?'} bytes in ${reduction.predicate_calls ?? '?'} predicate calls.`,
      '',
      untrustedData(html.trim()),
      '',
      '## Reproduce',
      '',
      `The predicate exits 0 while the defect reproduces (checked against \`blocks-engine\` commit \`${trunk.slice(0, 8)}\`). Run it from a \`static-site-importer\` checkout at \`${git(here, 'rev-parse', '--short', 'HEAD')}\`, with the reduced page saved as \`reduced.html\`:`,
      '',
      untrustedData([
        `PREDICATE_TARGET=${quote(env.PREDICATE_TARGET)}`,
        `WORDPRESS_PATH=<Studio site with static-site-importer active> WP_CLI='studio wp'`,
        ...(inlined ? [] : [`PREDICATE_CAPTURE=<the site capture: its interaction-states.json and other evidence feed this block>`]),
        `node lab/import-loop/predicates/${finding.check}.mjs <blocks-engine>/php-transformer reduced.html`,
      ].join(' \\\n  ')),
      '',
      `<details><summary>predicates/${finding.check}.mjs</summary>`, '',
      '```js', fs.readFileSync(predicate, 'utf8').trim(), '```', '</details>',
      '',
      ...relatedLines(finding.related),
      `Loop signature: \`${finding.signature}\``,
      '',
      '---',
      disclosure,
    ].join('\n');
    return fileIssue(finding, repo, body, { reduced, body }, publicFindingBody(finding, `The loop reduced the page from ${reduction.counts_before?.bytes ?? '?'} to ${Buffer.byteLength(html)} bytes and keeps it. A fix must clear \`lab/import-loop/predicates/${finding.check}.mjs\` on that page.`));
  }

  // Evidence as a reader needs it: a scored check's failures, else its JSON.
  // Parity class findings carry their failure strings directly; older cells keep
  // them inside scores.
  const occurrenceTable = (finding) => [
    '| route | width | evidence |', '| --- | --- | --- |',
    ...finding.occurrences.map((o) => `| \`${o.route ?? '-'}\` | ${o.width ?? '-'} | \`${evidenceText(o.evidence).replace(/\|/g, '\\|').slice(0, 600)}\` |`),
  ];

  // A finding without a reduced page carries its recorded occurrences.
  const siteFindingBody = (finding) => findingBody(finding, [
    `${finding.stage}/${finding.check} found ${finding.occurrences.length} cell(s) on an imported site:`,
    '',
    untrustedData([`Subject: ${finding.subject}`, '', ...occurrenceTable(finding)].join('\n')),
  ]);
  // The same for a site that is no public demo: facts the loop computed.
  const publicFindingBody = (finding, acceptance) => findingBody(finding, findingFacts(finding), acceptance);
  const decisionFacts = (decision) => publicDecision(decision) ?? 'The full reason is kept with the finding.';
  function findingBody(finding, lines, acceptance) {
    return [
      '## Finding',
      '',
      ...lines,
      '',
      '## Acceptance',
      '',
      acceptance ?? (finding.measured === false ? 'Repair the measurement in `lab/import-loop/`. The tools gate checks the same served import and compares measurements on the frozen corpus.' : `This finding has no reduced page. A fix must clear the finding on its recorded cells after re-importing the capture, with no regressions in the acceptance scope. The import loop's acceptance gate measures exactly that (\`static-site-importer\` \`lab/import-loop/gates/accept.mjs\`, at \`${git(here, 'rev-parse', '--short', 'HEAD')}\`).`),
      '',
      ...relatedLines(finding.related),
      `Loop signature: \`${finding.signature}\``,
      '',
      '---',
      disclosure,
    ].join('\n');
  }

  // Files `body`, or for a site that is no public demo `facts`; the record keeps
  // `body` either way.
  function fileIssue(finding, repo, body, extra = {}, facts = publicFindingBody(finding)) {
    const dir = path.join(args.work, finding.signature);
    fs.mkdirSync(dir, { recursive: true });
    const title = `${finding.check.replace(/_/g, ' ')}: ${publicId() ? `finding ${finding.signature} on ${publicId()}` : finding.subject}`.slice(0, 120);
    fs.writeFileSync(path.join(dir, 'issue.md'), body);
    const record = divergenceRecord(finding, result.url);
    const posted = publish(finding.signature, body, facts);
    const file = path.join(dir, publicId() ? 'issue-facts.md' : 'issue.md');
    if (publicId() || record) fs.writeFileSync(file, record ? `${posted}\n\n${record.marker}\n` : posted);
    const url = dryRun ? `planned:${repo.github}/${finding.signature}` : run('issue', 'create', '-R', repo.github, '--title', title, '--body-file', file).trim();
    keep(finding.signature, { finding, text: body, tracked: url, issue: extra.rerouted_from });
    if (dryRun) return { status: 'tracked', issue_url: url, filed: true, ...extra };
    log(`filed ${url}`);
    return { status: 'tracked', issue_url: url, number: Number(url.split('/').pop()), filed: true, ...extra };
  }
  function reconcileDivergence(record, duplicates, survivor, issue, reroutedFrom, commentsOf) {
    if (dryRun) return;
    if (issue) {
      const body = refreshDivergenceRecord(issue.body, record);
      if (body !== issue.body) {
        const file = path.join(args.work, `divergence-${issue.number}.md`);
        fs.writeFileSync(file, body);
        run('issue', 'edit', survivor, '--body-file', file);
      }
    }
    for (const duplicate of duplicates) {
      if (duplicate.url === survivor || duplicate.url === reroutedFrom) continue;
      if (linkedPullRequests(duplicate.url, allowlist, { forClosure: true, run }).length) continue;
      const comments = commentsOf(duplicate.url);
      const targets = comments.flatMap(({ body }) => body.startsWith(REROUTE_NOTICE)
        ? [...body.matchAll(/tracked at (https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/issues\/\d+)/g)].map((match) => match[1]) : []);
      const named = cookHistory(comments, result.url).rerouted?.issue;
      if (named) targets.push(named);
      // A lookup failure must not turn a live reroute into a duplicate closure.
      if ([...new Set(targets)].some((url) => JSON.parse(run('issue', 'view', url, '--json', 'state')).state !== 'CLOSED')) continue;
      run('issue', 'close', duplicate.url, '--comment', `The import loop tracks this finding at ${survivor}. Closing this duplicate.`, '--reason', 'not planned');
    }
  }
  return { reroute, servedBy, reduceAndFile, acceptanceRepro, fileIssue, unresolvedRoute, reconcileDivergence };
}
