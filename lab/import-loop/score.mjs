#!/usr/bin/env node
// One scoreboard line per pass: what the pass found, what its Cooks did, what
// it merged, how long it took and what it cost. Appended to <runs>/<slug>-scoreboard.jsonl,
// summarized in <runs>/<slug>-status.md, and printed as one summary line. Never fails the pass: a missing input is
// recorded as null.
//
// Scoring ends the pass, so it also applies retention (retain.mjs): this slug's
// servers stop and its sites go, except this pass's own site, its gate outputs
// are pruned, and run entries and shared source observations unused for
// --max-age-days are removed.
//
// Usage: score.mjs --instance <id> --runs <dir> --slug <slug> --iteration <n> [--max-age-days <n>] [--corpus <dir>]
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { args } from './lib.mjs';
import { blockerMeasures, excess, improvedSignatures, newlyMeasuredOnly, unmeasuredFindings } from './progress.mjs';
import { passCost, passTiming } from './cost.mjs';
import { expireClientPackages, expireSourceObservations, maxAgeDays, retain, sweep } from './retain.mjs';

process.on('uncaughtException', (error) => { console.error(`[score] skipped: ${error.message}`); process.exit(0); });

const pass = path.join(args.runs, `${args.slug}-p${args.iteration}`);
const read = (file) => { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; } };
const occurrences = (f) => f.occurrences.reduce((n, o) => n + (o.evidence?.count ?? 1), 0);
// A new launch can reuse a slug and iteration; ignore another instance's records.
const phaseRecord = (suffix) => {
  const record = read(`${pass}-${suffix}.json`);
  if (record?.instance !== args.instance) return null;
  const { instance, ...evidence } = record;
  return evidence;
};
const phaseTiming = Object.fromEntries(['capture', 'import'].map((phase) => [phase, phaseRecord(`${phase}-timing`)]));
// Whether this pass reused the site's kept capture, or why it captured again (site-capture.mjs).
const captured = phaseRecord('capture');
const budgetExceeded = phaseRecord('capture-budget') ?? phaseRecord('import-budget');
const blockers = (findings) => findings && Object.fromEntries(findings.findings.filter((f) => f.severity === 'blocker').map((f) => [f.signature, occurrences(f)]));

const board = path.join(args.runs, `${args.slug}-scoreboard.jsonl`);
const previous = fs.existsSync(board) ? fs.readFileSync(board, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)).findLast((l) => l.blockers) ?? null : null;
// A pass whose evaluate could not measure everything (evaluate.mjs fails the
// step) has no counts: its partial findings would read as blockers fixed.
const evaluated = budgetExceeded ? null : read(`${pass}-eval/findings.json`);
const incomplete = evaluated ? [...new Set(unmeasuredFindings(evaluated.findings).map((f) => f.check))] : [];
const now = incomplete.length ? null : blockers(evaluated);
const triage = budgetExceeded ? null : read(`${pass}-triage/triage.json`);
// A deterministic import failure the import_failed step routed (import-failure.mjs):
// the supervisor waits on its issue.
const importFailed = budgetExceeded ? null : read(`${pass}-import-failure/import-failed.json`);
// One confirm per Cook and one for the issues no Cook worked: each wrote its
// verdicts and merges under the pass's confirm directory.
const confirms = !budgetExceeded && fs.existsSync(`${pass}-confirm`) ? fs.readdirSync(`${pass}-confirm`).map((dir) => read(`${pass}-confirm/${dir}/confirm.json`)).filter(Boolean) : [];
const confirm = confirms.length ? { confirmed: confirms.flatMap((c) => c.confirmed), refuted: confirms.flatMap((c) => c.refuted) } : null;

