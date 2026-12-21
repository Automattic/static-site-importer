// editor_list_view opens List View (the Document Overview). Left open, the
// panel narrowed the canvas from 1440 to about 810px for every later probe,
// so editor_saved_text and the image probes edited a different device copy of
// the page than the 1440 their findings report (blocks-engine #8828).
// inListView must close it again, whether the check passes or fails.
import test from 'node:test';
import assert from 'node:assert/strict';
import { inListView } from '../editor.mjs';

// A stand-in for the editor page: the toggle opens and closes the tree.
function editor({ closes = true } = {}) {
  const state = { open: false, calls: [] };
  const toggle = { click: async () => { state.calls.push('toggle'); if (!state.open || closes) state.open = !state.open; } };
  const tree = {
    count: async () => (state.open ? 1 : 0),
    waitFor: async ({ state: want = 'visible' } = {}) => {
      state.calls.push(`wait ${want}`);
      if ((want === 'detached') === state.open) throw new Error(`tree never ${want}`);
    },
  };
  return {
    state,
    page: {
      getByRole: (role, { name }) => { assert.equal(role, 'button'); assert.ok(name.test('Document Overview')); return { first: () => toggle }; },
      locator: (selector) => { assert.equal(selector, '.block-editor-list-view-tree'); return tree; },
    },
  };
}

test('List View is closed after a passing check, so later probes see the full canvas', async () => {
  const { state, page } = editor();
  const seen = await inListView(page, async () => state.open);
  assert.equal(seen, true, 'the check runs with List View open');
  assert.equal(state.open, false);
  assert.deepEqual(state.calls, ['toggle', 'wait visible', 'toggle', 'wait detached']);
});

test('List View is closed after a failing check, and the check keeps its own failure', async () => {
  const { state, page } = editor();
  await assert.rejects(inListView(page, async () => { throw new Error('List View dominated by deeply nested groups'); }), /deeply nested groups/);
  assert.equal(state.open, false);
});

test('a List View that will not close fails an otherwise passing check', async () => {
  const { page } = editor({ closes: false });
  await assert.rejects(inListView(page, async () => {}), /tree never detached/);
});

test('a List View that will not close does not mask the check failure', async () => {
  const { page } = editor({ closes: false });
  await assert.rejects(inListView(page, async () => { throw new Error('nested groups'); }), /nested groups/);
});
