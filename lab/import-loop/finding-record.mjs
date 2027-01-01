// The loop's own record of each tracked finding, and the public text made from it.
//
// <runs>/findings/<site id>/<signature>.json holds the finding as measured
// (every cell and its evidence), the issues it is tracked on, and the full text
// of what the loop wrote about it: issue bodies with their reduced page and
// repro, reroutes, and Cook summaries. Every site has the same record. This
// module is its only writer and its only reader.
//
// What GitHub gets depends on the site (public-text.mjs): a public demo's text is
// posted whole. For any other site only facts the loop computed are posted, with
// a marker that names the kept text:
//
//   <!-- import-loop:kept <site id>/<signature> <text id> -->
//
// `keptText` puts the full text back wherever the loop reads an issue or a
// comment. Without a record behind the marker, or without a marker (a demo, or an
// issue older than the record), the posted text is what there is.
//
// Kept texts name the site by its id, as public text does, so another private
// site tracked on the same issue reads the page but not whose it is.
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { checkRight, checkWrong, gh as defaultGh, rerouteOf, trustedComment } from './lib.mjs';
import { TOOLS_LANE } from './decide.mjs';
import { declaredSite, publicId, publicText, siteId, siteSecret } from './public-text.mjs';

export const RECORDS = 'findings';
const SCHEMA = 'import-loop/finding-record/v1';
const MARKER = /<!-- import-loop:kept (site-[0-9a-f]{12})\/([\w-]+) ([0-9a-f]{16}) -->/;
const REPOS = JSON.parse(fs.readFileSync(new URL('./repos.json', import.meta.url), 'utf8'));

const readRecord = (file) => { try { return JSON.parse(fs.readFileSync(file, 'utf8')); } catch (error) { if (error.code === 'ENOENT') return null; throw error; } };
const fileOf = (runs, id, signature) => {
  if (!/^[\w-]+$/.test(signature ?? '')) throw new Error(`finding_record_signature_invalid: ${signature}`);
  return path.join(runs, RECORDS, id, `${signature}.json`);
};
// The declared site's record file, or null while the step declared no site.
export function recordFile(signature) {
  const { url, runs } = declaredSite();
  return url ? fileOf(runs, siteId(url, siteSecret(runs)), signature) : null;
}

const textId = (text) => createHash('sha256').update(text).digest('hex').slice(0, 16);

// Keep what is known about a finding: `finding` as measured, a full `text`,
// the `issue` it is about, and `tracked`, the issue the finding is on now, whose
// body is `text`. Returns the text's id. Written whole, then renamed into place.
export function keep(signature, { finding, text, issue, tracked } = {}) {
  const file = recordFile(signature);
  if (!file) return null;
  const { url } = declaredSite();
  const record = readRecord(file) ?? { schema: SCHEMA, site_id: path.basename(path.dirname(file)), site: url, signature, issues: [], texts: {} };
  if (finding) record.finding = finding;
  const full = text ? publicText(text) : null, id = full && textId(full);
  if (id) record.texts[id] ??= { at: new Date().toISOString(), body: full };
  for (const on of [issue, tracked]) if (/^https:/.test(on ?? '') && !record.issues.includes(on)) record.issues.push(on);
  if (tracked) Object.assign(record, { tracked, issue_text: id });
  fs.mkdirSync(path.dirname(file), { recursive: true });
  const partial = `${file}.${process.pid}`;
  fs.writeFileSync(partial, `${JSON.stringify(record, null, 2)}\n`);
  fs.renameSync(partial, file);
  return id;
}

// The text to post for `full`, which is kept. `facts` is what it says for a site
// that is no public demo.
export function publish(signature, full, facts, issue) {
  const id = keep(signature, { text: full, issue });
  return publicId() ? `${facts}\n<!-- import-loop:kept ${publicId()}/${signature} ${id} -->` : full;
}

// Posted text as the loop wrote it. A public demo's step takes text as posted:
// what it writes is public, so it is not shown another site's page.
export function keptText(text) {
  const [, id, signature, kept] = (publicId() && String(text ?? '').match(MARKER)) || [];
  return (id && readRecord(fileOf(declaredSite().runs, id, signature))?.texts[kept]?.body) ?? text;
}
export const keptComments = (comments) => comments.map((comment) => ({ ...comment, body: keptText(comment.body) }));
// Restore the full text only after checking who posted the comment.
export const trustedComments = ({ comments }, allowlist) => keptComments(comments.filter((comment) => trustedComment(comment, allowlist)));

