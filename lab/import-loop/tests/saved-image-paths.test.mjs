import test from 'node:test';
import assert from 'node:assert/strict';
import { frontendImagePaths } from '../image-paths.mjs';

const page = 'http://127.0.0.1:8955/packages/';

test('front-end image srcs become paths on the site', () => {
  assert.deepEqual(frontendImagePaths([
    'http://127.0.0.1:8955/wp-content/uploads/2026/11/logo.png',
    '/wp-content/uploads/hero.jpg',
    'card.png',
  ], page), ['/wp-content/uploads/2026/11/logo.png', '/wp-content/uploads/hero.jpg', '/packages/card.png']);
});

test('images without a parseable http(s) src are skipped, not fatal', () => {
  // An <img> with no src reports src as '', which new URL() rejects; a dead
  // blob: or data: src has no site path. Neither can be the replaced image.
  assert.deepEqual(frontendImagePaths([
    '',
    null,
    'blob:http://127.0.0.1:8955/0b1c2d3e-0000-4000-8000-000000000000',
    'data:image/gif;base64,R0lGOD',
    'http://[bad',
    '/wp-content/uploads/replaced.png',
  ], page), ['/wp-content/uploads/replaced.png']);
});
