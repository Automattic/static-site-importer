import fs from 'node:fs';
import path from 'node:path';
import { execFileSync, spawnSync } from 'node:child_process';
import { captureDir } from './capture-dir.mjs';
import { gh, predicateEnv, predicateExit, reimportSite, routeDocument, rerouteScope, untrustedData, REROUTE_NOTICE } from './lib.mjs';
import { quote } from './triage-gate.mjs';

const failuresOf = (evidence) => [...new Set(evidence?.failures || (evidence?.scores || []).flatMap((score) => score.failures || []))];
export const evidenceText = (evidence) => {
  const failures = failuresOf(evidence);
  return failures.length ? failures.join('; ') : JSON.stringify(evidence);
};

export function issueEffects({ here, args, result, repos, trunk, transformer, reimport, dryRun, log, disclosure }) {
  const reducer = path.join(here, '..', 'reduce-finding.mjs');
  // A measurement, bisect or design round placed the defect in another
  // repository on this site: file it there, scoped to this site.
  function reroute(finding, issue, { repo: name, note, measured = false, path: lane }) {
    const start = note.search(/Decision:/i);
    const decision = (measured || start < 0 ? note : note.slice(start)).slice(0, 4000);
    const basis = measured ? 'the measured stylesheet provenance' : 'an attribution';
    const body = [
      rerouteScope({ site: result.url, from: issue.url, ...(lane ? { path: lane } : {}) }),
      '## Rerouted',
      '',
      `Rerouted from ${issue.url} for ${result.url} based on ${basis}:`,
      '',
      ...decision.split('\n').map((line) => `> ${line}`),
      '',
      'The import loop tracks the finding here for that site; other sites keep the original issue.',
      '',
      siteFindingBody(finding),
    ].join('\n');
    const entry = fileIssue(finding, repos[name], body, { rerouted_from: issue.url });
    if (entry.status === 'tracked') {
      if (!dryRun) gh('issue', 'comment', issue.url, '--body', `${REROUTE_NOTICE}\nRerouted for ${result.url}: ${basis} placed the defect in ${repos[name].github}${lane ? ` (${lane})` : ''}, tracked at ${entry.issue_url}. Other sites keep this issue.\n\n${disclosure}`);
      log(`rerouted ${issue.url} -> ${entry.issue_url} for ${result.url}`);
    }
    return entry;
  }

  // One standalone HTML file per captured route, stylesheets inlined.
  const pages = new Map();
  function routePage(route) {
    if (!pages.has(route)) {
      const website = path.join(captureDir(args.source, result.url), 'website');
      const file = path.join(args.work, 'pages', `${route.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '') || 'home'}.html`);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      execFileSync('node', [path.join(here, 'inline.mjs'), routeDocument(website, route), file], { stdio: 'ignore' });
      pages.set(route, file);
    }
    return pages.get(route);
  }
  const predicatePath = (check) => path.join(here, 'predicates', `${check}.mjs`);
  // The page a finding is checked and reduced on: the inlined route page, or the
  // capture's own route document when only that shows the defect. Blocks built
  // from capture evidence bind to the document's original structure, which
  // inlining rewrites (predicates/emits.mjs).
  const findingPages = new Map();
  function findingPage(finding, cell, env = predicateEnv(finding.subject, cell, result.site)) {
    const key = `${finding.signature}@${cell.route}`;
    if (!findingPages.has(key)) {
      const inlined = routePage(cell.route || '/');
      const document = routeDocument(path.join(reimport.capture, 'website'), cell.route || '/');
      const page = predicateExit(predicatePath(finding.check), transformer, inlined, env) !== 0 && fs.existsSync(document) && predicateExit(predicatePath(finding.check), transformer, document, env) === 0 ? document : inlined;
      findingPages.set(key, page);
    }
    return findingPages.get(key);
  }
  // The recorded route/width cells a fix must clear, on the full captured page.
  // Where the predicate runs the owning repository's code, a cell counts only if
  // it reproduces on the whole import at trunk: a cell trunk already clears
  // cannot tell a fix apart.
  let trunkSite = null;
  // Use a page predicate only when it runs the owning repository's code.
  // Otherwise the whole-site gate measures the recorded occurrences directly.
  const siteFinding = (finding) => !repos[finding.owner_repo]?.predicate_root || !fs.existsSync(predicatePath(finding.check));
  function acceptanceCells(finding) {
    if (finding.measured === false) return finding.occurrences;
    if (siteFinding(finding)) return finding.occurrences.map((o) => ({ route: o.route ?? null, width: o.width ?? null, evidence: o.evidence }));
    const cells = finding.occurrences.filter((o) => o.route).map((o) => ({ route: o.route, width: o.width, evidence: o.evidence, page: findingPage(finding, o) }));
    if (!trunkSite) {
      trunkSite = reimportSite(transformer, reimport, path.join(args.work, 'trunk-site'));
    }
    return cells.filter((cell) => predicateExit(predicatePath(finding.check), transformer, cell.page, { ...predicateEnv(finding.subject, cell, result.site), PREDICATE_SITE_URL: trunkSite }) === 0);
  }

  const git = (dir, ...command) => execFileSync('git', ['-C', dir, ...command], { encoding: 'utf8' }).trim();
  function reduceAndFile(finding) {
    const predicate = predicatePath(finding.check);
    const repo = repos[finding.owner_repo];
    if (!repo) return { status: 'untracked', reason: `no repository config for ${finding.owner_repo}` };
    if (finding.measured === false || siteFinding(finding)) return fileIssue(finding, repo, siteFindingBody(finding));
    const dir = path.join(args.work, finding.signature);
    fs.mkdirSync(dir, { recursive: true });
    const occurrence = finding.occurrences.find((o) => o.route) || finding.occurrences[0];
    const env = predicateEnv(finding.subject, occurrence, result.site);
    const page = findingPage(finding, occurrence, env);
    if (predicateExit(predicate, transformer, page, env) !== 0) return { status: 'untracked', reason: 'predicate does not reproduce on the captured page' };
    log(`reducing ${finding.signature} (${finding.check}) from ${fs.statSync(page).size} bytes`);
    const run = spawnSync('node', [reducer, '--input', page, '--output', path.join(dir, 'out'), '--predicate', `node ${predicate} ${transformer} {candidate}`, '--stage', finding.stage, '--name', finding.signature, '--max-calls', page === routePage(occurrence.route || '/') ? '1500' : '300', '--timeout-ms', String(2 * 3600 * 1000)], { encoding: 'utf8', maxBuffer: 64 << 20, env });
    const reduced = path.join(dir, 'out', 'source.html');
    if (run.status !== 0 || !fs.existsSync(reduced) || predicateExit(predicate, transformer, reduced, env) !== 0) return { status: 'untracked', reason: `reduction failed: ${(run.stderr || '').slice(-300)}` };
    const html = fs.readFileSync(reduced, 'utf8');
    const reduction = JSON.parse(fs.readFileSync(path.join(dir, 'out', 'reduction.json'), 'utf8'));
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
        ...(page === routePage(occurrence.route || '/') ? [] : [`PREDICATE_CAPTURE=<the site capture: its interaction-states.json and other evidence feed this block>`]),
        `node lab/import-loop/predicates/${finding.check}.mjs <blocks-engine>/php-transformer reduced.html`,
      ].join(' \\\n  ')),
      '',
      `<details><summary>predicates/${finding.check}.mjs</summary>`, '',
      '```js', fs.readFileSync(predicate, 'utf8').trim(), '```', '</details>',
      '',
      `Loop signature: \`${finding.signature}\``,
      '',
      '---',
      disclosure,
    ].join('\n');
    return fileIssue(finding, repo, body, { reduced });
  }

  // Evidence as a reader needs it: a scored check's failures, else its JSON.
  // Parity class findings carry their failure strings directly; older cells keep
  // them inside scores.
  const occurrenceTable = (finding) => [
    '| route | width | evidence |', '| --- | --- | --- |',
    ...finding.occurrences.map((o) => `| \`${o.route ?? '-'}\` | ${o.width ?? '-'} | \`${evidenceText(o.evidence).replace(/\|/g, '\\|').slice(0, 600)}\` |`),
  ];

  // A whole-site check has no page to reduce: the issue carries its occurrences,
  // and the whole-site acceptance gate decides a fix.
  function siteFindingBody(finding) {
    return [
      '## Finding',
      '',
      `${finding.stage}/${finding.check} found ${finding.occurrences.length} cell(s) on an imported site:`,
      '',
      untrustedData([`Subject: ${finding.subject}`, '', ...occurrenceTable(finding)].join('\n')),
      '',
      '## Acceptance',
      '',
      finding.measured === false ? 'Repair the measurement in `lab/import-loop/`. The tools gate checks the same served import and compares measurements on the frozen corpus.' : `This is a whole-site check: it measures the imported site, so there is no reduced page. A fix is accepted when a whole re-import of the capture with the change lowers this finding's occurrence count, with no other blocker appearing or growing and no visual parity regression on any route or width. The import loop's acceptance gate measures exactly that (\`static-site-importer\` \`lab/import-loop/gates/accept.mjs\`, at \`${git(here, 'rev-parse', '--short', 'HEAD')}\`).`,
      '',
      `Loop signature: \`${finding.signature}\``,
      '',
      '---',
      disclosure,
    ].join('\n');
  }

  function fileIssue(finding, repo, body, extra = {}) {
    const dir = path.join(args.work, finding.signature);
    fs.mkdirSync(dir, { recursive: true });
    const title = `${finding.check.replace(/_/g, ' ')}: ${finding.subject}`.slice(0, 120);
    fs.writeFileSync(path.join(dir, 'issue.md'), body);
    if (dryRun) return { status: 'tracked', issue_url: `planned:${repo.github}/${finding.signature}`, filed: true, ...extra };
    const url = gh('issue', 'create', '-R', repo.github, '--title', title, '--body-file', path.join(dir, 'issue.md')).trim();
    log(`filed ${url}`);
    return { status: 'tracked', issue_url: url, number: Number(url.split('/').pop()), filed: true, ...extra };
  }
  return { reroute, reduceAndFile, siteFinding, acceptanceCells, fileIssue };
}
