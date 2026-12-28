import test from 'node:test';
import assert from 'node:assert/strict';
import { chromium } from 'playwright';
import { attemptLines, earlierAttempts, measureWrappers, targetPrompt } from '../wrapper-census.mjs';

const pair = 'group{sample-*}[] > paragraph{}[]';
const group = (n) => `<!-- wp:group {"className":"sample-a${n}b"} --><div class="wp-block-group sample-a${n}b"><!-- wp:paragraph --><p>Group ${n}</p><!-- /wp:paragraph --></div><!-- /wp:group -->`;

test('only the wrapper that does no work at any reference width is redundant', async (t) => {
  let browser;
  try {
    const executablePath = process.env.WRAPPER_TEST_CHROMIUM;
    browser = await chromium.launch(executablePath ? { executablePath } : {});
  } catch (error) {
    if (process.env.WRAPPER_TEST_CHROMIUM) throw error;
    t.skip(`Chromium unavailable: ${error.message.split('\n')[0]}`);
    return;
  }
  t.after(() => browser.close());
  const content = [1, 2, 3, 4].map(group).join('\n');
  const html = `<!doctype html><style>
    p { margin: 0; }
    .sample-a2b { padding: 10px; }
    .sample-a3b { padding: 10px; }
    @media (min-width: 1000px) { .sample-a3b { padding: 0; } }
    .sample-a4b { background: red; }
  </style><main class="wp-block-post-content">${content}</main>`;
  const measurement = await measureWrappers(browser, `data:text/html,${encodeURIComponent(html)}`, content);
  assert.equal(measurement.error, undefined);
  assert.equal(measurement.groups, 4);
  assert.equal(measurement.redundant_groups, 1);
  assert.deepEqual(measurement.redundant, [0]);
  assert.equal(measurement.unrendered_groups, 0);
  assert.deepEqual(measurement.pairs.map(({ pair, redundant, count, example }) => [pair, redundant, count, example]), [[pair, 1, 4, 'core/group .sample-a1b']]);
});

test('the structural prompt names only proven targets and distinguishes zero from unmeasured', () => {
  const issue = 'https://github.com/Automattic/blocks-engine/issues/6107';
  const measurement = { groups: 4, redundant_groups: 1, unrendered_groups: 1, pairs: [{ pair, redundant: 1, count: 4, example: 'core/group .sample-a1b' }] };
  const attempts = earlierAttempts([[
    { at: '2026-12-01', iteration: 1, cooks: [{ issue, signature: 'sig', target: pair, terminal: 'no_change' }] },
    { iteration: 2, blockers: { sig: 1 } },
  ]], issue);
  assert.ok(attemptLines(attempts)[0].includes(`targeted \`${pair}\`; no_change; blocker still found next pass; failed`));
  const prompt = (sample) => targetPrompt('/', sample, attempts, (text) => `<data>${text}</data>`);
  assert.equal(prompt(measurement).pair, pair);
  assert.match(prompt(measurement).lines.join('\n'), /<data>[^\n]*\n1\. 1 of 4 redundant.*earlier attempt failed/);
  const empty = prompt({ ...measurement, redundant_groups: 0, pairs: [] });
  assert.equal(empty.pair, null);
  assert.match(empty.lines.join('\n'), /No provably redundant groups.*0 of 4.*1 unrendered/);
  assert.match(prompt({ error: 'time budget exceeded' }).lines.join('\n'), /unmeasured.*time budget exceeded/s);
});
