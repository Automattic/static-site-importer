#!/usr/bin/env node
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { execFileSync, spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { args, gh, repoClone } from './lib.mjs';
import { gitNetwork } from './git-network.mjs';
import { useWordPress } from './studio.mjs';
import { measuredBases } from './bases.mjs';
import { captureDir } from './capture-dir.mjs';
import { measurementOf, occurrences } from './progress.mjs';
import { bisectSearch, bisectDecision } from './bisect-search.mjs';

const read = (file) => JSON.parse(fs.readFileSync(file, 'utf8'));
// Probe re-imports run the pass's WordPress version (the loop's `wp_version` input).
useWordPress(args['wp-version']);
const work = path.resolve(args.work);
fs.mkdirSync(work, { recursive: true });
const output = path.join(work, 'bisect.json');
const write = (value) => { fs.writeFileSync(`${output}.tmp`, JSON.stringify(value, null, 2)); fs.renameSync(`${output}.tmp`, output); return value; };
const current = read(args.findings);
const runs = path.dirname(work);
const previousPath = args.previous || path.join(runs, `${args.slug}-p${Number(args.iteration) - 1}-triage`, 'triage.json');
const previousFindings = args['previous-findings'] || path.join(runs, `${args.slug}-p${Number(args.iteration) - 1}-eval`, 'findings.json');
const previous = fs.existsSync(previousPath) ? read(previousPath) : null;
const engine = 'blocks-engine';
const importer = 'static-site-importer';
const previousBases = { ...previous?.bases, [engine]: args.prev || previous?.bases?.[engine] };
const regressed = current.progress?.regressed;

async function run() {
  const skip = (decision) => write({ prev: previousBases[engine], cur: args.cur, ...decision });
  if (!regressed?.length || !previousBases[engine]) return skip(bisectDecision(previousBases, {}, regressed));
  let cache;
  const probes = [];
  let signatures = [];
  let target = {};
  let narrowed;
  const finish = (value) => {
    const result = write({ ...target, probes, signatures, ...value });
    if (cache) fs.writeFileSync(cache, JSON.stringify(result, null, 2));
    return result;
  };
  const interrupted = () => {
    finish({ status: 'inconclusive', reason: 'bisect step timeout', range: narrowed });
    process.exit(0);
  };
  const deadline = setTimeout(interrupted, 170 * 60_000);
  process.once('SIGTERM', interrupted);
  try {
    const repos = read(new URL('./repos.json', import.meta.url));
    const source = path.resolve(args.source);
    const reimport = { capture: fs.realpathSync(captureDir(source, current.url)), ssi_zip: path.resolve(args['ssi-zip']) };
    const recorded = args.current ? read(args.current).bases : current.bases;
    const currentBases = {
      ...(recorded || measuredBases(args.cur, reimport, repos, read(new URL('./compare-client.json', import.meta.url)))),
      ...(args.cur ? { [engine]: args.cur } : {}),
    };
    const decision = bisectDecision(previousBases, currentBases, regressed);
    if (decision.status === 'skipped') return skip(decision);
    target = decision.status === 'needs_attribution' ? { unprobeable: decision.unprobeable } : decision;
    const baseKey = (bases) => Object.keys(repos).map((repo) => bases[repo]);
    const cacheKey = createHash('sha256').update(JSON.stringify([current.url, fs.statSync(path.join(reimport.capture, 'capture-receipt.json')).mtimeMs, baseKey(previousBases), baseKey(currentBases)])).digest('hex');
    cache = path.join(runs, `bisect-cache-${cacheKey}.json`);
    if (fs.existsSync(cache)) return write(read(cache));

    const before = read(previousFindings);
    signatures = regressed.map(({ signature }) => {
      const finding = current.findings.find((f) => f.signature === signature);
      const cells = finding.occurrences.map(({ route, source_route, width }) => ({ route, source_route, width }));
      return { signature, check: measurementOf(finding), cells, before: occurrences(before.findings.find((f) => f.signature === signature), cells), after: occurrences(finding, cells) };
    });
    const engineClone = path.resolve(args[engine]);
    // Workers use separate trees, imports and servers; never exceed the same
    // CPU-derived width used by checkHeads, nor two simultaneous probes.
    const width = Math.min(2, Math.max(1, Math.floor(os.availableParallelism() / 4)));
    let active = 0;
    const waiting = [];
    const probe = async ({ repo, commit, engineCommit, importerCommit, importerClone }) => {
      if (active >= width) await new Promise((resolve) => waiting.push(resolve));
      active++;
      try {
        const dir = path.join(work, repo ? commit : 'attribution');
        fs.mkdirSync(dir, { recursive: true });
        const config = path.join(dir, 'probe.json');
        fs.writeFileSync(config, JSON.stringify({ commit: engineCommit, dir, clone: engineClone, paths: repos[engine].candidate.paths, importer: importerClone && { clone: importerClone, commit: importerCommit }, reimport, source, url: current.url, signatures }));
        await new Promise((resolve, reject) => {
          const log = fs.openSync(path.join(dir, 'probe.log'), 'w');
          const child = spawn(process.execPath, [new URL('./bisect-probe.mjs', import.meta.url).pathname, '--config', config], { stdio: ['ignore', log, log], timeout: 45 * 60_000 });
          fs.closeSync(log);
          const stop = () => child.kill('SIGTERM');
          process.once('exit', stop);
          child.on('error', (error) => { process.removeListener('exit', stop); reject(error); });
          child.on('exit', (code, signal) => {
            process.removeListener('exit', stop);
            code === 0 ? resolve() : reject(new Error(`probe ${repo ? commit : 'attribution'}: ${signal || code}`));
          });
        });
        const counts = read(path.join(dir, 'counts.json'));
        probes.push({ repo, commit, bases: { [engine]: engineCommit, [importer]: importerCommit }, counts });
        return counts;
      } finally { active--; waiting.shift()?.(); }
    };
    let attribution;
    if (decision.status === 'needs_attribution') {
      attribution = await probe({ repo: null, commit: previousBases[engine], engineCommit: previousBases[engine], importerCommit: currentBases[importer] });
      const attributed = bisectDecision(previousBases, currentBases, signatures, attribution);
      if (attributed.status === 'inconclusive') return finish(attributed);
      target = attributed;
    }
    const { repo, prev, cur } = target;
    narrowed = { prev, cur };
    const clone = repo === engine ? engineClone : path.resolve(args[importer] || repoClone(repos[repo].github, path.dirname(path.dirname(engineClone))));
    const git = (...cmd) => execFileSync('git', ['-C', clone, ...cmd], { encoding: 'utf8' }).trim();
    for (const sha of [prev, cur]) {
      try { git('cat-file', '-e', `${sha}^{commit}`); }
      catch { gitNetwork(['-C', clone, 'fetch', '-q', '--no-write-fetch-head', 'origin', sha]); }
    }
    if (git('merge-base', prev, cur) !== git('rev-parse', prev)) throw new Error('previous base is not an ancestor');
    const commits = git('log', '--first-parent', '--reverse', '--format=%H%x09%s', `${prev}..${cur}`).split('\n').filter(Boolean).filter((line) => !/\t(?:chore(?:\(release\))?:? release|release(?:\(|:| )|chore\(release\))/i.test(line)).map((line) => line.split('\t')[0]);
    if (!commits.length) throw new Error('no non-release commits');

    // Reproduce between range ends on this capture before searching. A BE
    // attribution probe already measured the previous end with the same zip.
    const memo = new Map();
    if (repo === engine && attribution) memo.set(prev, Promise.resolve(attribution));
    const once = (commit) => {
      if (!memo.has(commit)) memo.set(commit, repo === importer
        ? probe({ repo, commit, engineCommit: previousBases[engine], importerCommit: commit, importerClone: clone })
        : probe({ repo, commit, engineCommit: commit, importerCommit: currentBases[importer] }));
      return memo.get(commit);
    };
    const [base, head] = await Promise.all([once(prev), once(commits.at(-1))]);
    signatures = signatures.filter((s) => head[s.signature] > base[s.signature]).map((s) => ({ ...s, before: base[s.signature] }));
    if (!signatures.length) return finish({ status: 'not_reproduced', reason: 'no regressed signature grows between the range ends on this capture' });
    const result = await bisectSearch(commits, prev, once, (counts) => signatures.some((s) => counts[s.signature] > s.before), base, (range) => { narrowed = range; });
    let culprit;
    if (result.status === 'complete') {
      const github = repos[repo].github;
      const subject = git('show', '-s', '--format=%s', result.commit);
      const number = subject.match(/\(#(\d+)\)$/)?.[1] || JSON.parse(gh('api', `repos/${github}/commits/${result.commit}/pulls`))[0]?.number;
      if (!number) throw new Error('culprit PR not found');
      culprit = { commit: result.commit, pr: `https://github.com/${github}/pull/${number}`, diff_stat: git('show', '--format=', '--stat', result.commit) };
    }
    return finish({ ...result, culprit });
  } catch (error) {
    return finish({ status: 'inconclusive', reason: error.message, range: narrowed });
  } finally {
    clearTimeout(deadline);
    process.removeListener('SIGTERM', interrupted);
  }
}
const result = await run();
console.log(JSON.stringify({ bisect_path: output, status: result.status }));