// Each Homeboy read is bounded so a slow diagnosis costs the scoreboard one
// field, never the step: a score that outlives its step timeout ends the chain.
const HOMEBOY_READ_MS = 90_000;
let run = null;
try { run = JSON.parse(execFileSync('homeboy', ['runs', 'show', args.instance, '--format', 'json'], { encoding: 'utf8', maxBuffer: 256 << 20, timeout: HOMEBOY_READ_MS })).data; } catch { /* recorded as null */ }
// How each Cook ended, from Homeboy's settled outcome (`agent-task status`
// `terminal_outcome`): a published PR the gate did not refuse is the only
// success; a refused gate (a draft PR included) is gate_failed; no change or a
// declined form is the agent giving up; infrastructure is Homeboy's mechanics,
// the loop's bug count. A Cook superseded by an active Cook on the same issue
// is not a failure. Diagnose only explains a failure: the acceptance gate's
// verdict line, or Homeboy's root cause.
const homeboy = (...argv) => { try { return JSON.parse(execFileSync('homeboy', argv, { encoding: 'utf8', maxBuffer: 64 << 20, timeout: HOMEBOY_READ_MS })).data; } catch { return null; } };
const FAILURE = { gate_refused: 'gate_failed', no_change: 'gave_up', agent_declined: 'gave_up', infrastructure: 'mechanics' };
const classify = (outcome) => {
  if (!outcome?.kind) return 'unknown';
  if (outcome.kind === 'published') return outcome.refused_gate ? 'gate_failed' : null;
  if (outcome.kind === 'superseded_by_active_cook') return null;
  return FAILURE[outcome.kind] ?? 'unknown';
};
// A Cook that stopped without a pull request explains itself in its review
// form: why it could not finish, else its summary. Homeboy keeps it untruncated.
const gaveUpReason = (runId) => {
  const form = homeboy('agent-task', 'review', runId)?.review_form;
  return form?.incomplete_reason || form?.summary || null;
};
const explain = (runId, outcome) => {
  if (FAILURE[outcome?.kind] === 'gave_up') { const reason = gaveUpReason(runId); if (reason) return reason; }
  const data = homeboy('agent-task', 'diagnose', runId);
  const verdict = (data?.gate_failure_outputs || []).join('\n').split('\n').filter((l) => l.startsWith('{"pass":')).map((l) => { try { return JSON.parse(l); } catch { return null; } }).at(-1);
  if (verdict) {
    if ('site' in verdict || 'error' in verdict) return verdict.error || verdict.site?.reason || verdict.corpus?.flatMap((r) => [...r.errors, ...r.differences].map((reason) => `${r.site}: ${reason}`))[0] || 'tools gate failed';
    if (verdict.skipped) return `${verdict.own.after === null ? 'the reduced page does not go from failing to passing' : `own blocker ${verdict.own.before}->${verdict.own.after}`}; stopped there, not measured: ${verdict.skipped.checks.join(' ')}`;
    const measured = `own blocker ${verdict.own?.before}->${verdict.own?.after}${verdict.own?.excess ? ` (excess ${verdict.own.excess.before}->${verdict.own.excess.after})` : ''}; regressed ${verdict.blockers_regressed?.join(' ') || 'none'}; ${verdict.visual_regressions?.length ?? 0} visual regressions${verdict.visual_dropped?.length ? `; ${verdict.visual_dropped.length} reference views dropped` : ''}`;
    const unconfirmed = (verdict.unconfirmed?.blockers.length ?? 0) + (verdict.unconfirmed?.visual.length ?? 0);
    return verdict.pass ? `acceptance passed (${measured})` : `${measured}${unconfirmed ? `; ${unconfirmed} other differences not confirmed` : ''}`;
  }
  return data?.root_cause?.message ?? outcome?.error_code ?? outcome?.kind ?? null;
};
// Where a Cook's time went: its whole wall time, how many attempts it took
// (each failed gate costs one), and the final attempt's phases. A pass is
// mostly Cook, so this is the line that says whether a slow pass waited for
// the runner, for the agent, or for a retry.
// Top-level attempt phases; the rest are their sub-phases.
const COOK_PHASES = ['schedule', 'stage.dependency_hydration', 'provider', 'gate', 'gate.replay', 'terminal.decision', 'promote', 'publish.aggregate'];
const ms = (a, b) => (a && b ? Math.max(0, Date.parse(b) - Date.parse(a)) : null);
const timing = (outer) => {
  const final = outer?.cook?.run_id ? homeboy('runs', 'show', outer.cook.run_id, '--format', 'json')?.payload?.run : null;
  const phases = Object.fromEntries((final?.resources?.phases || []).filter((p) => COOK_PHASES.includes(p.phase)).map((p) => [p.phase, Math.round(p.wall_ms / 6000) / 10]));
  return {
    minutes: Math.round((ms(outer?.started_at, outer?.finished_at) ?? 0) / 6000) / 10 || null,
    attempts: Number(outer?.cook?.run_id?.match(/-attempt-(\d+)-/)?.[1]) || null,
    final_attempt_minutes: Math.round((ms(final?.started_at, final?.finished_at) ?? 0) / 6000) / 10 || null,
    phases,
  };
};
// A Cook the workflow finished can still read without a terminal outcome:
// `agent-task status` timed out on a loaded runner, or Homeboy settled the
// outcome a moment after the item. Read it again, then fall back to
// diagnose's root cause, so a refused gate is scored gate_failed rather than
// unknown (seen once: a Cook whose re-verification on a moved main was
// red read as unknown, and status later said gate_refused).
const ROOT_CAUSE_OUTCOME = { 'agent_task.promotion_gate_failed': { kind: 'gate_refused' } };
const STATUS_RETRY_SECONDS = process.env.IMPORT_LOOP_STATUS_RETRY_SECONDS ?? '15';
const settledOutcome = (runId, wait = () => execFileSync('sleep', [STATUS_RETRY_SECONDS])) => {
  for (let attempt = 0; attempt < 2; attempt++) {
    const outcome = homeboy('agent-task', 'status', runId)?.terminal_outcome;
    if (outcome?.kind) return outcome;
    if (attempt === 0) wait();
  }
  const cause = homeboy('agent-task', 'diagnose', runId)?.root_cause?.class;
  return ROOT_CAUSE_OUTCOME[cause] ? { ...ROOT_CAUSE_OUTCOME[cause], from_root_cause: cause } : null;
};
const cooks = (run?.steps?.cook?.items || []).map((item, n) => {
  // A structural Cook's target: the wrapper pair triage pointed it at
  // (wrapper-census.mjs), so hit rate per pair is measurable and a failed
  // pair ranks last for the next Cook.
  const queued = triage?.cook_items?.[n];
  const cook = { issue: queued?.issue_url ?? null, signature: queued?.signature ?? null, ...(queued?.target ? { target: queued.target, target_route: queued.target_route ?? null } : {}), outcome: item.outcome ?? item.phase };
  if (!item.run_id) return cook;
  const terminal = settledOutcome(item.run_id);
  const outer = homeboy('runs', 'show', item.run_id, '--format', 'json')?.payload?.run ?? null;
  // Cook refuses before dispatch when the repro passes on base: the gate's
  // fresh capture did not show the finding, so it is intermittent, not a
  // Homeboy mechanics failure.
  const refusal = terminal?.kind === 'infrastructure' ? homeboy('agent-task', 'diagnose', item.run_id)?.root_cause?.details?.details?.classification : null;
  const failure = refusal === 'repro_passes_on_base' ? 'unreproduced' : classify(terminal);
  const settled = { ...cook, run: item.run_id, terminal: terminal?.kind ?? null, ...(terminal?.pr ? { pr: terminal.pr } : {}), timing: timing(outer) };
  if (!failure) return settled;
  // Homeboy's cook verdict names a mechanics failure directly (a GitHub
  // error, a lost runner); diagnose can quote the prompt instead.
  if (failure === 'unreproduced') return { ...settled, failure, cause: 'the acceptance gate passed on base: a fresh capture did not reproduce the finding' };
  const reason = failure === 'mechanics' ? outer?.cook?.reason : null;
  return { ...settled, failure, cause: String(reason ?? explain(item.run_id, terminal) ?? item.error ?? '').split(/\n|\\n/)[0].slice(0, 240) || null };
});
const merged = [...new Set(confirms.flatMap((c) => c.merged || []))];
const started = run?.job?.created_at_ms ?? null;

