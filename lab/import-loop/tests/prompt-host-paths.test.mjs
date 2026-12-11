// Cook notes inlined into a Cook prompt must not name absolute host paths
// (issue #3786): Homeboy refuses a prompt with undeclared `unix-host-root`
// evidence paths, so one Cook note that mentions `/usr/bin/google-chrome`
// would block every later Cook for that finding.
import test from 'node:test';
import assert from 'node:assert/strict';
import { importFailedPrompt } from '../import-failed-cook.mjs';
import { untrustedData } from '../lib.mjs';
import { hostPathsAsText, HOST_ROOTS } from '../prompt-comments.mjs';

// Host roots are joined at runtime so the rig's portable-path lint
// does not read the fixture as a hard-coded host path.
const users = `/${'Users'}/a/b`;

const note = [
  '<!-- import-loop:cook-note -->',
  'The Chrome contract tests used `/usr/bin/google-chrome` as the default.',
  `Scratch lived in /home/x/y and (${users}).`,
  'Output went to /dev/null; the page loads /media/a.webp and links /contact.html.',
].join('\n');

const prompt = () => importFailedPrompt({
  item: { issue_url: 'https://github.com/Automattic/blocks-engine/issues/9001', repo: 'blocks-engine' },
  failure: { url: 'https://example.com/', attempts: 2, error: 'boom' },
  frozen: { inputs: { capture: { id: 'c'.repeat(40), client: 'x' }, importer: { id: '1.0.0' }, transformer: { id: 't'.repeat(40) } } },
  comments: [{ author: { login: 'chubes4' }, body: note }],
  designRounds: 2,
  base: 'b'.repeat(40),
  untrustedData,
});

test('host paths in comments inlined into a Cook prompt no longer start with /', () => {
  const text = prompt();
  for (const hostPath of ['/usr/bin/google-chrome', '/home/x/y', users]) {
    assert.ok(!text.includes(hostPath), `${hostPath} is still an absolute path in the prompt`);
    assert.ok(text.includes(`host:${hostPath.slice(1)}`), `${hostPath} is not kept as text`);
  }
  assert.ok(text.includes('Output went to /dev/null;'));
  assert.ok(text.includes('/media/a.webp'));
  assert.ok(text.includes('/contact.html'));
  assert.ok(text.includes('<!-- import-loop:cook-note -->'));
});

test('every unix-host-root is rewritten; URLs and lookalikes are not', () => {
  for (const root of HOST_ROOTS) assert.equal(hostPathsAsText(`at /${root}/x.`), `at host:${root}/x.`);
  assert.equal(hostPathsAsText('see /tmp'), 'see host:tmp');
  for (const unchanged of ['https://example.com/usr/bin/x', '/dev/null', 'a/usr/b', '/users/x', '/tmpfiles/a', './tmp/x', '~/home/x']) {
    assert.equal(hostPathsAsText(unchanged), unchanged);
  }
});
