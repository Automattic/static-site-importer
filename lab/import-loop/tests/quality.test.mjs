import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { chromium } from 'playwright';
import { wrapperWeight, repeatedStructures, styleTokens, themeCss } from '../quality.mjs';
import { attemptLines, earlierAttempts, measureWrappers, targetPrompt } from '../wrapper-census.mjs';

// The flat list editor.mjs's walk records: document order, depth from 1, and a
// `parent` index. Three product cards, each a group wrapping a group around an
// image, a heading and a paragraph: nine content blocks inside seven groups.
const card = (at) => [
  { name: 'core/group', depth: 2, parent: 0 },
  { name: 'core/group', depth: 3, parent: at },
  { name: 'core/image', depth: 4, parent: at + 1 },
  { name: 'core/heading', depth: 4, parent: at + 1 },
  { name: 'core/paragraph', depth: 4, parent: at + 1 },
];
const products = [{ name: 'core/group', depth: 1, parent: -1 }, ...card(1), ...card(6), ...card(11)];

test('wrapper weight, repeated structures and literal styles are measured from real shapes', () => {
  assert.deepEqual(wrapperWeight(products), { groups: 7, leaves: 9, single_child_groups: 3, heavy: false });
  // Heavy past 1.1 groups per content block, on a page of 25 or more blocks:
  // eight products, each inside four nested groups, are 33 groups around 24 leaves.
  const wrapped = [{ name: 'core/group', depth: 1, parent: -1 }];
  for (let n = 0; n < 8; n++) {
    let parent = 0;
    for (let level = 2; level <= 5; level++) parent = wrapped.push({ name: 'core/group', depth: level, parent }) - 1;
    for (const name of ['core/image', 'core/heading', 'core/paragraph']) wrapped.push({ name, depth: 6, parent });
  }
  assert.deepEqual(wrapperWeight(wrapped), { groups: 33, leaves: 24, single_child_groups: 24, heavy: true });
  // The card is reported once, as its outermost tree, not again as the inner group.
  assert.deepEqual(repeatedStructures(products), [{ tree: 'group(group(image,heading,paragraph))', count: 3, blocks: 5 }]);
  const markup = [
    '<!-- wp:heading {"textColor":"primary","style":{"typography":{"fontSize":"2.5rem"}}} -->',
    '<!-- wp:group {"style":{"color":{"background":"#e6a756","text":"var:preset|color|base"},"elements":{"link":{"color":{"text":"#e6a756"}}},"spacing":{"padding":"1rem"}}} -->',
    '<!-- wp:paragraph {"style":{"color":{"text":"inherit"}}} /-->',
  ].join('\n');
  // A CSS-wide keyword is neither a preset nor a literal design value.
  assert.deepEqual(styleTokens(markup), { presets: 2, literal: 3, share: 0.6, values: [{ value: '#e6a756', count: 2 }, { value: '2.5rem', count: 1 }] });
});

test('a custom color counts as a preset only when theme.json computes it from a palette color', () => {
  const text = (value) => `<!-- wp:paragraph {"style":{"color":{"text":"${value}"}}} /-->`;
  const markup = ['shade', 'fixed', 'missing'].map((slug) => text(`var(--wp--custom--color--${slug})`)).join('\n');
  const theme = { settings: { custom: { color: { shade: 'rgb(from var(--wp--preset--color--accent) calc(r + 13) g b)', fixed: '#fff' } } } };
  const literals = (...slugs) => slugs.map((slug) => ({ value: `var(--wp--custom--color--${slug})`, count: 1 }));
  assert.deepEqual(styleTokens(markup, theme), { presets: 1, literal: 2, share: 0.67, values: literals('fixed', 'missing') });
  // Without theme.json nothing proves the shade follows the palette.
  assert.deepEqual(styleTokens(markup), { presets: 0, literal: 3, share: 1, values: literals('shade', 'fixed', 'missing') });
});

test('theme CSS counts theme stylesheets and non-core inline styles, not theme.json or core', () => {
  const kb = 1024;
  assert.deepEqual(themeCss([
    { href: 'http://site.test/wp-content/themes/imported/assets/styles.css?ver=1', bytes: 120 * kb },
    { href: 'http://site.test/wp-content/plugins/forms/forms.css', bytes: 50 * kb },
    { href: 'http://site.test/wp-includes/css/dist/block-library/style.min.css', bytes: 90 * kb },
    { id: 'global-styles-inline-css', bytes: 40 * kb },
    { id: 'core-block-supports-inline-css', bytes: 4 * kb },
    { id: 'blocks-engine-dialog-inline-css', bytes: 6 * kb },
  ]), { kb: 126, largest: [{ source: '/wp-content/themes/imported/assets/styles.css', kb: 120 }, { source: '<style id="blocks-engine-dialog-inline-css">', kb: 6 }] });
});