const line = {
  at: new Date().toISOString(),
  instance: args.instance,
  iteration: Number(args.iteration),
  ...(evaluated?.opened ? { opened: evaluated.opened } : {}),
  minutes: started ? Math.round((Date.now() - started) / 60000) : null,
  blocker_count: now ? Object.keys(now).length : null,
  solved: now ? Object.keys(now).length === 0 : null,
  occurrences: now ? Object.values(now).reduce((a, b) => a + b, 0) : null,
  blockers: now,
  // Measured blockers' value against their limit, so partial progress on
  // one (a share, a weight) shows between passes while its count stays 1.
  measures: now ? blockerMeasures(evaluated.findings) : null,
  // Blockers this pass found only in cells the previous pass never measured.
  newly_measured: now ? newlyMeasuredOnly(evaluated.progress) : null,
  // Blockers with at least a fifth fewer occurrences, or as many and a fifth
  // less excess, than the previous pass.
  improved: now ? improvedSignatures(evaluated.progress) : null,
  ...(incomplete.length ? { incomplete } : {}),
  // Also retain retries that recovered without producing a finding.
  ...(evaluated?.check_attempts ? { check_attempts: evaluated.check_attempts } : {}),
  // Against the previous pass on this board: what this pass's import fixed.
  removed: now && previous?.blockers ? Object.keys(previous.blockers).filter((s) => !(s in now)) : null,
  cooks,
  cook_outcomes: cooks.reduce((m, c) => { const k = c.terminal ?? c.outcome; return { ...m, [k]: (m[k] || 0) + 1 }; }, {}),
  cook_failures: cooks.filter((c) => c.failure).reduce((m, c) => ({ ...m, [c.failure]: (m[c.failure] || 0) + 1 }), {}),
  // What this pass cost, as Homeboy reports it (cost.mjs).
  cost: passCost(run, cooks),
  // What its wall time waited on: pass_wall_ms, step_times, critical_path.
  ...passTiming(run),
  capture: captured && { reused: captured.reused, recapture_reason: captured.recapture_reason, recapture_detail: captured.recapture_detail },
  phase_timing: phaseTiming,
  ...(budgetExceeded ? { step_budget_exceeded: budgetExceeded } : {}),
  tools: execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim(),
  confirmed: confirm?.confirmed?.map((c) => c.pr) ?? null,
  refuted: confirm?.refuted?.map((c) => c.pr) ?? null,
  merged,
  // One entry per issue, in first-seen order: an issue can track several
  // excepted findings.
  excepted: [...new Set(triage?.excepted?.map((c) => c.issue_url) ?? [])],
  design: triage?.design?.map((c) => c.issue_url) ?? [],
  awaiting_release: triage?.awaiting_release?.map((c) => ({ issue: c.issue_url, pr: c.pr })) ?? [],
  uncooked: triage?.uncooked?.map((c) => ({ issue: c.issue_url, reason: c.reason })) ?? [],
  // Nothing to Cook, judge or land: the chain stopped here (triage.mjs idle).
  ...(triage?.idle ? { idle: true } : {}),
  ...(importFailed ? { import_failed: { signature: importFailed.signature, owner_repo: importFailed.owner_repo, issue_url: importFailed.issue_url, subject: importFailed.subject, culprit: importFailed.bisect?.culprit ?? null, inputs: Object.fromEntries(Object.entries(importFailed.inputs).map(([axis, input]) => [axis, input.id])) } } : {}),
};
fs.appendFileSync(board, JSON.stringify(line) + '\n');

