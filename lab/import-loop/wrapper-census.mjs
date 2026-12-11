// The target a structural editability Cook gets (issue #3794). Cooks on
// block_nesting_deep, editor_list_view and block_wrapper_heavy used to get the
// finding and every comment on its issue, and spent their time searching for a
// wrapper to fold. What identifies one is a census of the imported blocks:
// every core/group that wraps a single child, keyed with that child by their
// class families (builder hashes stripped, so one source component's copies
// group) and the attribute kinds each carries. Ranked by how often a pair
// repeats and how many times it sits on the deepest group chain, the top pairs
// are the wrappers a fold would remove most of. Site-agnostic: any builder's
// repeated wrapper pairs rank the same way.
//
// The census parses the pass's imported post content with the block grammar
// the editor parses it with (@wordpress/blocks parses through this parser), so
// its groups are the ones editor.mjs's walk records for the editor checks.
import { parse } from '@wordpress/block-serialization-default-parser';
import { isCookNote, cookKey } from './lib.mjs';
import { hostPathsAsText } from './prompt-comments.mjs';
import { wordpressRunner } from './wordpress.mjs';

export const STRUCTURAL_CHECKS = new Set(['block_nesting_deep', 'editor_list_view', 'block_wrapper_heavy']);
// Pairs the prompt names, and the attempts it lists.
export const TOP_PAIRS = 3;

// Parsed block markup as editor.mjs's flat list: document order, depth from 1,
// a `parent` index, className and attributes. Whitespace between blocks is not
// a block; other freeform HTML is core/freeform, as the editor reads it.
export function parsedBlocks(content) {
  const all = [];
  const walk = (list, depth, parent) => list.forEach((block) => {
    const name = block.blockName ?? (String(block.innerHTML || '').trim() ? 'core/freeform' : null);
    if (!name) return;
    const attrs = block.attrs || {};
    const at = all.push({ name, depth, parent, ...(attrs.className ? { className: attrs.className } : {}), ...(attrs.anchor ? { anchor: attrs.anchor } : {}), attrs }) - 1;
    walk(block.innerBlocks || [], depth + 1, at);
  });
  walk(parse(String(content || '')), 1, -1);
  return all;
}

// A builder hash in a class name segment: letters and digits mixed
// (`1xyyz`, `mmc8rqo5`), digits alone (`_25`), or a short random mixed-case
// run (`ooGRUo`, `fwXYgt`). A camelCase word (`internalContainerRoot`) is not.
const hashSegment = (segment) => /^\d+$/.test(segment) || (/\d/.test(segment) && /[a-z]/i.test(segment)) || (segment.length <= 8 && /[a-z][A-Z]{2,}|[A-Z]{2,}[a-z]+$/.test(segment) && !/^[A-Z]+$/.test(segment));
// A class's family. A CSS-module tail (`<hash>_<n>`) goes whole, so
// `_root_1xyyz_1` is `_root_*` and `_image3_jjeep_5` is `_image3_*`; any other
// hash segment after the class's first word becomes `*` (`comp-mmc8rqo5` is
// `comp-*`). A class that is only a hash is dropped.
export function classFamily(name) {
  const parts = name.split(/([_-])/);
  const words = parts.map((part, index) => (index % 2 === 0 && part ? index : -1)).filter((index) => index >= 0);
  if (words.length === 1) return hashSegment(parts[words[0]]) ? null : name;
  if (words.length >= 3 && /^\d+$/.test(parts[words.at(-1)])) parts.splice(words.at(-2), Infinity, '*');
  const family = parts.map((part, index) => (index % 2 === 0 && part && index !== words[0] && hashSegment(part) ? '*' : part)).join('').replace(/\*(?:[_-]\*)+/g, '*');
  return /^[*_-]*$/.test(family) ? null : family;
}
export const classFamilies = (className) => [...new Set(String(className || '').split(/\s+/).filter(Boolean).map(classFamily).filter(Boolean))].sort();

// Which attributes a block carries, not their values: `style` and `layout`
// name their parts. className is the families; metadata is the List View
// label, not structure.
const attributeKinds = (attrs = {}) => Object.keys(attrs).filter((key) => key !== 'className' && key !== 'metadata').flatMap((key) => (
  attrs[key] && typeof attrs[key] === 'object' && !Array.isArray(attrs[key]) && ['style', 'layout'].includes(key) ? Object.keys(attrs[key]).map((part) => `${key}.${part}`) : [key]
)).sort();
const blockKey = (block) => `${block.name.replace(/^core\//, '')}{${classFamilies(block.className).join(' ')}}[${attributeKinds(block.attrs).join(',')}]`;
export const pairKey = (group, child) => `${blockKey(group)} > ${blockKey(child)}`;