// A record goes `days` after its last write, and only once every issue it names
// is closed. An issue that cannot be read counts as open. An open one's record
// counts as used now, so each is asked about once per `days`.
export function expireRecords(runs, days, gh = defaultGh) {
  const root = path.join(runs, RECORDS), cutoff = Date.now() - days * 86400e3;
  const list = (dir) => { try { return fs.readdirSync(dir); } catch { return []; } };
  const open = (url) => { try { return JSON.parse(gh('issue', 'view', url, '--json', 'state')).state.toLowerCase() !== 'closed'; } catch { return true; } };
  return list(root).flatMap((id) => list(path.join(root, id)).filter((name) => name.endsWith('.json')).map((name) => path.join(id, name))).filter((name) => {
    const file = path.join(root, name);
    if (fs.statSync(file).mtimeMs > cutoff) return false;
    let issues;
    try { ({ issues } = readRecord(file)); } catch { return false; }
    if (issues.some(open)) { fs.utimesSync(file, new Date(), new Date()); return false; }
    fs.rmSync(file);
    return true;
  }).map((name) => path.join(RECORDS, name));
}

// --- Facts --------------------------------------------------------------------

// The evidence fields that are numbers the loop computed.
const MEASURED = ['count', 'of', 'probed', 'depth', 'groups', 'leaves', 'total', 'unowned', 'kb', 'limit_kb', 'threshold', 'pages', 'ms', 'wall_ms', 'max_bytes', 'calls', 'source_viewport', 'served_layout_width', 'served_scroll_width'];
const range = (values) => { const low = Math.min(...values), high = Math.max(...values); return low === high ? `${low}` : `${low} to ${high}`; };
function cellFacts(cells) {
  const evidence = cells.map((cell) => cell.evidence ?? {});
  const fields = [...MEASURED.map((name) => [name, evidence.map((e) => e[name])]), ['failures', evidence.map((e) => e.failures?.length)],
    ['measured', evidence.map((e) => e.measure?.value)], ['limit', evidence.map((e) => e.measure?.limit)]];
  return fields.map(([name, values]) => [name, values.filter(Number.isFinite)]).filter(([, values]) => values.length)
    .map(([name, values]) => `${name.replaceAll('_', ' ')} ${range(values)}`).join(', ') || '-';
}

// A finding as widths, cell counts and measured numbers: no route, subject,
// selector, asset or page text.
export function findingFacts({ stage, check, measured, occurrences = [] }) {
  const widths = Map.groupBy(occurrences, (cell) => cell.width ?? '-');
  return [
    `${stage}/${check} ${measured === false ? 'could not measure' : 'found'} ${occurrences.length} cell(s) on ${publicId()}:`,
    '',
    '| width | cells | measured |', '| --- | --- | --- |',
    ...[...widths].map(([width, cells]) => `| ${width} | ${cells.length} | ${cellFacts(cells)} |`),
    '',
    'This site is not a public demo. Its routes, page content and quoted evidence stay in the import loop\'s runs directory, under this site id and signature, while this issue is open. The loop\'s Cooks get them as an input.',
  ];
}

const loopRepo = (name) => Object.hasOwn(REPOS, name);
// A Cook's decision as the loop reads it, or null: the decision and its target,
// when the target is one the loop knows.
export function publicDecision(text) {
  const line = String(text).split('\n').find((candidate) => /Decision:/i.test(candidate));
  if (!line) return null;
  const { repo, issue, path: lane } = rerouteOf(line) ?? {};
  const [, owner, name, , number] = issue ? new URL(issue).pathname.split('/') : [];
  const target = lane ? `${TOOLS_LANE.repo}/${TOOLS_LANE.path}` : !loopRepo(repo) ? null
    : !issue ? repo : REPOS[repo].github.toLowerCase() === `${owner}/${name}`.toLowerCase() ? `${owner}/${name}#${number}` : null;
  if (checkWrong(line)) return 'Decision: check-wrong';
  if (checkRight(line)) return `Decision: check-right${target ? ` reroute ${target}` : ''}`;
  if (repo || lane) return target && `Decision: reroute ${target}`;
  const plain = line.match(/Decision:\W*(narrow|approach|accept)\b/i)?.[1];
  return plain ? `Decision: ${plain.toLowerCase()}` : null;
}
// A design round's reason. It can quote the target an earlier Cook gave.
export const reasonFacts = (reason) => reason.replace(/(?<=rerouted it to )\S+(?=,)/, (target) => (loopRepo(target) || target === TOOLS_LANE.path ? target : 'an unknown repository'));