// A solved site joins the regression corpus, once, before retention drops what
// it joins from. The log names it by its public id.
if (line.solved && args.corpus) {
  try {
    const { addCorpusSite } = await import('./corpus-sites.mjs');
    const joined = addCorpusSite({ corpus: args.corpus, pass, ifMissing: true });
    if (joined.site) console.error(`[score] corpus: ${JSON.stringify(joined)}`);
  } catch (error) { console.error(`[score] corpus: did not join: ${error.message}`); }
}

// The site's current state in one page, rewritten every pass: what still
// blocks, where each blocker is tracked, and what its last Cook did.
const tracked = Object.fromEntries((triage?.tracked || []).map((t) => [t.signature, t]));
const lastCook = Object.fromEntries(cooks.filter((c) => c.signature).map((c) => [c.signature, c]));
const rows = Object.entries(now || {}).map(([signature, count]) => {
  const t = tracked[signature] || {};
  const c = lastCook[signature];
  const cook = t.excepted ? `out of scope: ${t.excepted.reason}` : t.awaiting_release ? `awaiting release: ${t.awaiting_release.pr} is not in the measured ${t.awaiting_release.repo} base` : t.uncooked ? `uncooked: ${t.uncooked}` : !c ? 'not cooked this pass' : c.failure ? `${c.failure}: ${c.cause ?? c.outcome}` : c.pr ? `published ${c.pr}` : c.terminal ?? c.outcome;
  return `| ${t.check ?? signature} (${t.subject ?? ''}, ${count}) | ${t.issue_url ?? 'untracked'} | ${cook.replace(/\|/g, '/')} |`;
});
fs.writeFileSync(path.join(args.runs, `${args.slug}-status.md`), [
  `# ${args.slug}: pass ${line.iteration}, ${line.blocker_count ?? '?'} blockers`,
  '',
  `${evaluated?.url ?? triage?.url ?? ''} · ${line.at} · tools ${line.tools.slice(0, 12)} · ${line.minutes ?? '?'} min this pass · merged ${merged.length ? merged.join(' ') : 'none'}`,
  '',
  budgetExceeded ? `step_budget_exceeded: ${budgetExceeded.phase} stopped after ${budgetExceeded.elapsed_seconds.toFixed(1)} seconds (budget ${budgetExceeded.budget_seconds}s). Review the phase budget before relaunching.` : importFailed ? `Import failed deterministically: ${importFailed.subject}. Tracked at ${importFailed.issue_url ?? 'untracked'} (${importFailed.owner_repo}${importFailed.bisect?.culprit ? `; the ${importFailed.bisect.culprit.axis} change reproduces it` : `; bisect ${importFailed.bisect?.status}`}). The supervisor waits on that issue.` : line.blocker_count === 0 ? 'Solved: no blockers remain.' : triage?.idle ? `Idle, stopped: nothing to Cook, judge or land. The supervisor relaunches the site when a tracked pull request head, the loop tools, a trunk the import depends on or an exception changes.\n\n| Blocker | Tracked at | Last Cook |\n|---|---|---|\n${rows.join('\n')}` : triage?.continue === false && triage.excepted?.length ? `Unsolved, stopped: every remaining blocker is excepted (${line.excepted.join(' ')}). Not a solved site; it needs guidance on those issues.\n\n| Blocker | Tracked at | Last Cook |\n|---|---|---|\n${rows.join('\n')}` : '| Blocker | Tracked at | Last Cook |\n|---|---|---|\n' + rows.join('\n'),
  '',
].join('\n'));
const delta = previous?.occurrences != null && line.occurrences != null ? ` (${line.occurrences - previous.occurrences >= 0 ? '+' : ''}${line.occurrences - previous.occurrences})` : '';
console.error(`[score] ${args.slug} pass ${line.iteration}: ${line.blocker_count} blockers, ${line.occurrences} occurrences${delta}; cooks ${JSON.stringify(line.cook_outcomes)}, failures ${JSON.stringify(line.cook_failures)}; merged ${merged.length ? merged.join(' ') : 'none'}; ${line.minutes} min${cooks.some((c) => c.timing) ? `; cook ${cooks.filter((c) => c.timing).map((c) => `${c.timing.minutes ?? '?'}m/${c.timing.attempts ?? '?'} attempts`).join(', ')}` : ''}`);
// What the chain's stop_unchanged compares: this pass's blockers (count and
// excess past their limits) and what it merged. A pass that merges a fix is
// progress the next pass's evaluation has yet to see.
const findings = evaluated;
const toolsProgress = (triage?.tracked || []).filter((item) => item.lane === 'tools' && item.tools_check?.verdict.pass).map((item) => `tools:${item.signature}:${item.tools_check.head}`).sort();
const progress = findings ? [...findings.findings.filter((f) => f.severity === 'blocker').map((f) => `${f.signature}:${occurrences(f)}:${excess(f)}`).sort(), ...toolsProgress, ...merged.map((m) => `merged:${m}`)] : null;
fs.writeFileSync(process.env.HOMEBOY_STEP_OUTPUT || '/dev/stdout', JSON.stringify({ blocker_count: line.blocker_count, occurrences: line.occurrences, merged: merged.length, minutes: line.minutes, board, progress }));
const removed = retain(args.runs, args.slug, args.iteration);
const ageDays = maxAgeDays(args['max-age-days'] || undefined);
const { stale, expired } = sweep(args.runs, 2, ageDays);
const observations = expireSourceObservations(ageDays);
expireClientPackages(ageDays);
const swept = stale.filter((s) => s.removed);
console.error(`[score] retention: ${removed} sites removed for ${args.slug}${swept.length ? `; swept ${swept.map((s) => `${s.slug}:${s.removed}`).join(' ')}` : ''}${expired.length ? `; expired ${expired.join(' ')}` : ''}${observations ? `; ${observations} source observations expired` : ''}`);
