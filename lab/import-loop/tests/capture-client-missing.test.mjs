import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';

// A capture taken without import.sh (Studio's --keep-source, or the capture
// client run by hand) has no .capture-client.json: evaluation must name the
// missing file and the script that writes it, not fail with a bare ENOENT.
test('checkImport names the missing .capture-client.json and import.sh', async () => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-client-missing-'));
  const source = path.join(root, 'source');
  const capture = path.join(source, 'example.com');
  fs.mkdirSync(path.join(capture, 'website'), { recursive: true });
  fs.writeFileSync(path.join(capture, 'capture-receipt.json'), JSON.stringify({ routes: [{ path: 'website/index.html' }] }));
  fs.writeFileSync(path.join(capture, 'website', 'index.html'), '<p>Hello</p>');
  await assert.rejects(
    checkImport({ url: 'https://example.com/', 'wp-url': 'http://127.0.0.1:1', site: path.join(root, 'site'), source, out: path.join(root, 'eval'), 'wp-cli': 'true' }),
    (error) => {
      assert.match(error.message, /^evaluate_capture_client_missing: /);
      assert.ok(error.message.includes(path.join(capture, '.capture-client.json')), error.message);
      assert.match(error.message, /lab\/import-loop\/import\.sh/);
      assert.doesNotMatch(error.message, /ENOENT/);
      return true;
    },
  );
});
