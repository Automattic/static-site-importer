import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { measurementPending } from './acceptance.mjs';
import { routeOf } from './changed-routes.mjs';
import { checkImport } from './checks.mjs';
import { captureName } from './capture-dir.mjs';
import { containsCommit, gh, linkCapture, reimportSite } from './lib.mjs';
import { measurementOf, readsRoute, unmeasuredFindings, viewLoss } from './progress.mjs';
import { deleteSite } from './studio.mjs';
import { exportEngine } from './triage-gate.mjs';

// Only replace a dispatch when its own check positively measured the cells.
export async function recheckCook(action, finding, recheck) {
  if (!['cook', 'design', 'tools_cook'].includes(action.type) || finding.measured === false) return action;
  try {
    const result = await recheck(finding);
    if (!result) return action;
    const { release, state, before } = result;
    if (!Object.keys(release).length || !finding.occurrences.length) return action;
    const check = measurementOf(finding);
    const coverage = state.coverage.filter((entry) => entry.check === check);
    if (!coverage.length || coverage.some(({ status, not_judged, not_pressed, not_shown, over_limit }) =>
      status !== 'measured' || [not_judged, not_pressed, not_shown, over_limit].some((list) => list?.length))) return action;
    if (finding.occurrences.some((cell) => {
      const route = routeOf(cell);
      return route != null && (!readsRoute(state, route, check)
        || (['editor', 'block_duplicated_content', 'theme_checks'].includes(check) && !coverage.some(({ inspected }) => inspected?.includes(route))));
    })) return action;
    if (check === 'editor' && state.editor_not_applicable?.some(({ checks }) => checks?.includes(finding.check))) return action;
    // A theme without an editable entity is reported before route CSS is read.
    if (check === 'theme_checks' && state.findings.some(({ check, evidence }) =>
      check === 'theme_live_restyle' && evidence === 'No editable Global Styles entity')) return action;
    if (check === 'visual_parity' && finding.occurrences.some((cell) => {
      const matches = (view) => view.route === routeOf(cell) && view.width === cell.width;
      const was = before?.visual?.find(matches), now = state.visual?.find(matches);
      return !was || !now?.verified || viewLoss(finding, cell, was, now);
    })) return action;
    if (measurementPending(finding, unmeasuredFindings(state.findings)) || state.findings.some((f) =>
      (finding.signature != null && f.signature === finding.signature) || (f.check === finding.check && f.subject === finding.subject))) return action;
    return { type: 'fixed_by_release', record: action.record, fixed_by_release: release };
  } catch { return action; }
}

// Lazy: only prospective Cooks need release metadata. Cache even an unsuccessful
// import so one pass never imports twice for this check.
export function releaseRecheck({ repos, clones, bases, transformer, reimport, result, work, wpCli, log }) {
  const dir = path.resolve(work, 'release-recheck');
  const site = path.join(dir, 'site');
  const source = path.join(dir, 'source');
  let imported;
  let checked = 0;
  const prepare = () => {
    if (!result.site || !wpCli) return null;
    // reimport.sh writes this receipt after the import command returns.
    const receipt = fs.statSync(path.join(result.site, '.studio-import', 'receipt.log'), { throwIfNoEntry: false });
    if (!receipt) return null;
    const latest = (repo, filter) => JSON.parse(gh('api', `repos/${repos[repo].github}/releases?per_page=100`, '--jq',
      `[.[] | select(.draft == false and .prerelease == false) | select(${filter})] | sort_by(.published_at) | last`).trim() || 'null');
    const resolve = (repo, tag) => {
      const sha = gh('api', `repos/${repos[repo].github}/commits/${tag}`, '--jq', '.sha').trim();
      if (!/^[a-f0-9]{40}$/.test(sha)) throw new Error(`cannot resolve ${repo} ${tag}`);
      return sha;
    };
    const importer = 'static-site-importer', engine = 'blocks-engine';
    const ssi = latest(importer, 'any(.assets[]; .name == "static-site-importer.zip" and .state == "uploaded")');
    const be = latest(engine, '.tag_name | startswith("php-transformer-v")');
    const release = {};
    let zip = reimport.ssi_zip, php = transformer;
    if (Date.parse(ssi?.published_at) > receipt.mtimeMs && resolve(importer, ssi.tag_name) !== bases[importer]) {
      fs.mkdirSync(dir, { recursive: true });
      zip = path.join(dir, 'static-site-importer.zip');
      execFileSync('bash', [new URL('./ssi-release.sh', import.meta.url).pathname, zip], { env: { ...process.env, SSI_ZIP: '', SSI_RELEASE_TAG: ssi.tag_name } });
      release[importer] = ssi.tag_name;
    }
    if (Date.parse(be?.published_at) > receipt.mtimeMs) {
      const commit = resolve(engine, be.tag_name);
      // The pass usually measures trunk, which may already contain this release.
      const alreadyMeasured = containsCommit(clones[engine], bases[engine], commit);
      if (alreadyMeasured == null) throw new Error(`cannot compare ${be.tag_name} with the measured engine`);
      if (!alreadyMeasured) {
        const out = path.join(dir, `engine-${commit}`);
        exportEngine(clones[engine], commit, out, repos[engine].candidate.paths);
        php = path.join(out, 'php-transformer');
        release[engine] = be.tag_name;
      }
    }
    if (!Object.keys(release).length) return null;
    linkCapture(reimport.capture, path.join(source, captureName(result.url)));
    return { release, url: reimportSite(php, { ...reimport, ssi_zip: zip }, site) };
  };
  return {
    async check(finding) {
      const started = Date.now();
      try {
        imported ??= Promise.resolve().then(prepare);
        const candidate = await imported;
        if (!candidate?.url) return null;
        const check = measurementOf(finding);
        const scope = [{ check, cells: check === 'authoring_parity' ? [{ route: null }] : finding.occurrences }];
        const { measuredResult: state } = await checkImport({ source, site, url: result.url, 'wp-url': candidate.url, 'wp-cli': wpCli,
          out: path.join(dir, `check-${++checked}`), 'check-scope': scope }, { serve: 'required' });
        log(finding.signature, `release recheck took ${((Date.now() - started) / 1000).toFixed(1)}s`);
        return { release: candidate.release, state, before: result };
      } catch (error) {
        log(finding.signature, `release recheck failed after ${((Date.now() - started) / 1000).toFixed(1)}s:`, error.message);
        return null;
      }
    },
    close() {
      if (!imported || !fs.existsSync(path.join(site, 'wp-config.php'))) return;
      try { deleteSite(site); } catch (error) { log('release recheck cleanup:', error.message); }
    },
  };
}
