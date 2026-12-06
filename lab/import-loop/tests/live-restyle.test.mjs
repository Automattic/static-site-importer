import test from 'node:test';
import assert from 'node:assert/strict';
import { liveRestyleFailures } from '../theme.mjs';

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
