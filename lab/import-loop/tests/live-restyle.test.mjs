import test from 'node:test';
import assert from 'node:assert/strict';
import { liveRestyleFailures, restyledStyles } from '../theme.mjs';

// Each observation is [background, color, font], body first, then main text.
const restyled = ['rgb(19, 36, 53)', 'rgb(225, 210, 195)', 'monospace'];
const siteBody = ['rgb(250, 248, 242)', 'rgb(25, 43, 43)', 'Arial, sans-serif'];
const ownBody = ['rgb(246, 244, 238)', 'rgb(32, 42, 54)', 'Georgia, serif'];
const heading = ['rgba(0, 0, 0, 0)', 'rgb(32, 42, 54)', 'Georgia, serif'];
const restyledHeading = ['rgba(0, 0, 0, 0)', 'rgb(240, 196, 25)', 'monospace'];

test('a route whose body follows the restyle passes', () => {
  assert.deepEqual(liveRestyleFailures(['/'], [[siteBody, heading]], [[restyled, restyledHeading]]), []);
});

test('a route sharing the site body that keeps it after the restyle fails', () => {
  const routes = ['/', '/about/', '/notes/'];
  const before = routes.map(() => [siteBody, heading]);
  const after = [[restyled, restyledHeading], [restyled, restyledHeading], [siteBody, restyledHeading]];
  assert.deepEqual(liveRestyleFailures(routes, before, after).map((f) => f.route), ['/notes/']);
});

// Issue #3650: a standalone page authoring its own body design keeps it by
// engine contract (blocks-engine#7961): Global Styles states the body most
// routes share, which that page never rendered.
test('a page with its own body design need not take the site body restyle', () => {
  const routes = ['/', '/about/', '/notes/', '/landing/'];
  const before = [[siteBody, heading], [siteBody, heading], [siteBody, heading], [ownBody, heading]];
  const after = [[restyled, restyledHeading], [restyled, restyledHeading], [restyled, restyledHeading], [ownBody, restyledHeading]];
  assert.deepEqual(liveRestyleFailures(routes, before, after), []);
});

test('a page with its own body design still has to change on restyle', () => {
  const routes = ['/', '/about/', '/notes/', '/landing/'];
  const before = [[siteBody, heading], [siteBody, heading], [siteBody, heading], [ownBody, heading]];
  const after = [[restyled, restyledHeading], [restyled, restyledHeading], [restyled, restyledHeading], [ownBody, heading]];
  assert.deepEqual(liveRestyleFailures(routes, before, after).map((f) => f.route), ['/landing/']);
});

test('without a body most routes share, every route has to take the restyle', () => {
  const routes = ['/', '/landing/'];
  const before = [[siteBody, heading], [ownBody, heading]];
  const after = [[restyled, restyledHeading], [ownBody, restyledHeading]];
  assert.deepEqual(liveRestyleFailures(routes, before, after).map((f) => f.route), ['/landing/']);
});

// Issue #4050: WordPress prints h1-h6 rules after the shared heading rule, so
// a level whose font Global Styles sets kept it when only heading was restyled.
test('the restyle reaches every heading level and keeps its other settings', () => {
  const levels = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
  const original = {
    spacing: { blockGap: '1rem' },
    elements: {
      heading: { typography: { fontFamily: 'inherit', lineHeight: '1.3' } },
      ...Object.fromEntries(levels.map((level, i) => [level, { typography: { lineHeight: `1.${i}` } }])),
    },
  };
  original.elements.h1.typography.fontFamily = 'var:preset|font-family|heading';
  const untouched = structuredClone(original);
  const styles = restyledStyles(original);
  for (const name of ['heading', ...levels]) {
    assert.deepEqual(styles.elements[name], {
      color: { text: '#f0c419' },
      typography: { fontFamily: 'monospace', lineHeight: untouched.elements[name].typography.lineHeight },
    }, name);
  }
  assert.deepEqual(styles.spacing, untouched.spacing);
  assert.deepEqual(original, untouched, 'the original is restored after the check, so it must not change');
});

test('the restyle sets every heading level when Global Styles has no user styles', () => {
  for (const original of [undefined, {}]) {
    const { elements } = restyledStyles(original);
    for (const level of ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']) {
      assert.deepEqual(elements[level], { color: { text: '#f0c419' }, typography: { fontFamily: 'monospace' } }, level);
    }
  }
});
