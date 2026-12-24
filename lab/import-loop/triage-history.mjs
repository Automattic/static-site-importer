import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { regressedSignatures } from './bisect-report.mjs';
import { cookNoteOf, isCookNote } from './lib.mjs';
import { mostLeft } from './performance-replay.mjs';

export function readJson(file) {
  return file && fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : null;
}

// Every retained chain's scoreboard lines this pass may read, in pass order:
// [{ file, current, lines }]. A replay reads only what was scored before it.
export function scoreboards(runs, scoreboard, iteration, before) {
  const files = fs.existsSync(runs) ? fs.readdirSync(runs).filter((file) => file.endsWith('-scoreboard.jsonl')).map((file) => path.join(runs, file)) : [];
  const current = scoreboard && path.resolve(scoreboard);
  return [...new Set([...files, ...(current ? [current] : [])])].filter((file) => fs.existsSync(file)).map((file) => ({
    file,
    current: file === current,
    lines: fs.readFileSync(file, 'utf8').trim().split('\n').filter(Boolean).flatMap((line) => {
      // Another chain may be appending its final line while this pass reads.
      try { return [JSON.parse(line)]; } catch (error) {
        if (file === current) throw error;
        return [];
      }
    }).filter((score) => !(before && score.at >= before) && !(file === current && score.iteration >= iteration)),
  }));
}

// The tools commit a workflow instance's pass measured with: its triage.json
// `tools_commit`, or the HEAD of its `tools_base` checkout (a pass triaged
// before triage recorded the commit). The pass is found through the
// scoreboard line that names the instance. `current`: the running pass's
// `{ instance, commit }`, which has no scoreboard line yet. Null when the
// instance or its tools cannot be resolved.
export function passToolsCommit(runs, current = {}, revParse = gitHead) {
  const cache = new Map();
  return (instance) => {
    if (!instance) return null;
    if (instance === current.instance) return current.commit || null;
    if (!cache.has(instance)) {
      let commit = null;
      for (const { file, lines } of scoreboards(runs)) {
        const line = lines.findLast((score) => score.instance === instance);
        if (!line) continue;
        const triage = readJson(`${file.slice(0, -'-scoreboard.jsonl'.length)}-p${line.iteration}-triage/triage.json`);
        commit = triage?.tools_commit || (triage?.tools_base ? revParse(triage.tools_base) : null);
        break;
      }
      cache.set(instance, commit);
    }
    return cache.get(instance);
  };
}
const gitHead = (dir) => {
  const run = spawnSync('git', ['-C', dir, 'rev-parse', '--verify', 'HEAD^{commit}'], { encoding: 'utf8' });
  return run.status === 0 ? run.stdout.trim() : null;
};

// Score is the source of the structured terminal outcome. Index all retained
// chains: the same issue may have been Cooked on another site or chain.
export function cookOutcomes(runs, scoreboard, iteration, before) {
  const outcomes = new Map();
  for (const { file, lines } of scoreboards(runs, scoreboard, iteration, before)) {
    for (const score of lines) {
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

// A measure moved toward its limit when it ends at least a fifth closer to it,
// the improvement acceptance asks for (`ownChange` in progress.mjs).
const distance = ({ value, limit }) => Math.round(Math.abs(value - limit) * 1000) / 1000;
const towardLimit = (before, after) => Boolean(before && after) && distance(after) < distance(before) && distance(after) <= mostLeft(distance(before));
const prRef = (url) => String(url).replace(/^https:\/\/github\.com\/([^/]+\/[^/]+)\/pull\/(\d+)$/, '$1#$2');

// Merged Cooks whose blocker the next measured pass of the same chain still
// had, neither improved (`improved`: at least a fifth fewer occurrences, or as
// many with at least a fifth less excess) nor with its measure a fifth closer
// to its limit: each counts toward the issue's Cook cap like a failed Cook. A
// blocker the next pass found only in cells this pass never measured
// (`newly_measured`) was not left unimproved.
// `chains` are scoreboard line lists in pass order; the current pass joins its
// chain as a last line with its own blockers and measures. Pure: [{ issue, signature, pr, at }].
export function unimprovedMerges(chains) {
  // A merge names the pull request (`Org/repo#n`); a Cook names its PR URL.
  const cooks = new Map(chains.flat().flatMap((line) => line.cooks || []).filter((c) => c.pr && c.issue && c.signature).map((c) => [prRef(c.pr), c]));
  return chains.flatMap((lines) => lines.flatMap((line, index) => {
    const before = lines.slice(0, index + 1).findLast((l) => l.blockers);
    const after = lines.slice(index + 1).find((l) => l.blockers);
    if (!after) return [];
    return (line.merged || []).map((pr) => ({ pr, cook: cooks.get(pr) }))
      .filter(({ cook }) => cook && cook.signature in after.blockers && !after.newly_measured?.includes(cook.signature) && !after.improved?.includes(cook.signature) && !towardLimit(before?.measures?.[cook.signature], after.measures?.[cook.signature]))
      .map(({ pr, cook }) => ({ issue: cook.issue, signature: cook.signature, pr, at: line.at }));
  }));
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
  // The Cook's note, the loop's (cook-note.mjs) or Homeboy's from before it.
  const note = comments.find((comment) => cookNoteOf(comment.body, outcome.run));
  const at = note?.createdAt ?? outcome.at;
  return {
    stopped: { terminal: outcome.terminal, bases: evidence?.bases ?? prior?.bases,
      attribution, ...(evidence || finding ? { measuredOwner: evidence?.measuredOwner ?? finding?.evidence?.measured_owner ?? null } : {}) },
    guidanceAfterStop: comments.some(({ body, createdAt }) => createdAt > at && !isCookNote(body) && !/^<!-- import-loop:(?!tools-fix )/.test(body)),
  };
}

// The refutations a pass left for the next one, by signature and PR URL:
// { pr, head, bases, tools? }. A head skipped as an unchanged refutation
// (skipped-heads.json) carries forward the record it was skipped by, with the
// tools commit that record was judged with.
export function previousRefutations(pass) {
  const prior = readJson(`${pass}-triage/triage.json`);
  const confirmDir = `${pass}-confirm`;
  const confirmed = fs.existsSync(confirmDir)
    ? fs.readdirSync(confirmDir).flatMap((dir) => readJson(path.join(confirmDir, dir, 'confirm.json'))?.refuted ?? []) : [];
  const skipped = readJson(`${pass}-triage/skipped-heads.json`);
  const refutations = new Map();
  for (const item of prior?.tracked || []) {
    // A tools-lane verdict is the tools gate's, judged with the pass's tools
    // (confirm runs from triage's staged copy of the same commit): it records
    // that commit, and is reused only while it is still the tools base.
    const judged = { bases: prior.bases, ...(item.lane === 'tools' ? { tools: prior.tools_commit ?? null } : {}) };
    const verdicts = confirmed.filter((v) => v.cells.some((cell) => cell.corpus || cell.names || cell.signature === item.signature));
    const refs = new Map(verdicts.map((v) => [v.pr, { pr: v.pr, head: v.head, ...judged }]));
    if (item.refuted && !refs.has(item.refuted.pr)) {
      const { pr, head } = item.refuted;
      refs.set(pr, { pr, head, ...judged });
    }
    for (const reused of skipped?.[item.signature] || []) {
      if (!refs.has(reused.pr)) refs.set(reused.pr, reused);
    }
    refutations.set(item.signature, refs);
  }
  return refutations;
}
