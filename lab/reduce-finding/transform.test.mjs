import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

const root = path.resolve(import.meta.dirname, '../..');
const transform = path.join(root, 'lab/reduce-finding/proofs/transform.php');
const transformer = path.join(root, 'vendor/automattic/blocks-engine-php-transformer');

// A DLA capture writes shared chrome once as website/parts/<name>-<sha256>.html
// and pulls it into every route document with an include directive (#3993).
test('capture mode compiles a route document that includes a shared parts fragment', () => {
  const capture = fs.mkdtempSync(path.join(os.tmpdir(), 'reduce-capture-'));
  try {
    const header = `header-${'3bb82051'.repeat(8)}`;
    fs.mkdirSync(path.join(capture, 'website/parts'), { recursive: true });
    fs.mkdirSync(path.join(capture, 'website/about'), { recursive: true });
    fs.writeFileSync(path.join(capture, 'website/parts', `${header}.html`), '<a class="wordmark" href="/index.html"><span>Shared wordmark</span></a>\n');
    const page = (title) => `<!doctype html><html><head><title>${title}</title></head><body><header><!--#include virtual="/parts/${header}.html" --></header><main><h1>${title}</h1><p>Route body.</p></main></body></html>\n`;
    fs.writeFileSync(path.join(capture, 'website/index.html'), page('Home'));
    // Another route's document stays out of this route's artifact.
    fs.writeFileSync(path.join(capture, 'website/about/index.html'), page('About only'));
    const out = spawnSync('php', [transform, transformer, path.join(capture, 'website/index.html'), 'capture', capture, 'website/index.html'], { encoding: 'utf8', maxBuffer: 64 << 20 });
    assert.equal(out.status, 0, out.stderr);
    const blocks = String(JSON.parse(out.stdout).serialized_blocks || '');
    assert.match(blocks, /Shared wordmark/);
    assert.match(blocks, /Home/);
    assert.doesNotMatch(blocks, /About only/);
  } finally {
    fs.rmSync(capture, { recursive: true, force: true });
  }
});
