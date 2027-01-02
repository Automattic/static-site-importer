#!/usr/bin/env node
// The kept capture of a source site, shared by every chain of that site
// (<runs>/captures/<site key>/capture), and the one decision about it: reuse
// it, or capture the site again and why. The importer changes between passes,
// the source rarely does, so a pass captures again only for a RECAPTURE reason.
// A capture client release alone is not one: evaluate, triage and every gate
// compare with the client that made the capture (provenance.mjs).
//
// Usage: site-capture.mjs decide --url <canonical url> --pass <pass dir>
//          [--capture <kept capture dir>] [--max-age-days 7]
//   Prints { url, capture, reused, recapture_reason, recapture_detail, package,
//   captured_at, incomplete } and records it as <pass>-capture.json, with the
//   workflow instance, for score.mjs.
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { captureName } from './capture-dir.mjs';
import { isEntry } from './entry.mjs';
import { args, canonicalSiteUrl, gh, linksPull, owningPulls } from './lib.mjs';
import { captureProvenance } from './provenance.mjs';
import { hasUploadDate, UPLOAD_FILES, UPLOAD_MARKER } from './upload.mjs';
import { uploadId } from './public-text.mjs';

export const RECAPTURE = {
  none: 'no_kept_capture',
  options: 'capture_options_changed',
  routes: 'capture_routes_missing',
  findings: 'capture_findings_recorded',
  age: 'capture_too_old',
  fix: 'client_fix_released',
};
export const DEFAULT_MAX_AGE_DAYS = 7;

const readJson = (file) => { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch { return null; } };
const compareClient = readJson(new URL('./compare-client.json', import.meta.url));
const repos = readJson(new URL('./repos.json', import.meta.url));
const receiptOf = (capture) => path.join(capture, 'capture-receipt.json');
// When a capture was taken: the client writes its receipt last, and a copy keeps its time.
const takenAt = (capture) => fs.statSync(receiptOf(capture)).mtimeMs;
const listed = (dir, pattern) => { try { return fs.readdirSync(dir).filter((name) => pattern.test(name)).map((name) => path.join(dir, name)); } catch { return []; } };

// The site's kept capture path. The key is the canonical URL's: a readable
// name and a digest, since the name drops the query.
export function keptCapture(runs, url) {
  const site = canonicalSiteUrl(url);
  if (!site) throw new Error('capture: expected a source site URL');
  const key = `${captureName(site).slice(0, 60)}-${createHash('sha1').update(site).digest('hex').slice(0, 8)}`;
  return path.join(path.resolve(runs), 'captures', key, 'capture');
}

// The kept capture, after taking over the newest one a chain kept under its
// slug (<runs>/<slug>-capture) when the site has none yet. The slug's copy
// stays for a pass still reading it; hard links make the takeover cheap.
export function siteCapture(runs, url) {
  const kept = keptCapture(runs, url);
  if (fs.existsSync(kept)) return kept;
  const site = canonicalSiteUrl(url);
  const [newest] = listed(runs, /-capture$/).filter((dir) => fs.existsSync(receiptOf(dir)))
    .sort((a, b) => takenAt(b) - takenAt(a))
    .filter((dir) => canonicalSiteUrl(readJson(receiptOf(dir))?.source?.url) === site);
  if (!newest) return kept;
  const staged = `${kept}.staging-${process.pid}`;
  fs.mkdirSync(path.dirname(kept), { recursive: true });
  try { execFileSync('cp', ['-Rpl', newest, staged], { stdio: 'ignore' }); } catch {
    fs.rmSync(staged, { recursive: true, force: true });
    fs.cpSync(newest, staged, { recursive: true, preserveTimestamps: true });
  }
  try { fs.renameSync(staged, kept); } catch (error) {
    // Another step of the site took one over first.
    fs.rmSync(staged, { recursive: true, force: true });
    if (!fs.existsSync(kept)) throw error;
    return kept;
  }
  console.error(`[capture] took over ${newest} as ${kept}`);
  return kept;
}

