// What the loop spends, from what Homeboy reports and nothing else: a value
// Homeboy does not report is null, never estimated.
import fs from 'node:fs';

const STEP = 'workflow.step.';
const round = (n, places = 2) => Math.round(n * 10 ** places) / 10 ** places;
const sum = (values) => values.reduce((a, b) => a + b, 0);

// One pass's cost. `run` is `homeboy runs show <instance>` data: its
// resources carry pass CPU and one `workflow.step.<id>` phase per step (wall
// and CPU). `cooks` are the scoreboard's Cooks, each with the wall `timing`
// read from its own Cook run.
export function passCost(run, cooks) {
  const phases = run?.resources?.phases;
  const launched = cooks.filter((c) => c.run);
  const minutes = launched.map((c) => c.timing?.minutes ?? null);
  return {
    steps: phases ? Object.fromEntries(phases.filter((p) => p.phase?.startsWith(STEP)).map((p) => [p.phase.slice(STEP.length), { wall_ms: p.wall_ms ?? null, cpu_seconds: p.cpu_seconds ?? null }])) : null,
    cpu_seconds: run?.resources?.cpu_seconds ?? null,
    cook_count: run ? launched.length : null,
    // One Cook without a reported wall time leaves the pass total unknown.
    cook_hours: run && minutes.every((m) => m != null) ? round(sum(minutes) / 60, 3) : null,
  };
}

const at = (time) => (time ? Date.parse(time) : null);
const latest = (runs) => runs.reduce((a, b) => (b.known > a.known ? b : a));
const loopSteps = () => JSON.parse(fs.readFileSync(new URL('./loop.json', import.meta.url), 'utf8')).steps;

// What a pass's wall time was spent waiting on, from the same `run` record:
// `step_times` (each step's start and end in ms from the pass start),
// `pass_wall_ms`, and `critical_path`, the chain of steps from the pass start
// to its score, each with the ms until the next one launched and its share.
// `steps` is the workflow definition; `now` ends a pass still being scored.
//
// A step starts when Homeboy launches it, so its time includes its queue, and
// its retries. Homeboy reports a retried step's first launch and any step's
// finish only while it keeps their jobs (Extra-Chill/homeboy#20970): without
// them, start or end is null. The path then needs only to know which of
// several needs settled last, and compares their latest launch plus reported
// run time. That sum is never recorded as an end. When it cannot tell,
// critical_path is null.
export function passTiming(run, { steps = loopSteps(), now = Date.now() } = {}) {
  const t0 = run?.job?.created_at_ms ?? null;
  if (t0 == null || !run.steps) return { pass_wall_ms: null, step_times: null, critical_path: null };
  const wall = (run.job.finished_at_ms ?? now) - t0;
  const since = (ms) => (ms == null ? null : ms - t0);
  const phases = new Map((run.resources?.phases ?? []).map((p) => [p.phase, p]));
  // One execution: a step, or one item of a fan-out.
  const execution = (step, entry, item) => {
    const first = entry.attempt > 1 ? at(entry.attempts?.find((a) => a.attempt === 1)?.queued_at) : entry.started_at_ms;
    const end = at(entry.finished_at);
    const phase = item == null ? phases.get(STEP + step) : null;
    const ran = entry.usage?.wall_ms ?? (phase?.instances === 1 ? phase.wall_ms : null);
    const launched = entry.started_at_ms ?? null;
    const known = end ?? (launched != null && ran != null ? launched + ran : null);
    // A retried step's phase sums every attempt: its last one ran no longer.
    const most = known ?? (launched != null && phase?.wall_ms != null ? launched + phase.wall_ms : null);
    return { step, item, start: since(first ?? null), end: since(end), known: since(known), most: since(most) };
  };
  // What a step ran in this pass: nothing when it was skipped or its result
  // was reused from another instance.
  const executions = (id) => {
    const entry = run.steps[id];
    if (!entry || entry.reused) return [];
    if (entry.items?.length) return entry.items.filter((i) => i.started_at_ms != null).map((i, n) => execution(id, i, i.index ?? n));
    return entry.started_at_ms == null ? [] : [execution(id, entry, null)];
  };
  const byId = new Map(steps.map((s) => [s.id, s]));
  // A need that did not run settled when its own needs did.
  const ranBefore = (id) => (byId.get(id)?.needs ?? []).flatMap((need) => {
    const ran = executions(need);
    return ran.length ? ran : ranBefore(need);
  });
  const ancestors = (id) => new Set((byId.get(id)?.needs ?? []).flatMap((need) => [need, ...ancestors(need)]));
  // The need whose finish launched this execution: null when none ran before
  // it, undefined when the record cannot tell. A `per_item` item waits only
  // for the item it was made from.
  const releasedBy = ({ step, item }) => {
    const def = byId.get(step);
    const source = def?.per_item && def.foreach?.match(/^\{\{steps\.(\w+)\.items\}\}$/)?.[1];
    const found = ranBefore(step).filter((e) => e.step !== source || e.item === item);
    // Skipped needs can lead to one step twice, or to a step another one
    // already waited for.
    const earlier = new Set(found.flatMap((e) => [...ancestors(e.step)]));
    const needs = [...new Map(found.filter((e) => !earlier.has(e.step)).map((e) => [`${e.step}/${e.item}`, e])).values()];
    if (needs.length < 2) return needs[0] ?? null;
    const known = needs.filter((e) => e.known != null);
    if (!known.length) return undefined;
    const last = latest(known);
    return needs.every((e) => e.known != null || (e.most != null && e.most <= last.known)) ? last : undefined;
  };
  const criticalPath = () => {
    const path = [];
    let current = executions('score')[0], until = wall;
    if (!current) return null;
    while (current) {
      const previous = releasedBy(current);
      if (previous === undefined) return null;
      const from = current.start ?? previous?.known ?? null;
      if (from == null) return null;
      path.unshift({ step: current.step, ...(current.item == null ? {} : { item: current.item }), ms: until - from, share: wall ? round((until - from) / wall, 4) : null });
      until = from;
      current = previous;
    }
    return path;
  };
  const span = (ran) => {
    const all = (key, pick) => (ran.length && ran.every((e) => e[key] != null) ? pick(...ran.map((e) => e[key])) : null);
    return { start_ms: all('start', Math.min), end_ms: all('end', Math.max) };
  };
  return {
    pass_wall_ms: wall,
    step_times: Object.fromEntries(Object.keys(run.steps).map((id) => [id, span(executions(id))])),
    critical_path: criticalPath(),
  };
}

