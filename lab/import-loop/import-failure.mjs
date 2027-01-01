#!/usr/bin/env node
// A deterministic import failure, routed like a finding instead of retried.
//
// The import step (import-step.sh) calls `attempt` when its re-import fails.
// Each attempt is recorded with its error signature (the normalized error) and
// its inputs: the capture (its receipt digest and the client release that
// made it), the Static Site Importer release and the Blocks Engine commit.
// The first failure exits 1, so Homeboy retries the step, on the same importer
// release and transformer commit (`retry-inputs`). A failure that
// repeats with the same error signature on identical inputs is deterministic:
// `attempt` writes failure.json, prints the step's output
// ({imported: false, failure, ...}) and exits 0, which stops the retries. The
// workflow then skips evaluate and everything after it, and runs the
// `import_failed` step (`route`) and score.
//
// `route` bisects the failure against the last pass on this site that
// imported (`imported` appends every successful import's inputs to
// <runs>/<site>-imports.jsonl): starting from that pass's inputs, it swaps in
// one changed input at a time (capture, importer release, transformer commit)
// and re-imports with gates/reimport.sh. The input whose swap reproduces the
// same error signature is the culprit. Then it files or tracks an
// `import_failed` issue in the repository that owns the crashing code, with
// the error, the inputs, the bisect table and the loop signature, through the
// same search (signatureHits, ownIssue), filing (triage-issues.mjs fileIssue)
// and closed-issue rules (unreleasedFix) triage uses. Then it Cooks the failure in
// the issue's repository (import-failed-cook.mjs): the failing inputs are
// frozen under <runs>/<site>-import-failed/<signature>/ (reused while the same
// issue stays open), the decision goes through decide.mjs with the issue's
// Cook history (Cook cap, design rounds, exceptions), and the one Cook item's
// repro gate re-imports the frozen inputs with the candidate laid over them.
// The step's output carries `cook_items` for the `cook_import_failed` step and
// `triage_path` for `confirm_import_failed`, which lands the fix. score.mjs
// records the failure on the scoreboard line as `import_failed`, and the
// supervisor waits on that issue (supervise.mjs) until the fix closes it.
//
// Usage:
//   import-failure.mjs attempt --dir <pass>-import-failure --log <reimport.log> --url <url>
//     --capture <dir> --importer <tag> --ssi-zip <zip> --transformer <sha>
//   import-failure.mjs retry-inputs --dir <pass>-import-failure --capture <dir>
//     (prints "<importer tag> <transformer sha>", or nothing on a first attempt)
//   import-failure.mjs imported --ledger <runs>/<site>-imports.jsonl --pass <pass dir>
//     --capture <dir> --importer <tag> --ssi-zip <zip> --transformer <sha>
//   import-failure.mjs route --failure <failure.json> --runs <dir> --blocks-engine <clone>
//     [--cook-placement auto] [--cook-cap 2] [--design-rounds 2] [--dry-run]
import { createHash } from 'node:crypto';
import { execFileSync, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { isEntry } from './entry.mjs';
import { gitNetwork } from './git-network.mjs';
import { canonicalSiteUrl, relatedLines } from './lib.mjs';
import { declareSite, publicId } from './public-text.mjs';

export const AXES = ['capture', 'importer', 'transformer'];
export const IMPORT_FAILED_NOTICE = '<!-- import-loop:import-failed -->';
const sha1 = (text) => createHash('sha1').update(text).digest('hex').slice(0, 12);

// The line that says why the import failed: a PHP fatal or uncaught error,
// else the importer's reason codes, else the last line of the log.
export function errorLine(log = '') {
  const lines = log.split('\n').map((line) => line.trim()).filter(Boolean);
  // From the error itself: what precedes it on the line (a timestamp, progress) varies.
  const marker = /(?:Fatal error|Parse error|Uncaught )/i;
  const fatal = lines.findLast((line) => marker.test(line));
  if (fatal) return fatal.slice(fatal.search(marker));
  const codes = [...new Set([...log.matchAll(/"(?:reason_code|code)":"([a-z0-9_]+)"/g)].map((m) => m[1]))];
  return codes.length ? `import refused: ${codes.join(', ')}` : lines.at(-1) ?? 'no output';
}

// The error without what varies between identical runs: timestamps, sizes,
// line numbers, temporary directories. Source paths keep the part that names
// the code (the transformer, the plugin, WordPress), so the owner stays legible.
export function failureSubject(log = '') {
  return errorLine(log)
    .replace(/\S*\/(?=blocks-engine-php-transformer\/)/g, '')
    .replace(/\/\S*?\/(?=(?:static-site-importer|wp-includes|wp-admin|wp-content)\/)/g, '')
    .replace(/(^|[\s('"])(?:\/[\w.@+-]+)+\/([\w.@+-]+)/g, '$1$2')
    .replace(/\b0x[0-9a-f]+\b/gi, 'H')
    .replace(/\d+/g, 'N')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, 200);
}
export const errorSignature = (log) => sha1(failureSubject(log));

// The repository whose code crashed: the source path in the error names it.
// Without one, the input the bisect blamed decides (the transformer commit is
// Blocks Engine's code, the release is the importer's); otherwise the
// importer, which owns WordPress intake.
export function failureOwner(log = '', culprit = null) {
  const line = errorLine(log);
  if (/blocks-engine-php-transformer\//.test(line)) return 'blocks-engine';
  if (/static-site-importer\//.test(line)) return 'static-site-importer';
  if (culprit?.axis === 'transformer') return 'blocks-engine';
  return 'static-site-importer';
}

// What an import ran on. `id` is what identifies each input across passes.
export function importInputs({ capture, importer, ssiZip, transformer }) {
  const receipt = path.join(capture, 'capture-receipt.json');
  const bytes = fs.existsSync(receipt) ? fs.readFileSync(receipt) : null;
  let client = null;
  try { client = JSON.parse(bytes).producer?.package ?? null; } catch { /* recorded as null */ }
  return {
    capture: { id: bytes ? createHash('sha256').update(bytes).digest('hex') : null, client, path: path.resolve(capture) },
    importer: { id: importer, path: ssiZip ? path.resolve(ssiZip) : null },
    transformer: { id: transformer },
  };
}
export const sameInputs = (a, b) => AXES.every((axis) => a?.[axis]?.id === b?.[axis]?.id);
export const describeInputs = (inputs) => `capture ${inputs.capture.id?.slice(0, 12) ?? '?'} (client ${inputs.capture.client ?? '?'}), importer ${inputs.importer.id ?? '?'}, transformer ${inputs.transformer.id?.slice(0, 12) ?? '?'}`;

const readLines = (file) => (fs.existsSync(file) ? fs.readFileSync(file, 'utf8').split('\n').filter(Boolean).flatMap((line) => { try { return [JSON.parse(line)]; } catch { return []; } }) : []);

// Record one failed attempt in `dir`. A repeat (an earlier attempt failed with
// the same error signature on identical inputs) writes failure.json and is
// returned as `failure`: the step stops retrying.
export function recordAttempt(dir, { log, inputs, url = null, at = new Date().toISOString() }) {
  fs.mkdirSync(dir, { recursive: true });
  const file = path.join(dir, 'attempts.jsonl');
  const earlier = readLines(file);
  const attempt = { at, error_signature: errorSignature(log), subject: failureSubject(log), inputs };
  fs.appendFileSync(file, `${JSON.stringify(attempt)}\n`);
  const repeat = earlier.some((a) => a.error_signature === attempt.error_signature && sameInputs(a.inputs, inputs));
  if (!repeat) return { attempt, attempts: earlier.length + 1, failure: null };
  const failure = { at, url: canonicalSiteUrl(url), error_signature: attempt.error_signature, subject: attempt.subject, error: log.slice(-4000), inputs, attempts: earlier.length + 1 };
  const failurePath = path.join(dir, 'failure.json');
  fs.writeFileSync(failurePath, `${JSON.stringify(failure, null, 2)}\n`);
  return { attempt, attempts: earlier.length + 1, failure, failure_path: failurePath };
}

// What a retry of the step imports with: the importer release and transformer
// commit of the last failed attempt on this capture. Both move while a pass
// runs, so a retry that resolved them again would rarely repeat identical
// inputs, and a deterministic failure would use up every retry.
export function retryInputs(dir, capture) {
  const id = importInputs({ capture }).capture.id;
  const last = id && readLines(path.join(dir, 'attempts.jsonl')).findLast((attempt) => attempt.inputs?.capture?.id === id);
  return last && last.inputs.importer?.id && last.inputs.transformer?.id ? { importer: last.inputs.importer.id, transformer: last.inputs.transformer.id } : null;
}

// The site a chain slug belongs to: the supervisor names chains <site>-s<N>.
export const siteOf = (slug) => slug.replace(/-s\d+$/, '');
export const ledgerPath = (runs, slug) => path.join(runs, `${siteOf(slug)}-imports.jsonl`);
export function recordImport(ledger, { pass, inputs, at = new Date().toISOString() }) {
  fs.appendFileSync(ledger, `${JSON.stringify({ at, pass, inputs })}\n`);
}
// The last import on this site whose inputs differ from the failing ones.
export const lastImported = (ledger, failing) => readLines(ledger).findLast((entry) => !sameInputs(entry.inputs, failing)) ?? null;

// Bisect a failed import between the last inputs that imported (`good`) and
// the failing ones (`bad`), one input at a time: each probe re-imports `good`
// with one changed input swapped for its failing value. The first input whose
// swap fails with the same error signature is the culprit. `probe(inputs,
// axis)` returns {ok} or {ok: false, error_signature, subject}; an input whose
// earlier value is no longer on disk is reported unavailable.
export async function bisectImport({ good, bad, signature, probe }) {
  if (!good) return { status: 'skipped', reason: 'no earlier pass on this site imported', changed: [], probes: [] };
  const changed = AXES.filter((axis) => good.inputs[axis]?.id !== bad[axis]?.id);
  if (!changed.length) return { status: 'skipped', reason: 'no input changed since the last pass that imported', changed, probes: [] };
  const probes = [];
  for (const axis of changed) {
    const step = { axis, from: good.inputs[axis].id, to: bad[axis].id };
    if (axis !== 'transformer' && !(good.inputs[axis].path && fs.existsSync(good.inputs[axis].path))) {
      probes.push({ ...step, outcome: 'unavailable' });
      continue;
    }
    let result;
    try { result = await probe({ ...good.inputs, [axis]: bad[axis] }, axis); } catch (error) { result = { ok: null, error: error.message }; }
    const reproduces = result.ok === false && result.error_signature === signature;
    probes.push({ ...step, outcome: result.ok === null ? 'probe_failed' : result.ok ? 'imported' : 'failed', ...(result.subject ? { subject: result.subject } : {}), ...(result.error ? { error: result.error } : {}), reproduces });
    if (reproduces) return { status: 'complete', culprit: step, last_imported: good.pass, changed, probes };
  }
  return { status: 'inconclusive', reason: 'no single changed input reproduced the failure', last_imported: good.pass, changed, probes };
}

// What the routing does with the issue it found: file a new one, track an
// open one, wait on a closed one whose fix the failing inputs do not contain
// yet, or reopen a closed one whose fix they do.
export function issueAction(issue, pending) {
  if (!issue) return 'file';
  if (issue.state?.toLowerCase() !== 'closed') return 'track';
  return pending ? 'awaiting_release' : 'reopen';
}

const AXIS_LABEL = { capture: 'capture', importer: 'Static Site Importer release', transformer: 'Blocks Engine commit' };
const show = (axis, input) => (axis === 'capture' ? `\`${input?.id?.slice(0, 12) ?? '?'}\` (client ${input?.client ?? '?'})` : `\`${axis === 'transformer' ? input?.id?.slice(0, 12) ?? '?' : input?.id ?? '?'}\``);

// `facts` leaves out the quoted errors: what a site that is no public demo posts.
export function issueBody({ failure, bisect, good, signature, owner, tools, untrustedData, disclosure, related = [], facts = false }) {
  const culprit = bisect.culprit;
  return [
    '## Import failed',
    '',
    `The import loop's re-import of ${failure.url} failed ${failure.attempts} times with the same error on identical inputs, so it is deterministic. Owner: \`${owner}\` (the code the error names${culprit ? `, or the input the bisect blamed` : ''}).`,
    '',
    // The kept log tail can start inside a word: drop it, it may be the site's name.
    facts ? 'This site is not a public demo. The quoted error stays in the import loop\'s runs directory, under this site id and signature, while this issue is open. The loop\'s Cooks get it as an input.'
      : untrustedData((failure.error.length < 4000 ? failure.error : failure.error.replace(/^\S+/, '')).trim()),
    '',
    '## Inputs',
    '',
    `| input | last pass that imported${good ? ` (\`${path.basename(good.pass)}\`)` : ''} | failing pass |`,
    '| --- | --- | --- |',
    ...AXES.map((axis) => `| ${AXIS_LABEL[axis]} | ${good ? show(axis, good.inputs[axis]) : '-'} | ${show(axis, failure.inputs[axis])} |`),
    '',
    '## Bisect',
    '',
    culprit ? `Swapping only the ${AXIS_LABEL[culprit.axis]} (${show(culprit.axis, { ...good.inputs[culprit.axis], id: culprit.from })} to ${show(culprit.axis, failure.inputs[culprit.axis])}) into the last inputs that imported reproduces the failure.` : `${bisect.status}: ${bisect.reason}.`,
    ...(bisect.probes.length ? ['', '| swapped input | from | to | outcome | reproduces |', '| --- | --- | --- | --- | --- |',
      ...bisect.probes.map((p) => `| ${AXIS_LABEL[p.axis]} | \`${String(p.from).slice(0, 12)}\` | \`${String(p.to).slice(0, 12)}\` | ${p.outcome}${p.subject && !facts ? `: ${p.subject.replace(/\|/g, '\\|')}` : ''} | ${p.reproduces ? 'yes' : 'no'} |`)] : []),
    '',
    '## Reproduce',
    '',
    `From a \`static-site-importer\` checkout at \`${tools}\`, with the failing pass's capture, the importer release zip and \`php-transformer\` from \`blocks-engine\` at \`${failure.inputs.transformer.id}\`:`,
    '',
    '```sh',
    `SSI_ZIP=<static-site-importer ${failure.inputs.importer.id} zip> bash lab/import-loop/gates/reimport.sh <blocks-engine>/php-transformer <capture> /tmp/import-failed-site`,
    '```',
    '',
    ...relatedLines(related),
    `Loop signature: \`${signature}\``,
    '',
    '---',
    disclosure,
  ].join('\n');
}

// Re-import `inputs` with gates/reimport.sh in `dir`: the probe the bisect runs.
function reimportProbe({ dir, clone, gateEnv }) {
  return (inputs, axis) => {
    const work = path.join(dir, `probe-${axis}`);
    fs.rmSync(work, { recursive: true, force: true });
    fs.mkdirSync(work, { recursive: true });
    const commit = inputs.transformer.id;
    if (spawnSync('git', ['-C', clone, 'cat-file', '-e', `${commit}^{commit}`]).status !== 0) gitNetwork(['-C', clone, 'fetch', '-q', '--no-write-fetch-head', 'origin', commit]);
    execFileSync('bash', ['-c', 'git -C "$1" archive "$2" php-transformer | tar -x -C "$3"', '_', clone, commit, work]);
    const site = path.join(work, 'site');
    const run = spawnSync('bash', [new URL('./gates/reimport.sh', import.meta.url).pathname, path.join(work, 'php-transformer'), inputs.capture.path, site],
      { encoding: 'utf8', maxBuffer: 256 << 20, timeout: 90 * 60_000, env: gateEnv(work, { ...process.env, SSI_ZIP: inputs.importer.path }) });
    spawnSync('bash', [new URL('./studio.sh', import.meta.url).pathname, 'site', 'delete', '--path', site, '--no-files'], { stdio: 'ignore' });
    fs.writeFileSync(path.join(work, 'reimport.log'), run.stderr || '');
    return run.status === 0 ? { ok: true } : { ok: false, error_signature: errorSignature(run.stderr || ''), subject: failureSubject(run.stderr || '') };
  };
}

// The last import's inputs, resolved to what is still on disk: a capture
// replaced in place by a newer client is kept beside it as <capture>-previous
// (capture-step.sh), and a release zip that is gone is downloaded again.
function resolveGood(entry, work, gh) {
  if (!entry) return null;
  const inputs = structuredClone(entry.inputs);
  const capture = [inputs.capture.path, `${inputs.capture.path}-previous`].find((dir) => importInputs({ capture: dir }).capture.id === inputs.capture.id);
  inputs.capture.path = capture ?? null;
  if (!inputs.importer.path || !fs.existsSync(inputs.importer.path)) {
    const zip = path.join(work, `importer-${inputs.importer.id}.zip`);
    try { gh('release', 'download', inputs.importer.id, '-R', 'Automattic/static-site-importer', '-p', 'static-site-importer.zip', '-O', zip, '--clobber'); inputs.importer.path = zip; } catch { inputs.importer.path = null; }
  }
  return { ...entry, inputs };
}

async function route(args) {
  const lib = await import('./lib.mjs');
  const { issueEffects } = await import('./triage-issues.mjs');
  const { privateGateEnv } = await import('./gate-env.mjs');
  const { measuredBases } = await import('./bases.mjs');
  const { confirmTriage } = await import('./import-failed-cook.mjs');
  const { useStudio } = await import('./studio.mjs');
  const { keep, publish } = await import('./finding-record.mjs');
  const { importedNames } = await import('./imported-names.mjs');
  const here = path.dirname(new URL(import.meta.url).pathname);
  const dryRun = process.argv.includes('--dry-run');
  const log = (...parts) => console.error('[import_failed]', ...parts);
  const failure = JSON.parse(fs.readFileSync(args.failure, 'utf8'));
  failure.url = canonicalSiteUrl(failure.url);
  const work = path.dirname(path.resolve(args.failure));
  const names = importedNames({ capture: failure.inputs.capture.path });
  declareSite({ site: failure.url, runs: args.runs, names });
  const slug = path.basename(work).replace(/-p\d+-import-failure$/, '');
  const clone = path.resolve(args['blocks-engine']);
  const good = resolveGood(lastImported(ledgerPath(args.runs, slug), failure.inputs), work, lib.gh);
  log(`bisecting ${failure.subject} against ${good ? path.basename(good.pass) : 'no earlier import'}`);
  const bisect = await bisectImport({ good, bad: failure.inputs, signature: failure.error_signature, probe: reimportProbe({ dir: path.join(work, 'bisect'), clone, gateEnv: privateGateEnv }) });
  const owner = failureOwner(failure.error, bisect.culprit);
  const signature = lib.findingSignature('import', 'import_failed', owner, failure.subject);
  const repos = JSON.parse(fs.readFileSync(path.join(here, 'repos.json'), 'utf8'));
  const allowlist = lib.trustedAccounts();
  const tools = spawnSync('git', ['-C', here, 'rev-parse', '--short', 'HEAD'], { encoding: 'utf8' }).stdout?.trim() || 'the pinned tools';
  const hits = lib.signatureHits(signature);
  const render = (facts) => issueBody({ facts, failure, bisect, good, signature, owner, tools, untrustedData: lib.untrustedData, disclosure: lib.LOOP_DISCLOSURE, related: lib.relatedIssues(hits, signature, Object.keys(repos), allowlist) });
  const body = render(false);
  // The commits the failing import measured: what a candidate merges onto.
  const client = JSON.parse(fs.readFileSync(path.join(here, 'compare-client.json'), 'utf8'));
  // The transformer commit is known without asking GitHub.
  let bases = null;
  try { bases = measuredBases(failure.inputs.transformer.id, { capture: failure.inputs.capture.path, ssi_zip: failure.inputs.importer.path }, repos, client); } catch (error) { log(`could not resolve the measured commits: ${error.message}`); }
  const known = bases ?? { 'blocks-engine': failure.inputs.transformer.id };
  const runsRoot = path.dirname(path.dirname(clone));
  const clones = { 'blocks-engine': clone, 'static-site-importer': () => lib.repoClone(repos['static-site-importer'].github, runsRoot), [client.owner_repo]: () => lib.repoClone(repos[client.owner_repo].github, runsRoot) };
  const cloneOf = (repo) => (typeof clones[repo] === 'function' ? (clones[repo] = clones[repo]()) : clones[repo]);
  const pendingOf = (closed) => {
    try {
      if (!bases) throw new Error('the measured commits are unresolved');
      return lib.unreleasedFix(closed, bases, Object.fromEntries(Object.keys(clones).map((repo) => [repo, cloneOf(repo)])));
    } catch (error) { log(`could not compare the closing fix with the failing inputs: ${error.message}`); return { unknown: error.message }; }
  };
  const issue = lib.ownIssue(hits, signature, failure.url, Object.keys(repos), allowlist, pendingOf);
  const pending = issue?.state?.toLowerCase() === 'closed' ? pendingOf(issue) : null;
  const action = issueAction(issue, pending);
  const finding = { signature, stage: 'import', check: 'import_failed', owner_repo: owner, subject: failure.subject, url: failure.url, error: failure.error, attempts: failure.attempts, inputs: failure.inputs, bisect };
  const reopened = (text) => `${IMPORT_FAILED_NOTICE}\nThe import of ${failure.url} fails again on inputs that contain this issue's fix.\n\n${text}`;
  let issueUrl = issue?.url ?? null;
  if (action === 'file') issueUrl = issueEffects({ here, args: { work }, result: { url: failure.url }, repos, dryRun, log, disclosure: lib.LOOP_DISCLOSURE }).fileIssue(finding, repos[owner], body, {}, render(true)).issue_url;
  else if (action !== 'awaiting_release') keep(signature, { finding, text: body, tracked: issueUrl });
  if (action === 'reopen' && !dryRun) {
    lib.gh('issue', 'reopen', issue.url);
    lib.gh('issue', 'comment', issue.url, '--body', publish(signature, reopened(body), reopened(render(true)), issue.url));
  }
  const repoOf = action === 'file' ? owner : issue.repository.name;
  const cook = action === 'awaiting_release' || !issueUrl
    ? { decision: { type: 'wait', reason: 'awaiting release' }, cook_items: [], item: null, frozen: null }
    : await cookFailure({ args, lib, here, work, failure, signature, owner, issue: { url: issueUrl, number: Number(String(issueUrl).split('/').pop()) || null, state: 'open', repository: { name: repoOf } }, repos, allowlist, bases: known, cloneOf, dryRun, log, slug });
  const triagePath = path.join(work, 'triage.json');
  fs.writeFileSync(triagePath, `${JSON.stringify(confirmTriage({ runs: path.resolve(args.runs), names, item: cook.item, frozen: cook.frozen ?? { url: failure.url, capture: failure.inputs.capture.path, ssi_zip: failure.inputs.importer.path, transformer: path.join(work, 'none'), inputs: failure.inputs }, bases: known, cookItems: cook.cook_items, studio: useStudio() }), null, 2)}\n`);
  const record = { at: new Date().toISOString(), url: failure.url, signature, owner_repo: owner, subject: failure.subject, error_signature: failure.error_signature, issue_url: issueUrl, action, ...(pending && !pending.unknown ? { awaiting_release: pending } : {}), inputs: failure.inputs, bisect,
    cook: { decision: cook.decision, frozen: cook.frozen?.dir ?? null, reused: cook.frozen?.reused ?? false, cook_count: cook.cook_items.length } };
  fs.writeFileSync(path.join(work, 'import-failed.json'), `${JSON.stringify(record, null, 2)}\n`);
  log(`${action} ${issueUrl} (${owner}, bisect ${bisect.status}${bisect.culprit ? `: ${bisect.culprit.axis}` : ''}); ${cook.decision.type}${cook.decision.reason ? ` (${cook.decision.reason})` : ''}${cook.frozen ? `, frozen inputs ${cook.frozen.reused ? 'reused from' : 'at'} ${cook.frozen.dir}` : ''}`);
  return { signature, owner_repo: owner, issue_url: issueUrl, action, bisect: bisect.status, culprit: bisect.culprit?.axis ?? null,
    decision: cook.decision.type, frozen: cook.frozen?.dir ?? null, tracked: Boolean(cook.item), triage_path: triagePath, cook_items: cook.cook_items, cook_count: cook.cook_items.length };
}

// Plan the Cook for a tracked import failure (import-failed-cook.mjs): freeze
// the failing inputs (or reuse the open issue's), read the issue's Cook
// history, judge an open fix on the frozen inputs, decide through decide.mjs,
// and queue one Cook item with the frozen repro gate.
async function cookFailure({ args, lib, here, work, failure, signature, owner, issue, repos, allowlist, bases, cloneOf, dryRun, log, slug }) {
  const { designChoices } = await import('./triage-issues.mjs');
  const { FROZEN_SLOTS, freezeInputs, frozenDir, importFailedGate, importFailedPrompt, planImportFailedCook } = await import('./import-failed-cook.mjs');
  const { useStudio } = await import('./studio.mjs');
  const { namesRefutation } = await import('./corpus-check.mjs');
  const real = /^https:/.test(issue.url);
  const { keptComments, reasonFacts, recordFile } = await import('./finding-record.mjs');
  const trusted = (comments) => keptComments((comments || []).filter((comment) => lib.trustedComment(comment, allowlist)));
  const issueComments = real ? trusted(JSON.parse(lib.gh('issue', 'view', issue.url, '--json', 'comments')).comments) : [];
  const prs = real ? lib.linkedPullRequests(issue.url, allowlist) : [];
  const prComments = prs.map((pr) => trusted(JSON.parse(lib.gh('pr', 'view', pr.url, '--json', 'comments')).comments));
  const notes = lib.withPullRequestNotes(issueComments, prComments);
  const history = lib.cookHistory(notes, failure.url);
  const repo = repos[issue.repository.name];
  const pass = work.replace(/-import-failure$/, '');
  const frozen = repo && FROZEN_SLOTS.includes(repo.candidate?.slot)
    ? freezeInputs({ dir: frozenDir(args.runs, slug, signature), failure, issueUrl: issue.url, pass, transformer: path.join(pass, 'php-transformer'), clone: cloneOf('blocks-engine') })
    : null;
  const item = { signature, stage: 'import', check: 'import_failed', subject: failure.subject, status: 'tracked', issue_url: issue.url, ...(issue.number ? { number: issue.number } : {}), repo: issue.repository.name, url: failure.url, cells: [], open_pr: prs[0]?.url ?? null, frozen: frozen?.dir ?? null };
  const at = frozen && bases[item.repo] && { clone: cloneOf(item.repo), candidate: repo.candidate, base: bases[item.repo], transformer: path.join(frozen.transformer, 'php-transformer'), work, reimport: { capture: frozen.capture, ssi_zip: frozen.ssi_zip, studio: useStudio() }, url: failure.url };
  // An open fix that still fails the frozen import is refuted: its Cook reworks it.
  const pr = prs[0] ?? null;
  let refuted = null;
  if (pr && at && !dryRun && !history.held) {
    const outcome = lib.importAtHead(item, pr, at);
    if (outcome.exit !== 'imported') refuted = { pr: pr.url, head: pr.headRefOid, reason: outcome.reason };
    // One confirm refused for naming the site (public-text.mjs) is reworked too.
    const names = refuted ? null : namesRefutation(prComments[0], pr.headRefOid);
    if (names) refuted = { pr: pr.url, head: pr.headRefOid, names, reason: names.join('\n') };
  }
  const cookCap = Number(args['cook-cap'] || 2);
  const designRounds = Number(args['design-rounds'] || 2);
  const decision = planImportFailedCook({ signature, owner, subject: failure.subject, issue, repos, history, cookCap, designRounds, pr, refuted, bases });
  if (refuted) item.refuted = refuted;
  const comment = (body) => { if (!dryRun && real) lib.gh('issue', 'comment', issue.url, '--body', `${body}\n\n${lib.LOOP_DISCLOSURE}`); };
  if (decision.type === 'except') {
    item.excepted = { reason: decision.reason, failed_cooks: decision.failed_cooks, designs: decision.designs };
    if (decision.held) item.held_on = [issue.url];
    else if (!issueComments.at(-1)?.body?.startsWith(lib.CAP_NOTICE)) comment(`${[lib.CAP_NOTICE, lib.passInstance(process.env.HOMEBOY_WORKFLOW_INSTANCE)].filter(Boolean).join('\n')}\nThe import loop has stopped cooking this import failure: ${decision.reason}. It counts as an accepted exception to ${failure.url}'s import. Comment with guidance, or merge a loop tools change that links this issue, and the next pass cooks it again.`);
  }
  if (!['cook', 'design'].includes(decision.type)) return { decision, cook_items: [], item: frozen ? item : null, frozen };
  const gateTools = path.join(work, 'gate-tools');
  lib.stageGateTools(path.join(here, '..', '..'), gateTools);
  const studioCli = useStudio();
  const studioInstall = studioCli ? studioCli.replace(/\/node_modules\/wp-studio\/dist\/cli\/main\.mjs$/, '') : null;
  const { repro, inputs } = importFailedGate({ work, item, repo, base: bases[item.repo], frozen, gateTools, studioInstall });
  const design = decision.type === 'design' ? { round: decision.round, reason: decision.reason } : null;
  const promptFile = path.join(work, `${signature}.prompt.md`);
  fs.writeFileSync(promptFile, importFailedPrompt({ item, failure, frozen, comments: notes.filter((note) => note.body), design, designRounds, designChoices: designChoices(repos, item.repo), refuted, base: bases[item.repo], untrustedData: lib.untrustedData, studioInstall }));
  if (design) comment(`${lib.DESIGN_NOTICE}\n${lib.designScope({ site: failure.url, instance: process.env.HOMEBOY_WORKFLOW_INSTANCE || null })}\nDesign round ${design.round} of ${Math.max(design.round, designRounds)} on ${failure.url}: ${publicId() ? reasonFacts(design.reason ?? '') : design.reason}. The next Cook decides this import failure's scope on this site from their reports and acts on it.`);
  if (refuted) comment(`${lib.REWORK_NOTE}\nPass ${path.basename(pass).match(/-p(\d+)$/)?.[1] ?? '?'} on ${failure.url} refuted ${pr.url} at head \`${pr.headRefOid.slice(0, 8)}\`: ${refuted.names ? 'its added lines name the site' : 'the frozen inputs still fail to import with it'}; a Cook reworks it on its branch. Reworks count toward this issue's Cook cap.`);
  // The agent reads the same inputs as provider evidence; a directory is one archive.
  const evidence = inputs.filter(({ id }) => id !== 'studio-cli').map(({ id, source }) => ({ id, source: fs.statSync(source).isDirectory() ? lib.evidenceArchive(source, path.join(work, 'evidence', `${id}.tgz`)) : source }));
  const record = path.join(work, `${signature}.finding.json`);
  fs.copyFileSync(recordFile(signature), record);
  evidence.push({ id: 'finding', source: record });
  const cookItem = { signature, repo: item.repo, lane: 'product', placement: args['cook-placement'] || 'auto', issue_url: issue.url, task_url: decision.task || issue.url, prompt: `@${promptFile}`, frozen: frozen.dir,
    gate_env: [], gate_inputs: inputs.map((input) => JSON.stringify(input)), provider_evidence: evidence.map((input) => JSON.stringify(input)), repro: [repro], verify: [] };
  if (design) item.design = design.round;
  return { decision, cook_items: [cookItem], item, frozen };
}

const output = (value) => {
  const text = `${JSON.stringify(value)}\n`;
  if (process.env.HOMEBOY_STEP_OUTPUT) fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT, text);
  else process.stdout.write(text);
};

if (isEntry(import.meta.url)) {
  const [command] = process.argv.slice(2);
  const args = Object.fromEntries(process.argv.slice(3).reduce((pairs, value, index, all) => (value.startsWith('--') ? [...pairs, [value.slice(2), all[index + 1]]] : pairs), []));
  const inputs = () => importInputs({ capture: args.capture, importer: args.importer, ssiZip: args['ssi-zip'], transformer: args.transformer });
  if (command === 'attempt') {
    const log = fs.existsSync(args.log) ? fs.readFileSync(args.log, 'utf8') : '';
    const result = recordAttempt(args.dir, { log, inputs: inputs(), url: args.url });
    console.error(`import failed (attempt ${result.attempts}): ${result.attempt.subject}\ninputs: ${describeInputs(result.attempt.inputs)}`);
    if (!result.failure) process.exit(1);
    console.error('the same error on identical inputs: deterministic, not retrying; the import_failed step routes it');
    // Printed for the step: import-step.sh passes it on as its own output.
    process.stdout.write(`${JSON.stringify({ imported: false, failure: result.failure_path, error_signature: result.failure.error_signature, subject: result.failure.subject, inputs: result.failure.inputs })}\n`);
  } else if (command === 'retry-inputs') {
    const retry = retryInputs(args.dir, args.capture);
    if (retry) console.log(`${retry.importer} ${retry.transformer}`);
  } else if (command === 'imported') {
    recordImport(args.ledger, { pass: path.resolve(args.pass), inputs: inputs() });
  } else if (command === 'route') {
    // The bisect's re-imports run the loop's WordPress version (`wp_version`).
    (await import('./studio.mjs')).useWordPress(args['wp-version']);
    output(await route(args));
  } else {
    console.error('usage: import-failure.mjs attempt|retry-inputs|imported|route ...');
    process.exit(2);
  }
}