// The site's records of one kind across all its chains, newest first.
const recordsOf = (runs, pattern, name, since = 0) => listed(runs, pattern).map((dir) => path.join(dir, name))
  .flatMap((file) => { const at = fs.statSync(file, { throwIfNoEntry: false })?.mtimeMs; return at > since ? [{ file, at }] : []; })
  .sort((a, b) => b.at - a.at);
function* siteJson(runs, site, ...rest) {
  for (const { file } of recordsOf(runs, ...rest)) {
    const record = readJson(file);
    if (record && canonicalSiteUrl(record.url) === site) yield record;
  }
}

// The routes capture.sh resumes for: failed browser captures.
const MISSING = new Set(['route_capture_failed', 'route_capture_pending', 'route_capture_skipped_budget', 'route_capture_timeout']);

// What says the kept capture is incomplete: its receipt's failed routes, and
// the capture-owned blockers of the last evaluate that measured it (one written
// before the capture was taken measured another). Advisories describe choices
// (template sampling, dead source links), not a defect.
function incompleteness(runs, site, capture, receipt) {
  const routes = [...new Set((receipt.discoveryDiagnostics || []).filter(({ code }) => MISSING.has(code)).map(({ url }) => url))];
  const evaluated = siteJson(runs, site, /-p\d+-eval$/, 'findings.json', takenAt(capture)).next().value;
  const findings = (evaluated?.findings || []).filter((f) => f.owner_repo === compareClient.owner_repo && f.severity === 'blocker' && f.measured !== false);
  return { routes, findings };
}