// Cumulative cost of scoreboard lines against what they achieved. Sums cover
// the passes that report a value; `unreported` counts the passes that do not
// (lines scored before cost was recorded included). Each ratio counts only
// outcomes from the passes reporting its numerator. With no reported cost or
// no covered outcomes, the ratio is null.
export function costOf(lines) {
  const reporting = (key) => lines.filter((l) => l.cost?.[key] != null);
  const count = (passes, outcome) => sum(passes.map((l) => l[outcome]?.length ?? 0));
  const total = (passes, key, scale = 1) => passes.length ? round(sum(passes.map((l) => l.cost[key])) / scale) : null;
  const per = (value, outcomes) => (value != null && outcomes ? round(value / outcomes) : null);
  const cpu = reporting('cpu_seconds');
  const cook = reporting('cook_hours');
  const cpuHours = total(cpu, 'cpu_seconds', 3600);
  const cookHours = total(cook, 'cook_hours');
  const coverage = {
    cpu_hours: { passes: cpu.length, removed: count(cpu, 'removed') },
    cook_hours: { passes: cook.length, removed: count(cook, 'removed'), merged: count(cook, 'merged') },
  };
  return {
    passes: lines.length,
    unreported: { cpu_seconds: lines.length - cpu.length, cook_hours: lines.length - cook.length },
    cpu_hours: cpuHours,
    cook_hours: cookHours,
    cooks: total(reporting('cook_count'), 'cook_count'),
    removed: count(lines, 'removed'),
    merged: count(lines, 'merged'),
    coverage,
    per_removed: { cpu_hours: per(cpuHours, coverage.cpu_hours.removed), cook_hours: per(cookHours, coverage.cook_hours.removed) },
    cook_hours_per_merged: per(cookHours, coverage.cook_hours.merged),
  };
}

// Per site and in total. `boards` maps each site to its scoreboard lines,
// every chain's.
export function costSummary(boards) {
  return {
    sites: Object.fromEntries(Object.entries(boards).map(([site, lines]) => [site, costOf(lines)])),
    total: costOf(Object.values(boards).flat()),
  };
}

const hours = (value, unit) => `${value ?? '?'} ${unit} h`;
const passCount = (n) => `${n} ${n === 1 ? 'pass' : 'passes'}`;
const coveredRatio = (coverage, outcome, source, unit, ratio) =>
  `${coverage[outcome]} in ${passCount(coverage.passes)} with ${source}: ${ratio == null ? 'unknown' : `${hours(ratio, unit)} each`}`;

export function formatCost(cost) {
  const gaps = [cost.unreported.cpu_seconds && `${cost.unreported.cpu_seconds} without CPU`, cost.unreported.cook_hours && `${cost.unreported.cook_hours} without Cook hours`].filter(Boolean);
  const cpuRemoved = coveredRatio(cost.coverage.cpu_hours, 'removed', 'CPU', 'CPU', cost.per_removed.cpu_hours);
  const cookRemoved = coveredRatio(cost.coverage.cook_hours, 'removed', 'Cook hours', 'Cook', cost.per_removed.cook_hours);
  const cookMerged = coveredRatio(cost.coverage.cook_hours, 'merged', 'Cook hours', 'Cook', cost.cook_hours_per_merged);
  return `${hours(cost.cpu_hours, 'CPU')} and ${hours(cost.cook_hours, 'Cook')} (${cost.cooks ?? '?'} Cooks) over ${passCount(cost.passes)}${gaps.length ? ` (${gaps.join(', ')})` : ''}; `
    + `${cost.removed} blockers removed (${cpuRemoved}; ${cookRemoved}); ${cost.merged} merged fixes (${cookMerged})`;
}