// The block indexes on the deepest group chain: the root-to-leaf path with
// the most core/group blocks (list-view.mjs's depth), to its deepest block.
function deepestChain(blocks) {
  const levels = [];
  let at = 0;
  for (let i = 0; i < blocks.length; i++) {
    levels[i] = (blocks[i].parent >= 0 ? levels[blocks[i].parent] : 0) + (blocks[i].name === 'core/group' ? 1 : 0);
    if (levels[i] > levels[at] || (levels[i] === levels[at] && blocks[i].depth > blocks[at].depth)) at = i;
  }
  const chain = new Set();
  for (let i = blocks.length ? at : -1; i >= 0; i = blocks[i].parent) chain.add(i);
  return { chain, depth: blocks.length ? levels[at] : 0 };
}

const describe = (block) => `${block.name}${block.anchor ? `#${block.anchor}` : ''}${block.className ? ` .${block.className.split(/\s+/).join('.')}` : ''}`;

// The single-child group census of one page's blocks: how many groups wrap a
// single child, the deepest group chain, and every pair ranked by count, then
// by occurrences on the deepest chain. Each pair keeps its first occurrence as
// an example.
export function wrapperCensus(blocks) {
  const children = blocks.map(() => []);
  blocks.forEach((block, index) => { if (block.parent >= 0) children[block.parent].push(index); });
  const { chain, depth } = deepestChain(blocks);
  const pairs = new Map();
  let single = 0;
  blocks.forEach((block, index) => {
    if (block.name !== 'core/group' || children[index].length !== 1) return;
    single++;
    const child = blocks[children[index][0]];
    const pair = pairKey(block, child);
    const entry = pairs.get(pair) || { pair, count: 0, on_chain: 0, example: { depth: block.depth, group: describe(block), child: describe(child) } };
    entry.count++;
    if (chain.has(index)) entry.on_chain++;
    pairs.set(pair, entry);
  });
  const ranked = [...pairs.values()].sort((a, b) => b.count - a.count || b.on_chain - a.on_chain || (a.pair < b.pair ? -1 : a.pair > b.pair ? 1 : 0));
  return { blocks: blocks.length, groups: blocks.filter((b) => b.name === 'core/group').length, single_child_groups: single, deepest_chain: depth, pairs: ranked };
}

// The census ranking with every pair an earlier attempt targeted and failed on
// moved to the bottom, in its own order: a repeat of a failed target is the
// last thing to try. `attempts`: [{ target, failed }].
export function rankTargets(census, attempts = []) {
  const failed = new Set(attempts.filter((a) => a.failed && a.target).map((a) => a.target));
  const pairs = census?.pairs || [];
  return [...pairs.filter((p) => !failed.has(p.pair)), ...pairs.filter((p) => failed.has(p.pair)).map((p) => ({ ...p, failed_before: true }))];
}

// The census of the page the finding's worst cell names, read from the
// imported site through WP-CLI. Null when the site, its page or WP-CLI is
// unavailable: the prompt then goes without a target.
export function worstRoute(finding) {
  const over = (o) => { const m = o.evidence?.measure; return m ? m.value - m.limit : 0; };
  return (finding.occurrences || []).filter((o) => o.route).toSorted((a, b) => over(b) - over(a))[0]?.route ?? null;
}
export function routeCensus({ site, wpCli, route, run = wordpressRunner }) {
  if (!site || !wpCli || !route) return null;
  const wp = run(site, wpCli);
  const key = (r) => r.replace(/\/$/, '') || '/';
  const page = JSON.parse(wp('post', 'list', '--post_type=page', '--post_status=publish', '--fields=ID,url', '--format=json'))
    .find(({ url }) => key(new URL(url).pathname) === key(route));
  if (!page) return null;
  return { route, ...wrapperCensus(parsedBlocks(wp('post', 'get', String(page.ID), '--field=post_content'))) };
}

const clip = (text, max) => (text.length > max ? `${text.slice(0, max - 1)}…` : text);

