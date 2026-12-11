// editor_list_view fails a route whose blocks are mostly core/group nested
// deeper than 8, but its evidence used to be one fixed string, so an agent
// fixing the finding had no counts, path, or target (issue #2956). This
// derives the structured evidence: the group count, the total block count, the
// max depth, and the deepest root-to-leaf chain as block name plus
// className/anchor at each level. Those classNames and anchors are the source
// layout's own hooks, so the chain names the DOM chain to inspect in the
// capture. `blocks` is the flat list editor.mjs's walk records: document
// order, depth starting at 1, and a `parent` index into the same array.
//
// The check fails only when both hold: depth past LIST_VIEW.depth and a group
// share past LIST_VIEW.group_share. Its `measure` ({ value, limit: 0 }, as the
// theme scorecard's) is the sum of both dimensions' normalized excess:
// (depth - 8) / 8 + (share - 0.5) / 0.5. A sum, not the smaller one, so a fix
// that folds wrappers off the deepest chain or wrappers elsewhere both lower
// the excess `progress.mjs` scores, before the route stops failing (#3689).
export const LIST_VIEW = { depth: 8, group_share: 0.5 };
const round = (n) => Math.round(n * 10000) / 10000;
// `depth` is group nesting: the most core/group blocks on one root-to-leaf
// path. The deepest block's depth counted the leaf a wrapper stack ends in
// (nine groups around an image read 10) and any non-group nesting as group
// levels (#3700); that plain depth stays as `block_depth`. The chain runs to
// the deepest block on the path with the most groups.
export function listViewEvidence(blocks) {
  const levels = [];
  let at = 0;
  for (let i = 0; i < blocks.length; i++) {
    const parent = blocks[i].parent;
    levels[i] = (parent >= 0 && parent < i ? levels[parent] : 0) + (blocks[i].name === 'core/group' ? 1 : 0);
    if (levels[i] > levels[at] || (levels[i] === levels[at] && blocks[i].depth > blocks[at].depth)) at = i;
  }
  const chain = [];
  for (let i = at; i >= 0; i = blocks[i].parent) {
    const { name, className, anchor } = blocks[i];
    chain.unshift({ name, ...(className ? { className } : {}), ...(anchor ? { anchor } : {}) });
  }
  const groups = blocks.filter((b) => b.name === 'core/group').length, depth = levels[at], block_depth = blocks[at].depth, group_share = round(groups / blocks.length);
  const value = round(Math.max(0, (depth - LIST_VIEW.depth) / LIST_VIEW.depth) + Math.max(0, (group_share - LIST_VIEW.group_share) / LIST_VIEW.group_share));
  return { groups, blocks: blocks.length, depth, block_depth, group_share, threshold: LIST_VIEW, chain, measure: { value, limit: 0 } };
}

// The failing route's evidence, or null when List View is not dominated by
// deeply nested groups. The message carries the measured depth and share.
export function listViewFailure(blocks) {
  if (!blocks.length) return null;
  const evidence = listViewEvidence(blocks);
  if (!(evidence.groups > blocks.length * LIST_VIEW.group_share && evidence.depth > LIST_VIEW.depth)) return null;
  return { message: `List View dominated by deeply nested groups: depth ${evidence.depth} (limit ${LIST_VIEW.depth}), group share ${evidence.group_share} (limit ${LIST_VIEW.group_share})`, evidence };
}