// A merged change in the client's repository that links an issue recorded for
// this site (a tracked finding or a routed import failure), is missing from the
// client that made the capture, and is in the release a new capture would use.
function releasedFix(runs, site, tag, run) {
  const issues = new Set();
  for (const triage of siteJson(runs, site, /-p\d+-triage$/, 'triage.json')) for (const item of triage.tracked || []) if (/^https:/.test(item.issue_url)) issues.add(item.issue_url);
  for (const failed of siteJson(runs, site, /-p\d+-import-failure$/, 'import-failed.json')) if (/^https:/.test(failed.issue_url)) issues.add(failed.issue_url);
  if (!issues.size) return null;
  const { github, branch } = repos[compareClient.owner_repo];
  const linked = owningPulls(github, branch, run, 200).flatMap((pr) => {
    const issue = [...issues].find((url) => linksPull(pr, url));
    return issue && pr.commit ? [{ ...pr, issue }] : [];
  });
  if (!linked.length) return null;
  const contains = (release, commit) => ['behind', 'identical'].includes(run('api', `repos/${github}/compare/${release}...${commit}`, '--jq', '.status').trim());
  const missing = linked.filter((pr) => !contains(tag, pr.commit));
  if (!missing.length) return null;
  const newest = execFileSync('bash', [new URL('./capture.sh', import.meta.url).pathname, 'package'], { encoding: 'utf8' }).trim();
  const release = newest.match(/\/releases\/download\/([^/]+)\//)?.[1];
  if (!release) throw new Error(`capture: no release tag in ${newest}`);
  const fix = release === tag ? null : missing.find((pr) => contains(release, pr.commit));
  if (!fix) console.error(`[capture] ${missing.map((pr) => pr.url).join(' ')} merged but not in ${release}; reusing the kept capture`);
  return fix ? { pr: fix.url, issue: fix.issue, release } : null;
}

export function decideCapture({ runs, url, capture, maxAgeDays = DEFAULT_MAX_AGE_DAYS, now = Date.now(), run = gh }) {
  const site = canonicalSiteUrl(url);
  const base = { url: site, capture, reused: false, recapture_reason: null, recapture_detail: null, package: null, captured_at: null, incomplete: [] };
  const receipt = readJson(receiptOf(capture));
  if (!receipt) return { ...base, recapture_reason: RECAPTURE.none };
  const { routes, findings } = incompleteness(runs, site, capture, receipt);
  const incomplete = [...routes.map((route) => `route:${route}`), ...findings.map((f) => `finding:${f.signature}`)];
  const kept = { ...base, package: receipt.producer?.package ?? null, captured_at: new Date(takenAt(capture)).toISOString(), incomplete };
  const again = (reason, detail) => ({ ...kept, recapture_reason: reason, recapture_detail: detail });

  const options = Object.entries(compareClient.capture_options).filter(([name, value]) => receipt.captureOptions?.[name] !== value).map(([name]) => name);
  if (options.length) return again(RECAPTURE.options, options);
  // Evaluate refuses a capture that names no client, so it is no usable one.
  let provenance;
  try { provenance = captureProvenance(capture); } catch (error) { return again(RECAPTURE.none, error.message); }
  kept.package = provenance.package;
  // Capturing again is worth it once per gap. What the previous capture lacked
  // too (<capture>-record.json) survived a recapture: only a client fix or a
  // changed source can clear it, which the other reasons cover.
  const survived = new Set(readJson(`${capture}-record.json`)?.recaptured_for);
  const newRoutes = routes.filter((route) => !survived.has(`route:${route}`));
  if (newRoutes.length) return again(RECAPTURE.routes, newRoutes);
  const newFindings = findings.filter((f) => !survived.has(`finding:${f.signature}`));
  if (newFindings.length) return again(RECAPTURE.findings, newFindings.map((f) => `${f.check}:${f.signature}`));
  const days = (now - takenAt(capture)) / 86400e3;
  if (days > maxAgeDays) return again(RECAPTURE.age, { age_days: Math.round(days * 10) / 10, max_age_days: maxAgeDays });
  const fix = releasedFix(runs, site, provenance.tag, run);
  if (fix) return again(RECAPTURE.fix, fix);
  return { ...kept, reused: true };
}

if (isEntry(import.meta.url)) {
  if (process.argv[2] !== 'decide' || !args.url || !args.pass) throw new Error('usage: site-capture.mjs decide --url <url> --pass <pass dir> [--capture <dir>] [--max-age-days <n>]');
  const maxAgeDays = Number(args['max-age-days'] || DEFAULT_MAX_AGE_DAYS);
  if (!Number.isFinite(maxAgeDays) || maxAgeDays < 0) throw new Error(`capture: invalid maximum age ${args['max-age-days']}`);
  const runs = path.dirname(path.resolve(args.pass));
  const upload = uploadId(canonicalSiteUrl(args.url));
  if (Boolean(upload) !== Boolean(args.upload)) throw new Error('capture: expected an upload snapshot for an upload site');
  const revision = args.upload && path.basename(args.upload);
  if (revision && !/^[0-9a-f]{64}$/.test(revision)) throw new Error('capture: invalid upload revision');
  const kept = upload
    ? path.join(path.dirname(keptCapture(runs, args.url)), revision, 'capture')
    : siteCapture(runs, args.url);
  const capture = args.capture || kept;
  const decision = decideCapture({ runs, url: args.url, capture, maxAgeDays: upload ? Infinity : maxAgeDays });
  if (upload) {
    const marker = path.join(capture, UPLOAD_MARKER);
    const saved = fs.existsSync(marker) ? fs.readFileSync(marker, 'utf8').trim() : null;
    if (saved !== revision || !fs.statSync(path.join(capture, UPLOAD_FILES), { throwIfNoEntry: false })?.isDirectory()) {
      Object.assign(decision, { reused: false, recapture_reason: saved && saved !== revision ? 'upload_files_changed' : RECAPTURE.none });
    } else if (!hasUploadDate(capture)) {
      Object.assign(decision, { reused: false, recapture_reason: RECAPTURE.options, recapture_detail: ['upload_date'] });
    }
  }
  // Retention (retain.mjs) expires a site's captures by their last use.
  const home = path.dirname(upload ? keptCapture(runs, args.url) : decision.capture);
  if (!args.capture && fs.existsSync(home)) fs.utimesSync(home, new Date(), new Date());
  fs.mkdirSync(runs, { recursive: true });
  fs.writeFileSync(`${args.pass}-capture.json`, `${JSON.stringify({ instance: process.env.HOMEBOY_WORKFLOW_INSTANCE || null, ...decision })}\n`);
  console.log(JSON.stringify(decision));
}
