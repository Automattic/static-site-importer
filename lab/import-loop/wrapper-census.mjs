import { parse } from '@wordpress/block-serialization-default-parser';
import { isCookNote, cookKey, findingSignature } from './lib.mjs';
import { hostPathsAsText } from './prompt-comments.mjs';
import { parseFragment } from 'parse5';
import { WIDTHS } from './visual.mjs';
import { FINDINGS_SCHEMA, LEGACY_WRAPPER_SUBJECT, WRAPPER_CHECK } from './wrapper-check.mjs';
import { wrapperTrial } from './wrapper-redundancy.mjs';
import { settleAnimations } from '../../lib/settle-animations.mjs';

export const STRUCTURAL_CHECKS = new Set(['block_nesting_deep', 'editor_list_view', WRAPPER_CHECK]);
const TOP_PAIRS = 3;

// A builder hash in a class name segment: letters and digits mixed
// (`1xyyz`, `mmc8rqo5`), digits alone (`_25`), or a short random mixed-case
// run (`ooGRUo`, `fwXYgt`). A camelCase word (`internalContainerRoot`) is not.
const hashSegment = (segment) => /^\d+$/.test(segment) || (/\d/.test(segment) && /[a-z]/i.test(segment)) || (segment.length <= 8 && /[a-z][A-Z]{2,}|[A-Z]{2,}[a-z]+$/.test(segment) && !/^[A-Z]+$/.test(segment));
// A class's family. A CSS-module tail (`<hash>_<n>`) goes whole, so
// `_root_1xyyz_1` is `_root_*` and `_image3_jjeep_5` is `_image3_*`; any other
// hash segment after the class's first word becomes `*` (`comp-mmc8rqo5` is
// `comp-*`). A class that is only a hash is dropped.
function classFamily(name) {
  const parts = name.split(/([_-])/);
  const words = parts.map((part, index) => (index % 2 === 0 && part ? index : -1)).filter((index) => index >= 0);
  if (words.length === 1) return hashSegment(parts[words[0]]) ? null : name;
  if (words.length >= 3 && /^\d+$/.test(parts[words.at(-1)])) parts.splice(words.at(-2), Infinity, '*');
  const family = parts.map((part, index) => (index % 2 === 0 && part && index !== words[0] && hashSegment(part) ? '*' : part)).join('').replace(/\*(?:[_-]\*)+/g, '*');
  return /^[*_-]*$/.test(family) ? null : family;
}
const classFamilies = (className) => [...new Set(String(className || '').split(/\s+/).filter(Boolean).map(classFamily).filter(Boolean))].sort();

// Which attributes a block carries, not their values: `style` and `layout`
// name their parts. className is the families; metadata is the List View
// label, not structure.
const attributeKinds = (attrs = {}) => Object.keys(attrs).filter((key) => key !== 'className' && key !== 'metadata').flatMap((key) => (
  attrs[key] && typeof attrs[key] === 'object' && !Array.isArray(attrs[key]) && ['style', 'layout'].includes(key) ? Object.keys(attrs[key]).map((part) => `${key}.${part}`) : [key]
)).sort();
const blockKey = (block) => `${block.name.replace(/^core\//, '')}{${classFamilies(block.className).join(' ')}}[${attributeKinds(block.attrs).join(',')}]`;
const pairKey = (group, child) => `${blockKey(group)} > ${blockKey(child)}`;

// Use the saved post's block grammar for the denominator and pair keys. Match
// each group's saved tag, id and classes to the public DOM, where
// WordPress may append layout classes. A group need not have a sole child to
// be redundant; those without one use just the group half of the key.
function savedGroups(content) {
  const groups = [];
  const block = ({ blockName, attrs = {} }) => ({ name: blockName ?? 'core/freeform', className: attrs.className, attrs });
  const walk = (list) => list.forEach((entry) => {
    const children = entry.innerBlocks || [];
    if (entry.blockName === 'core/group') {
      const outer = parseFragment(entry.innerHTML).childNodes.find((node) => node.tagName);
      const attrs = Object.fromEntries((outer?.attrs || []).map(({ name, value }) => [name, value]));
      const classes = [...new Set((attrs.class || '').split(/\s+/).filter((cls) => cls && cls !== 'wp-block-group'))].sort();
      const group = block(entry);
      groups.push({
        match: outer ? { tag: outer.tagName, id: attrs.id ?? null, classes } : null,
        pair: children.length === 1 ? pairKey(group, block(children[0])) : blockKey(group),
        example: `core/group${classes.length ? ` .${classes.join('.')}` : ''}`,
      });
    }
    walk(children);
  });
  walk(parse(content));
  return groups;
}

const PAGE_BUDGET_MS = 45_000;

