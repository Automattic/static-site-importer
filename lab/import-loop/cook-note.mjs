#!/usr/bin/env node
// Records one note on its task for each eligible Cook that ended without a
// pull request: `<!-- import-loop:cook-note <cook_id> -->` and the final summary
// (`homeboy agent-task review <cook_id>`, `.data.review_form.summary`).
// Homeboy no longer posts Cook notes, so this note is the loop's decision
// record: `cookHistory`, triage-history.mjs and supervise.mjs read it as they
// read Homeboy's notes already on issues (lib.mjs `isCookNote`).
//
// A Cook that published a pull request, was superseded by an active Cook,
// or ended due to infrastructure without an answer gets no note. A Cook already noted on its
// task (by this step or by Homeboy) is not noted again.
//
// One script serves every Cook step: `--step` names the step whose Cooks it
// notes (`cook`, the default, with the pass's triage.json; `cook_import_failed`
// with `import_failed`'s triage_path).
//
// A `cook` step note names its site and pass, so an ordinary Cook's reroute or
// check-wrong counts for that site (lib.mjs `cookHistory`). An import failure's
// ordinary Cook is not offered those choices, so its note names neither.
//
// For a site that is no public demo the note carries the decision line only; the
// finding's record keeps the whole note (finding-record.mjs).
//
// Usage: cook-note.mjs --instance <workflow instance> --triage <triage.json> [--step <cook step id>]
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { isEntry } from './entry.mjs';
import { triageNames } from './imported-names.mjs';
import { declareSite } from './public-text.mjs';
import { publicDecision, publish } from './finding-record.mjs';
import { cookNoteOf, gh as defaultGh, loopCookNote, trustedAccounts, trustedComment } from './lib.mjs';

const HOMEBOY_READ_MS = 90_000;
const defaultHomeboy = (...argv) => { try { return JSON.parse(execFileSync('homeboy', argv, { encoding: 'utf8', maxBuffer: 256 << 20, timeout: HOMEBOY_READ_MS })).data; } catch { return null; } };

// A Cook ended without a pull request when Homeboy settled it on anything but
// a publication (or a newer Cook on the same task taking over).
export const endedWithoutPullRequest = (outcome) => Boolean(outcome?.kind) && !outcome.pr && !['published', 'superseded_by_active_cook'].includes(outcome.kind);

// A Cook that changed nothing on purpose says so in its completed form ("blocked",
// for example a reroute). Homeboy settles that verdict as infrastructure
// (Extra-Chill/homeboy#21290), but it is an answer.
export const answered = (form) => form?.completion === 'complete' && Boolean(form.no_change?.verdict);

// The Cook's own words: its summary, else why it could not finish.
export const cookSummary = (form) => String(form?.summary || form?.incomplete_reason || '').trim() || 'Cook stopped without a pull request.';

// What is posted of it for a site that is no public demo. The record keeps the rest.
const publicSummary = (summary) => [publicDecision(summary), 'The Cook ended without a pull request. Its full summary is kept with the finding in the import loop\'s runs directory, where later rounds read it.'].filter(Boolean).join('\n');

const kindOf = (url) => (/\/pull\/\d+/.test(url) ? 'pr' : 'issue');

// cooks: [{ cook, task_url, issue_url, signature }]. Returns what each Cook got: posted, noted
// (already on the task), or skipped (with its reason). `scope`: the site and
// pass the notes name (lib.mjs `loopCookNote`).
export function postCookNotes(cooks, { gh = defaultGh, homeboy = defaultHomeboy, allowlist = trustedAccounts(), scope = null } = {}) {
  const comments = new Map();
  const taskComments = (url) => {
    if (!comments.has(url)) comments.set(url, JSON.parse(gh(kindOf(url), 'view', url, '--json', 'comments')).comments || []);
    return comments.get(url);
  };
  return cooks.map(({ cook, task_url: url, issue_url: issue, signature }) => {
    if (!cook || !url) return { cook, task_url: url, result: 'skipped', reason: 'no cook id or task' };
    const outcome = homeboy('agent-task', 'status', cook)?.terminal_outcome;
    const review = () => homeboy('agent-task', 'review', cook)?.review_form;
    const form = outcome?.kind === 'infrastructure' ? review() : null;
    if (outcome?.kind === 'infrastructure' && !answered(form)) return { cook, task_url: url, result: 'skipped', reason: `infrastructure: ${outcome.error_code}` };
    if (!endedWithoutPullRequest(outcome)) return { cook, task_url: url, result: 'skipped', reason: outcome?.kind ?? 'unsettled' };
    if (taskComments(url).some((comment) => trustedComment(comment, allowlist) && cookNoteOf(comment.body, cook))) return { cook, task_url: url, result: 'noted' };
    const summary = cookSummary(form ?? review());
    const body = publish(signature, loopCookNote(cook, summary, scope), loopCookNote(cook, publicSummary(summary), scope), issue);
    gh(kindOf(url), 'comment', url, '--body', body);
    taskComments(url).push({ body, author: { login: allowlist[0] } });
    return { cook, task_url: url, result: 'posted' };
  });
}

// The step's Cooks in triage's order: Homeboy's Cook step items carry each
// Cook's id, the triage file's cook_items the task it worked.
export const passCooks = (run, triage, step = 'cook') => (run?.steps?.[step]?.items || []).map((item, n) => {
  const { task_url = null, issue_url = null, signature = null } = triage?.cook_items?.[n] ?? {};
  return { cook: item.run_id ?? null, task_url, issue_url, signature };
});

if (isEntry(import.meta.url)) {
  const args = Object.fromEntries(process.argv.slice(2).reduce((pairs, value, index, all) => (value.startsWith('--') ? [...pairs, [value.slice(2), all[index + 1]]] : pairs), []));
  const triage = JSON.parse(fs.readFileSync(args.triage, 'utf8'));
  const run = defaultHomeboy('runs', 'show', args.instance, '--format', 'json');
  if (!run) { console.error(`[cook-note] cannot read run ${args.instance}`); process.exit(1); }
  const step = args.step || 'cook';
  declareSite({ site: triage.url, runs: triage.runs ?? path.dirname(path.dirname(path.resolve(args.triage))), names: triageNames(triage) });
  const results = postCookNotes(passCooks(run, triage, step), { scope: step === 'cook' ? { site: triage.url, instance: args.instance } : null });
  for (const r of results) console.error(`[cook-note] ${r.cook ?? '?'} on ${r.task_url ?? '?'}: ${r.result}${r.reason ? ` (${r.reason})` : ''}`);
  const text = `${JSON.stringify({ step, posted: results.filter((r) => r.result === 'posted').length, cooks: results })}\n`;
  if (process.env.HOMEBOY_STEP_OUTPUT) fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT, text);
  else process.stdout.write(text);
}
