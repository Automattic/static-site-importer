// A block that corrects its saved attributes on mount leaves the page with
// unsaved changes before its owner edits anything (#3279).
import test from 'node:test';
import assert from 'node:assert/strict';
import { opensUnsaved } from '../editor.mjs';

const block = (name, attributes = {}, innerBlocks = []) => ({ name, attributes, innerBlocks });
const saved = [block('core/paragraph', { content: 'Hello' }), block('jetpack/field-email', { requiredIndicator: false }, [block('jetpack/label', { label: 'Email', requiredIndicator: true })])];
const corrected = [saved[0], block('jetpack/field-email', { requiredIndicator: false }, [block('jetpack/label', { label: 'Email', requiredIndicator: false })])];

// A page whose blocks become `mounted` after `delay` ms.
function editor(mounted, delay = 0) {
  const opened = Date.now();
  const open = () => (mounted && Date.now() - opened >= delay ? mounted : saved);
  const store = { isEditedPostDirty: () => open() !== saved, getCurrentPost: () => ({ content: 'saved' }), getEditorBlocks: open };
  const window = { wp: { data: { select: () => store }, blocks: { parse: () => saved } } };
  // Playwright serializes the function into the page; run it with that page's window.
  const evaluate = async (fn) => new Function('window', `return (${fn})()`)(window);
  const waitForFunction = async (fn, arg, { timeout }) => {
    for (const end = Date.now() + timeout; Date.now() < end;) {
      if (await evaluate(fn)) return;
      await new Promise((resolve) => setTimeout(resolve, 5));
    }
    throw new Error(`page.waitForFunction: Timeout ${timeout}ms exceeded.`);
  };
  return { evaluate, waitForFunction };
}

test('a page that changes itself after it opens fails and names the changed attribute', async () => {
  await assert.rejects(opensUnsaved(editor(corrected, 40), 500), (error) => {
    assert.deepEqual(error.evidence.changed, { 'jetpack/label.requiredIndicator': 1 });
    assert.equal(error.owner_repo, 'static-site-importer');
    return true;
  });
});

test('a change outside provider blocks keeps the default owner', async () => {
  await assert.rejects(opensUnsaved(editor([block('core/heading'), corrected[1]]), 500), (error) => {
    assert.deepEqual(error.evidence.changed, { 'core/heading.block': 1, 'jetpack/label.requiredIndicator': 1 });
    assert.equal(error.owner_repo, undefined);
    return true;
  });
});

test('a page that opens unchanged passes', () => opensUnsaved(editor(null), 50));