// One tab per reference width (the caller may lend its disposable frontend
// tab). A trial needs at least one acceptance and no veto across the widths.
export async function measureWrappers(browser, url, content, widths = WIDTHS, openPage) {
  let context;
  let timeout;
  const budget = new Promise((_, reject) => {
    timeout = setTimeout(() => reject(new Error('per-page time budget exceeded')), PAGE_BUDGET_MS);
  });
  const measure = async () => {
    const groups = savedGroups(content);
    if (!groups.length) return { groups: 0, redundant_groups: 0, unrendered_groups: 0, unmatched_groups: 0, redundant: [], pairs: [] };
    const saved = groups.map(({ match }) => match);
    const states = await Promise.all(widths.map(async (width) => {
      // The canvas probe is done with its frontend tab; its caller closes it.
      let page;
      if (openPage?.viewportSize()?.width === width) {
        page = openPage;
        await page.emulateMedia({ reducedMotion: 'reduce' });
      } else {
        const session = await (context ??= browser.newContext({ reducedMotion: 'reduce' }));
        page = await session.newPage();
        await page.setViewportSize({ width, height: 900 });
        const response = await page.goto(url, { waitUntil: 'load', timeout: PAGE_BUDGET_MS });
        if (response && !response.ok()) throw new Error(`frontend returned HTTP ${response.status()}`);
      }
      const animated = await page.evaluateHandle(settleAnimations, { freeze: true });
      try { return { page, state: await page.evaluateHandle(wrapperTrial, { saved, animated }) }; }
      finally { await animated.dispose(); }
    }));
    const pairs = new Map();
    const redundant = [];
    let unrendered_groups = 0, unmatched_groups = 0, aligned = false, keep = false;
    for (const [index, { pair, example }] of groups.entries()) {
      const trials = await Promise.all(states.map(({ page, state }) => page.evaluate(wrapperTrial, { state, index, keep })));
      aligned ||= trials.some((trial) => trial !== 'unmatched');
      keep = trials.includes('redundant') && trials.every((trial) => trial === 'redundant' || trial === 'hidden-by-ancestor');
      // Count a missing counterpart at any width separately from CSS hiding.
      if (trials.includes('unmatched')) unmatched_groups++;
      else if (trials.every((trial) => trial === 'unrendered' || trial === 'hidden-by-ancestor')) unrendered_groups++;
      const entry = pairs.get(pair) || { pair, count: 0, redundant: 0 };
      entry.count++;
      if (keep) {
        redundant.push(index);
        entry.redundant++;
        entry.example ??= example;
      }
      pairs.set(pair, entry);
    }
    if (!aligned) return { error: 'no saved groups aligned with the frontend' };
    // Ordinals identify the redundant core/group blocks in saved post order.
    return { groups: groups.length, redundant_groups: redundant.length, unrendered_groups, unmatched_groups, redundant, pairs: [...pairs.values()].filter((entry) => entry.redundant) };
  };
  try {
    return await Promise.race([budget, measure()]);
  } catch (error) {
    return { error: String(error.message || error).split('\n')[0] };
  } finally {
    clearTimeout(timeout);
    // Closing the context discards the temporary styles without ever saving
    // anything. Don't wait on an unresponsive renderer past the page budget.
    void context?.then((session) => session.close()).catch(() => {});
  }
}

export function worstCell(finding) {
  const over = (o) => { const m = o.evidence?.measure; return m ? m.value - m.limit : 0; };
  return (finding.occurrences || []).filter((o) => o.route).toSorted((a, b) => over(b) - over(a))[0];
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
    const retired = after?.findings_schema === FINDINGS_SCHEMA && cook.signature === findingSignature('editability', WRAPPER_CHECK, 'blocks-engine', LEGACY_WRAPPER_SUBJECT);
    const effect = !after ? 'not measured yet' : retired ? 'wrapper check changed' : !(cook.signature in (after.blockers || {})) ? 'blocker gone next pass'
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
export function targetPrompt(route, sample, attempts, wrap) {
  const where = route ? ` for ${route}` : '';
  if (!sample || sample.error) return { pair: null, lines: [
    'Wrapper redundancy was unmeasured; no proven target is available.',
    wrap(`${route || 'No measured route'}: ${sample?.error || 'no browser result recorded'}`),
    '',
  ] };
  const counts = `${sample.redundant_groups} of ${sample.groups} groups redundant, ${sample.unrendered_groups} unrendered at all reference widths, ${sample.unmatched_groups ?? 0} unmatched`;
  if (!sample.redundant_groups) return { pair: null, lines: [
    `No provably redundant groups on the worst page (${counts}).`,
    ...(route ? [wrap(route)] : []),
    '',
  ] };
  const failed = new Set(attempts.filter((a) => a.failed && a.target).map((a) => a.target));
  const top = sample.pairs.toSorted((a, b) => Number(failed.has(a.pair)) - Number(failed.has(b.pair)) || b.redundant - a.redundant).slice(0, TOP_PAIRS);
  return { pair: top[0].pair, lines: [
    `Proven wrapper redundancy on the worst page: ${counts}. Targets are keyed by class families (builder hashes as \`*\`) and attribute kinds. Start with the first target and make the engine prove it safe to fold. Only the measured examples are proven; other wrappers with the same key may do work.`,
    wrap([`Targets${where}:`, ...top.map((p, n) => `${n + 1}. ${p.redundant} of ${p.count} redundant${failed.has(p.pair) ? ' [an earlier attempt failed on it]' : ''}: ${p.pair} (e.g. ${p.example})`.slice(0, 1200))].join('\n')),
    '',
  ] };
}
