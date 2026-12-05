import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';
import { captureProvenance } from '../provenance.mjs';

// A real receipt: Data Liberation Agent's capture of https://example.com/ the
// way Studio's `studio create --from … --keep-source` captures
// (`captureWebsite({ deferReference: true })`, no producerPackage).
const receipt = JSON.parse(fs.readFileSync(new URL('./fixtures/studio-capture-receipt.json', import.meta.url), 'utf8'));
const capture = (edit, name = 'example.com') => {
  const source = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-provenance-'));
  const root = path.join(source, name);
  fs.mkdirSync(path.join(root, 'website'), { recursive: true });
  fs.writeFileSync(path.join(root, 'capture-receipt.json'), JSON.stringify(edit(structuredClone(receipt))));
  fs.writeFileSync(path.join(root, 'website', 'index.html'), '<p>Hello</p>');
  return { source, root };
};

test('the capture client and options come from the receipt producer', async (t) => {
  await t.test('producer.package is the client when the capture recorded it', () => {
    const pkg = 'https://github.com/Automattic/data-liberation-agent/releases/download/v0.42.0/data-liberation-0.42.0.tgz';
    const { root } = capture((r) => ({ ...r, producer: { ...r.producer, package: pkg } }));
    const provenance = captureProvenance(root);
    assert.equal(provenance.package, pkg);
    assert.equal(provenance.tag, `v${receipt.producer.version}`);
  });

  await t.test('a producer with only a version names its release asset', () => {
    const { root } = capture((r) => r);
    const provenance = captureProvenance(root);
    assert.equal(provenance.package, `https://github.com/Automattic/data-liberation-agent/releases/download/v${receipt.producer.version}/data-liberation-${receipt.producer.version}.tgz`);
    assert.deepEqual(provenance.captureOptions, receipt.captureOptions);
    assert.equal(provenance.captureOptions.deferReference, true);
    assert.equal(provenance.routesOmitted, 0);
  });

  await t.test('a receipt without a producer stops evaluation with a named error', async () => {
    const { source, root } = capture(({ producer, ...r }) => r);
    await assert.rejects(
      checkImport({ url: 'https://example.com/', 'wp-url': 'http://127.0.0.1:1', site: path.join(source, 'site'), source, out: path.join(source, 'eval'), 'wp-cli': 'true' }),
      (error) => {
        assert.match(error.message, /^capture_producer_missing: /);
        assert.ok(error.message.includes(path.join(root, 'capture-receipt.json')), error.message);
        assert.match(error.message, /v0\.42\.0/);
        assert.match(error.message, /capture the site again/);
        return true;
      },
    );
  });
});

test('an unreadable --before stops evaluation before anything is measured', async () => {
  const source = fs.mkdtempSync(path.join(os.tmpdir(), 'before-'));
  const before = path.join(source, 'gone', 'findings.json');
  await assert.rejects(
    checkImport({ url: 'https://example.com/', 'wp-url': 'http://127.0.0.1:1', site: path.join(source, 'site'), source, out: path.join(source, 'eval'), 'wp-cli': 'true', before }),
    (error) => error.message.startsWith(`evaluate_before_unreadable: ${before}`),
  );
  assert.equal(fs.existsSync(path.join(source, 'eval')), false);
});

// Data Liberation Agent names a capture under its --output after the URL's host
// and path (src/lib/paths.ts siteOutputDir): a free Wix site's capture is
// <output>/<user>.wixsite.com-<site>/, never <output>/<hostname>/.
test('a path-scoped source URL reads the capture where Data Liberation Agent names it', async (t) => {
  const evaluation = (url, source) => checkImport({ url, 'wp-url': 'http://127.0.0.1:1', site: path.join(source, 'site'), source, out: path.join(source, 'eval'), 'wp-cli': 'true' });
  for (const [url, name] of [
    ['https://ellenbauer37.wixsite.com/my-site-2/', 'ellenbauer37.wixsite.com-my-site-2'],
    ['https://Example.com/Shop/', 'example.com-shop'],
    ['https://example.com/', 'example.com'],
  ]) {
    await t.test(`${url} -> ${name}/`, async () => {
      const { source, root } = capture(({ producer, ...r }) => r, name);
      await assert.rejects(evaluation(url, source), (error) => {
        assert.match(error.message, /^capture_producer_missing: /);
        assert.ok(error.message.includes(path.join(root, 'capture-receipt.json')), error.message);
        return true;
      });
    });
  }

  await t.test('a capture laid out as <hostname>/ by an earlier pass is still read', async () => {
    const { source, root } = capture(({ producer, ...r }) => r, 'ellenbauer37.wixsite.com');
    await assert.rejects(evaluation('https://ellenbauer37.wixsite.com/my-site-2/', source), (error) => {
      assert.match(error.message, /^capture_producer_missing: /);
      assert.ok(error.message.includes(path.join(root, 'capture-receipt.json')), error.message);
      return true;
    });
  });

  await t.test('the shell steps link the capture under the same name', () => {
    const run = spawnSync(process.execPath, [new URL('../capture-dir.mjs', import.meta.url).pathname, 'https://ellenbauer37.wixsite.com/my-site-2/'], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stderr);
    assert.equal(run.stdout, 'ellenbauer37.wixsite.com-my-site-2\n');
  });
});
