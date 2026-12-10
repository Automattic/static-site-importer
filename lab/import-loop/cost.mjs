// What the loop spends, from what Homeboy reports and nothing else: a value
// Homeboy does not report is null, never estimated.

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
