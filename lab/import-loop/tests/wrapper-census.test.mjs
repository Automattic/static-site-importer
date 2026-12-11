// A structural editability Cook's target (issue #3794): the census of
// single-child wrapper pairs in a page's imported post content, parsed with
// the editor's block grammar, ranked by count and deepest-chain occurrences,
// with every pair an earlier Cook targeted and failed on (read from the
// scoreboard lines score.mjs writes) moved to the bottom.
import test from 'node:test';
import assert from 'node:assert/strict';
import { attemptLines, earlierAttempts, rankTargets, wrapperCensus, parsedBlocks, targetPrompt } from '../wrapper-census.mjs';

const group = (className, inner, attrs = {}) => `<!-- wp:group ${JSON.stringify({ className, ...attrs })} --><div class="wp-block-group ${className}">${inner}</div><!-- /wp:group -->`;
const paragraph = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
// Builder hashes differ per copy; their families do not.
const root = (n, inner) => group(`_root_a${n}x9_1 builder-root`, group(`_internalContainerRoot_b${n}y7_1`, inner, { anchor: `comp-${n}k3` }));
const layer = (n, inner) => group(`_backgroundLayer_c${n}z5_25`, group(`_background_d${n}w4_1`, inner));
const ROOT = 'group{_root_* builder-root}[] > group{_internalContainerRoot_*}[anchor]';
const LAYER = 'group{_backgroundLayer_*}[] > group{_background_*}[]';
const INNER = 'group{_background_*}[] > paragraph{}[]';
// Three root pairs side by side; two layer pairs, one nested in a root pair
// on the deepest chain.
const CONTENT = [
  root(1, paragraph('a')),
  root(2, paragraph('b')),
  root(3, layer(3, paragraph('c'))),
  layer(4, paragraph('d')),
  '\n\n',
].join('\n');

const ISSUE = 'https://github.com/Automattic/blocks-engine/issues/6107';
const scoreLine = (iteration, cooks, measure) => ({ at: `2026-12-0${iteration}T00:00:00Z`, iteration, blockers: { sig: 1 }, measures: { sig: { value: measure, limit: 1.1 } }, cooks });

const cases = [
  {
    name: 'no history: ranked by count, then by deepest-chain occurrences',
    history: [],
    order: [ROOT, LAYER, INNER, 'group{_internalContainerRoot_*}[anchor] > paragraph{}[]', 'group{_internalContainerRoot_*}[anchor] > group{_backgroundLayer_*}[]'],
    target: ROOT,
    lines: ['- 2026-12-01 cook-note: Not fixed: the root wrapper carries a min-height.'],
  },
  {
    name: 'a Cook that targeted the top pair and gave up ranks it last',
    history: [[
      scoreLine(1, [{ issue: ISSUE, signature: 'sig', run: 'wf-a-cook-i1-n0-a1', target: ROOT, terminal: 'no_change', failure: 'gave_up', cause: 'no safe fold' }], 1.78),
      scoreLine(2, [], 1.78),
    ]],
    order: [LAYER, INNER, 'group{_internalContainerRoot_*}[anchor] > paragraph{}[]', 'group{_internalContainerRoot_*}[anchor] > group{_backgroundLayer_*}[]', ROOT],
    target: LAYER,
    lines: [`- 2026-12-01 pass 1: targeted \`${ROOT}\`; gave_up: no safe fold; measure 1.78 -> 1.78 (limit 1.1); failed. Note: Not fixed: the root wrapper carries a min-height.`],
  },
  {
    name: 'a published Cook whose blocker moved keeps its pair ranked',
    history: [[
      scoreLine(1, [{ issue: ISSUE, signature: 'sig', run: 'wf-b-cook-i1-n0-a1', target: ROOT, terminal: 'published', pr: 'https://github.com/Automattic/blocks-engine/pull/1' }], 1.78),
      scoreLine(2, [], 1.5),
    ]],
    order: [ROOT, LAYER, INNER, 'group{_internalContainerRoot_*}[anchor] > paragraph{}[]', 'group{_internalContainerRoot_*}[anchor] > group{_backgroundLayer_*}[]'],
    target: ROOT,
    lines: [`- 2026-12-01 pass 1: targeted \`${ROOT}\`; published https://github.com/Automattic/blocks-engine/pull/1; measure 1.78 -> 1.5 (limit 1.1)`, '- 2026-12-01 cook-note: Not fixed: the root wrapper carries a min-height.'],
  },
];

for (const { name, history, order, target, lines } of cases) {
  test(`wrapper census: ${name}`, () => {
    const census = { route: '/', ...wrapperCensus(parsedBlocks(CONTENT)) };
    assert.equal(census.single_child_groups, 10);
    assert.equal(census.deepest_chain, 4);
    assert.deepEqual(census.pairs.slice(0, 2).map(({ pair, count, on_chain }) => [pair, count, on_chain]), [[ROOT, 3, 1], [LAYER, 2, 1]]);
    assert.match(census.pairs[0].example.group, /^core\/group \._root_a1x9_1\.builder-root$/);

    const attempts = earlierAttempts(history, ISSUE);
    const ranked = rankTargets(census, attempts);
    assert.deepEqual(ranked.map((p) => p.pair), order);
    assert.equal(ranked[0].pair, target);

    // Earlier Cooks and loop records collapse to one line each; a Cook's own
    // note folds into its attempt line; a person's guidance stays whole.
    const comments = [
      { author: { login: 'loop' }, createdAt: '2026-12-01T01:00:00Z', body: '<!-- import-loop:cook-note wf-a-cook-i1-n0-a1 -->\nNot fixed: the root wrapper carries a min-height.\n\nLong investigation…' },
      { author: { login: 'loop' }, createdAt: '2026-12-01T02:00:00Z', body: '<!-- import-loop:design -->\nDesign round 1 of 2: 2 failed Cooks.\n\nAI disclosure: filed by the loop.' },
      { author: { login: 'person' }, createdAt: '2026-12-01T03:00:00Z', body: 'Fold the root pair first.' },
    ];
    assert.deepEqual(attemptLines(attempts, comments), [
      ...lines,
      '- 2026-12-01 design: Design round 1 of 2: 2 failed Cooks.',
      'person:\nFold the root pair first.',
    ]);

    const prompt = targetPrompt(census, ranked, (text) => `<data>${text}</data>`).join('\n');
    assert.match(prompt, new RegExp(`1\\. \\d+x \\(\\d on the deepest chain\\)${ranked[0].failed_before ? ' \\[an earlier attempt failed on it\\]' : ''} ${target.replace(/[[\]{}*>.]/g, '\\$&')}`));
  });
}