const pair = 'group{sample-*}[] > paragraph{}[]';
const group = (n) => `<!-- wp:group {"className":"sample-a${n}b"} --><div class="wp-block-group sample-a${n}b"><!-- wp:paragraph --><p>Group ${n}</p><!-- /wp:paragraph --></div><!-- /wp:group -->`;

async function launchChromium() {
  const executablePath = process.env.WRAPPER_TEST_CHROMIUM;
  try { return await chromium.launch(executablePath ? { executablePath } : {}); }
  catch (error) {
    if (executablePath || !error.message.includes("Executable doesn't exist")) throw error;
    const system = spawnSync('which', ['chromium'], { encoding: 'utf8' });
    if (system.status !== 0) throw error;
    return chromium.launch({ executablePath: system.stdout.trim() });
  }
}

test('wrapper trials align saved groups through theme chrome and require proof at visible widths', async (t) => {
  const browser = await launchChromium();
  t.after(() => browser.close());
  const content = [1, 2, 3, 4, 5, 6, 7, 8].map(group).join('\n');
  const html = `<!doctype html><style>
    p { margin: 0; }
    header .sample-a1b, .sample-a2b { padding: 10px; }
    .sample-a3b { padding: 10px; }
    @media (min-width: 1000px) { .sample-a3b { padding: 0; } }
    .sample-a4b { background: red; }
    .sample-a8b { display: none; }
    @media (max-width: 500px) { .sample-a5b, .hide-narrow { display: none; } }
  </style><header>${group(1)}</header><main>
    ${[1, 2, 3, 4, 5].map(group).join('\n').replace('wp-block-group sample-a2b', 'wp-block-group sample-a2b is-layout-flow')}
    <section class="hide-narrow">${group(7)}</section>${group(8)}
  </main>`;
  const url = `data:text/html,${encodeURIComponent(html)}`;
  assert.deepEqual(await measureWrappers(browser, url, content), {
    groups: 8, redundant_groups: 2, unrendered_groups: 1, unmatched_groups: 1,
    redundant: [0, 6], pairs: [{ pair, redundant: 2, count: 8, example: 'core/group .sample-a1b' }],
  });
  assert.deepEqual(await measureWrappers(browser, url, group(6)), { error: 'no saved groups aligned with the frontend' });
});

test('the structural prompt names only proven targets and distinguishes zero from unmeasured', () => {
  const issue = 'https://github.com/Automattic/blocks-engine/issues/6107';
  const measurement = { groups: 4, redundant_groups: 1, unrendered_groups: 1, unmatched_groups: 1, pairs: [{ pair, redundant: 1, count: 4, example: 'core/group .sample-a1b' }] };
  const attempts = earlierAttempts([[
    { at: '2026-12-01', iteration: 1, cooks: [{ issue, signature: 'sig', target: pair, terminal: 'no_change' }] },
    { iteration: 2, blockers: { sig: 1 } },
  ]], issue);
  assert.ok(attemptLines(attempts)[0].includes(`targeted \`${pair}\`; no_change; blocker still found next pass; failed`));
  const prompt = (sample) => targetPrompt('/', sample, attempts, (text) => `<data>${text}</data>`);
  const proven = prompt(measurement);
  assert.equal(proven.pair, pair);
  assert.match(proven.lines.join('\n'), /1 of 4 groups redundant, 1 unrendered at all reference widths, 1 unmatched/);
  assert.match(proven.lines.join('\n'), /<data>[^\n]*\n1\. 1 of 4 redundant.*earlier attempt failed/);
  const empty = prompt({ ...measurement, redundant_groups: 0, pairs: [] });
  assert.equal(empty.pair, null);
  assert.match(empty.lines.join('\n'), /No provably redundant groups.*0 of 4.*1 unrendered.*1 unmatched/);
  assert.match(prompt({ error: 'time budget exceeded' }).lines.join('\n'), /unmeasured.*time budget exceeded/s);
});
