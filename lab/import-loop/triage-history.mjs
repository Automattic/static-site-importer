import fs from 'node:fs';
import path from 'node:path';
import { regressedSignatures } from './bisect-report.mjs';

export function readJson(file) {
  return file && fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
}

// Score is the source of the structured terminal outcome. Index all retained
// chains: the same issue may have been Cooked on another site or chain.
export function cookOutcomes(runs, scoreboard, iteration, before) {
  const files = fs.existsSync(runs) ? fs.readdirSync(runs).filter((file) => file.endsWith('-scoreboard.jsonl')).map((file) => path.join(runs, file)) : [];
  const outcomes = new Map();
  const current = scoreboard && path.resolve(scoreboard);
  for (const file of new Set([...files, ...(current ? [current] : [])])) {
    if (!fs.existsSync(file)) continue;
    for (const line of fs.readFileSync(file, 'utf8').trim().split('\n').filter(Boolean)) {
      // Another chain may be appending its final line while this pass reads.
      let score;
      try { score = JSON.parse(line); } catch (error) {
        if (file === current) throw error;
        continue;
      }
      if ((before && score.at >= before) || (file === current && score.iteration >= iteration)) continue;
      for (const cook of score.cooks || []) {
        // Infrastructure, gate refusals, etc. are not new information and
        // do not clear an earlier stop on the issue.
        if (!cook.issue || !['no_change', 'agent_declined'].includes(cook.terminal) || (outcomes.get(cook.issue)?.at || '') > score.at) continue;
        outcomes.set(cook.issue, { ...cook, at: score.at, pass: `${file.slice(0, -'-scoreboard.jsonl'.length)}-p${score.iteration}` });
      }
    }
  }
  return outcomes;
}

export function stoppedCook(outcome, comments) {
  if (!['no_change', 'agent_declined'].includes(outcome?.terminal)) return {};
  const work = `${outcome.pass}-triage`;
  const evidence = readJson(path.join(work, 'decision-evidence.json'))?.[outcome.signature];
  const prior = evidence ? null : readJson(path.join(work, 'triage.json'));
  const findings = evidence ? null : readJson(path.join(`${outcome.pass}-eval`, 'findings.json'));
  const finding = findings?.findings.find((entry) => entry.signature === outcome.signature);
  const bisect = evidence ? null : [outcome.pass, outcome.pass.replace(/-p(\d+)$/, (_, n) => `-p${Number(n) - 1}`)]
    .map((pass) => readJson(`${pass}-bisect/bisect.json`)).find((entry) => entry?.status === 'complete');
  const attribution = evidence ? evidence.attribution : (regressedSignatures(bisect).some((entry) => entry.signature === outcome.signature)
    ? { repo: bisect.repo || 'blocks-engine', commit: bisect.culprit.commit } : null);
  const note = comments.find((comment) => comment.body.startsWith(`<!-- homeboy:key=agent-task-note:${outcome.run} `));
  const at = note?.createdAt ?? outcome.at;
  return {
    stopped: { terminal: outcome.terminal, bases: evidence?.bases ?? prior?.bases,
      attribution, ...(evidence || finding ? { measuredOwner: evidence?.measuredOwner ?? finding?.evidence?.measured_owner ?? null } : {}) },
    guidanceAfterStop: comments.some(({ body, createdAt }) => createdAt > at && !/^<!-- (?:import-loop:|homeboy:key=agent-task-note:)/.test(body)),
  };
}

export function previousRefutations(pass) {
  const prior = readJson(`${pass}-triage/triage.json`);
  const confirmDir = `${pass}-confirm`;
  const confirmed = fs.existsSync(confirmDir)
    ? fs.readdirSync(confirmDir).flatMap((dir) => readJson(path.join(confirmDir, dir, 'confirm.json'))?.refuted ?? []) : [];
  const skipped = readJson(`${pass}-triage/skipped-heads.json`);
  const refutations = new Map();
  for (const item of prior?.tracked || []) {
    const verdicts = confirmed.filter((v) => v.cells.some((cell) => cell.corpus || cell.signature === item.signature));
    const refs = new Map(verdicts.map((v) => [v.pr, { pr: v.pr, head: v.head, bases: prior.bases }]));
    if (item.refuted && !refs.has(item.refuted.pr)) {
      const { pr, head } = item.refuted;
      refs.set(pr, { pr, head, bases: prior.bases });
    }
    for (const reused of skipped?.[item.signature] || []) {
      if (!refs.has(reused.pr)) refs.set(reused.pr, reused);
    }
    refutations.set(item.signature, refs);
  }
  return refutations;
}