// A loop record (a Cook note, a rework, design or cap notice, a reopening) as
// its kind and gist; null for guidance a person wrote.
const LOOP_KIND = /^<!-- import-loop:([\w-]+)/;
export function loopRecord(body = '') {
  const text = String(body);
  const kind = isCookNote(text) ? 'cook-note' : text.match(LOOP_KIND)?.[1] ?? (/^The import loop still finds /.test(text) ? 'still-found' : null);
  if (!kind) return null;
  const lines = text.split('\n').map((l) => l.trim()).filter((l) => l && !/^<!--.*-->$/.test(l) && !/^#/.test(l) && !/^Attempt `/.test(l) && !/^<sub>/.test(l) && !/^AI disclosure:/.test(l));
  const pick = lines.find((l) => /Decision:/.test(l)) || lines.find((l) => /^\*\*Summary:\*\*/.test(l)) || lines[0] || '';
  return { kind, gist: clip(pick.replace(/\*\*/g, '').replace(/^Summary:\s*/, '').split(/(?<=[.!?])\s/)[0], 160) };
}

// Earlier Cooks on the issue from the scoreboards (score.mjs), one per Cook:
// the pair it targeted, how it ended and what the next pass measured for its
// blocker. `chains`: each chain's scoreboard lines in pass order, as
// triage-history.mjs `scoreboards` returns them (`{ file, lines }`, the file
// naming the chain) or as bare line lists; `unimproved`: PR URLs or refs of
// merged Cooks the next pass did not move (unimprovedMerges).
const prRef = (url) => String(url).replace(/^https:\/\/github\.com\/([^/]+\/[^/]+)\/pull\/(\d+)$/, '$1#$2');
export function earlierAttempts(chains, issue, unimproved = []) {
  const stale = new Set(unimproved.map(prRef));
  return chains.map((chain) => (Array.isArray(chain) ? { lines: chain } : chain)).flatMap(({ file, lines }) => lines.flatMap((line, index) => (line.cooks || []).filter((cook) => cook.issue === issue).map((cook) => {
    const after = lines.slice(index + 1).find((l) => l.blockers);
    const before = line.measures?.[cook.signature], later = after?.measures?.[cook.signature];
    const effect = !after ? 'not measured yet' : !(cook.signature in (after.blockers || {})) ? 'blocker gone next pass'
      : before && later ? `measure ${+before.value.toFixed(4)} -> ${+later.value.toFixed(4)} (limit ${later.limit})` : 'blocker still found next pass';
    const failed = Boolean(cook.failure) || ['no_change', 'agent_declined'].includes(cook.terminal) || (cook.pr && stale.has(prRef(cook.pr)));
    return { at: line.at, chain: file ? file.split('/').pop().replace(/-scoreboard\.jsonl$/, '') : null, iteration: line.iteration, run: cook.run ?? null, signature: cook.signature, target: cook.target ?? null, outcome: cook.pr ? `published ${cook.pr}` : cook.failure ? `${cook.failure}${cook.cause ? `: ${clip(cook.cause, 120)}` : ''}` : cook.terminal ?? cook.outcome ?? 'unknown', effect, failed };
  }))).sort((a, b) => String(a.at).localeCompare(String(b.at)));
}

// The structural Cook prompt's comment section: each earlier Cook and each
// loop record as one line, a Cook's own note folded into its attempt line;
// guidance a person wrote stays whole.
export function attemptLines(attempts, comments = []) {
  const notes = new Map(comments.filter((c) => isCookNote(c.body)).map((c) => [cookKey(c.body), c]));
  const folded = new Set();
  const lines = attempts.map((a) => {
    const note = a.run && notes.get(a.run);
    if (note) folded.add(note);
    const gist = note ? loopRecord(note.body).gist : '';
    return `- ${String(a.at).slice(0, 10)} ${a.chain ? `${a.chain} ` : ''}pass ${a.iteration}: targeted ${a.target ? `\`${a.target}\`` : 'no pair'}; ${a.outcome}; ${a.effect}${a.failed ? '; failed' : ''}${gist ? `. Note: ${gist}` : ''}`;
  });
  const rest = comments.filter((c) => !folded.has(c)).map((c) => {
    const record = loopRecord(c.body);
    return record ? `- ${String(c.createdAt ?? '').slice(0, 10)} ${record.kind}: ${record.gist}` : `${c.author?.login ?? 'Deleted account'}:\n${c.body}`;
  });
  return [...lines, ...rest].map(hostPathsAsText);
}

// The target section of a structural Cook's prompt. `wrap` marks site-derived
// text as untrusted data (lib.mjs untrustedData).
export function targetPrompt(census, ranked, wrap) {
  if (!census || !ranked.length) return [];
  const top = ranked.slice(0, TOP_PAIRS);
  return [
    `Target: the most repeated single-child wrapper pairs on ${census.route}. In the imported post content (parsed with the block grammar the editor checks use), ${census.single_child_groups} of ${census.groups} groups wrap a single child and the deepest group chain is ${census.deepest_chain}. Each pair is a group and its sole child, keyed by class families (builder hashes as \`*\`) and attribute kinds, with its count, its occurrences on the deepest chain and one example. Fold the first pair: find why the engine keeps that wrapper and make it prove the wrapper safe to drop or merge rather than keep it. A pair an earlier attempt failed on ranks last.`,
    wrap(top.map((p, n) => `${n + 1}. ${p.count}x (${p.on_chain} on the deepest chain)${p.failed_before ? ' [an earlier attempt failed on it]' : ''} ${p.pair}\n   e.g. depth ${p.example.depth}: ${p.example.group} > ${p.example.child}`.slice(0, 1200)).join('\n')),
    '',
  ];
}
