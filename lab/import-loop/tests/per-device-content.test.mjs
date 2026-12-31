import test from 'node:test';
import assert from 'node:assert/strict';
import { pageContent, perDeviceRegions, repeated } from '../per-device-content.mjs';

const paragraph = (text) => `<!-- wp:paragraph --><p>${text}</p><!-- /wp:paragraph -->`;
const group = (inner) => `<!-- wp:group --><div class="wp-block-group">${inner}</div><!-- /wp:group -->`;
const choice = '<!-- wp:acme/choice {"name":"sort"} --><select><option>Newest first</option><option>Lowest price</option></select><!-- /wp:acme/choice -->';
const items = (content) => pageContent({ template: 'templates/page', post: null }, { 'templates/page': content });
const sample = (stored, visible, loops) => { const [[{ kind, key }]] = repeated(stored); return [{ kind, key, visible, loops: loops ?? visible.map(() => -1) }]; };

test('copies a phone and a desktop take turns to show are found beside the same words in parts', () => {
  const stored = items(group(choice) + group(paragraph('Newest first') + paragraph('Lowest price')) + group(choice));
  const { regions, unmatched } = perDeviceRegions(stored, { 390: sample(stored, [false, false, true]), 1440: sample(stored, [true, false, false]) });
  assert.deepEqual([unmatched, regions.map(({ copies }) => copies.map(({ widths }) => widths))], [[], [[[1440], [390]]]]);
});

test('copies in a loop are found when the page prints them once per post', () => {
  const stored = items(`<!-- wp:query --><div><!-- wp:post-template -->${group(paragraph('Everything the plan includes'))}${group(paragraph('Everything the plan includes'))}<!-- /wp:post-template --></div><!-- /wp:query -->`);
  const { regions, unmatched } = perDeviceRegions(stored, { 390: sample(stored, [false, true, false, true], [0, 0, 1, 1]), 1440: sample(stored, [true, false, true, false], [0, 0, 1, 1]) });
  assert.deepEqual([unmatched, regions.map(({ copies }) => copies.map(({ widths }) => widths))], [[], [[[1440], [390]]]]);
});

test('copies whose numbers do not tell which is which stay unmeasured', () => {
  const stored = items(group(paragraph('Everything the plan includes')) + group(paragraph('Everything the plan includes')));
  const { regions, unmatched } = perDeviceRegions(stored, { 390: sample(stored, [false, false, true]), 1440: sample(stored, [true, false, false]) });
  assert.deepEqual([regions, unmatched], [[], ['everything the plan includes']]);
});
