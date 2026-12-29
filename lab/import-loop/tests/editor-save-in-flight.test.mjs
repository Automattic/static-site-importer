// The editor autosaves a changed post every 60 seconds, and Gutenberg's
// savePost returns without a request or an error while a save is in flight. A
// probe on a slow page then reported "Editor did not save the probe edit" on a
// post that saves (#4085). saveEdit must wait for the save in flight.
import test from 'node:test';
import assert from 'node:assert/strict';
import { saveEdit } from '../editor.mjs';

// A stand-in for the editor page, with savePost's own rules (wp-includes/js/dist/editor.js):
// nothing happens while a save is pending, an autosave leaves the edit unsaved,
// and a failed request resolves and keeps its error.
function editor({ autosave = 0, error = null } = {}) {
  const state = { pending: autosave > 0, dirty: true, error: null, saves: 0 };
  if (Number.isFinite(autosave) && autosave) setTimeout(() => { state.pending = false; }, autosave);
  const stores = {
    'core/editor': {
      isSavingPost: () => state.pending,
      didPostSaveRequestFail: () => Boolean(state.error),
      isEditedPostDirty: () => state.dirty,
      getCurrentPostType: () => 'page',
      getCurrentPostId: () => 7,
    },
    core: { getLastEntitySaveError: () => state.error },
  };
  const savePost = async () => {
    if (state.pending) return;
    state.pending = true;
    state.saves++;
    await new Promise((resolve) => setTimeout(resolve, 5));
    state.pending = false;
    state.error = error;
    state.dirty = Boolean(error);
  };
  const window = { wp: { data: { select: (name) => stores[name], dispatch: () => ({ savePost }) } } };
  // Playwright serializes the function into the page; run it with that page's window.
  return { state, page: { evaluate: (fn, arg) => new Function('window', `return (${fn})`)(window)(arg) } };
}

test('a probe edit is saved once the autosave in flight has finished', async () => {
  const { state, page } = editor({ autosave: 120 });
  await saveEdit(page);
  assert.deepEqual({ saves: state.saves, dirty: state.dirty }, { saves: 1, dirty: false });
});

test('a save that fails or never gets its turn stays unmeasured and says why', async () => {
  const rejected = editor({ error: { code: 'rest_cannot_edit', message: 'Sorry, you are not allowed to edit this post.' } });
  await assert.rejects(saveEdit(rejected.page), (error) => error.unmeasured === true && /did not save the probe edit: .*not allowed to edit/.test(error.message));
  const stuck = editor({ autosave: Infinity });
  await assert.rejects(saveEdit(stuck.page, 60), (error) => error.unmeasured === true && /another save was still in flight/.test(error.message));
  assert.equal(stuck.state.saves, 0);
});
