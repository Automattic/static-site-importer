import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { checkImport } from '../checks.mjs';
import { captureProvenance } from '../provenance.mjs';
import { adoptCaptureProducer } from '../adopt-capture-producer.mjs';

// A real receipt: Data Liberation Agent's capture of https://example.com/ the
// way Studio's `studio create --from … --keep-source` captures
// (`captureWebsite({ deferReference: true })`, no producerPackage).
const receipt = JSON.parse(fs.readFileSync(new URL('./fixtures/studio-capture-receipt.json', import.meta.url), 'utf8'));
const capture = (edit) => {
  const source = fs.mkdtempSync(path.join(os.tmpdir(), 'capture-provenance-'));
  const root = path.join(source, 'example.com');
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

  await t.test('a pre-v0.42.0 capture adopts the client the loop recorded beside it', () => {
    const pkg = 'https://github.com/Automattic/data-liberation-agent/releases/download/v0.40.20/data-liberation-0.40.20.tgz';
    const { root } = capture(({ producer, ...r }) => r);
    assert.throws(() => captureProvenance(root), /^Error: capture_producer_missing: /);
    fs.writeFileSync(path.join(root, '.capture-client.json'), JSON.stringify({ package: pkg, owner_repo: 'data-liberation-agent' }));
    assert.equal(adoptCaptureProducer(root).adopted, true);
    assert.deepEqual(captureProvenance(root).producer, { name: 'data-liberation', version: '0.40.20', package: pkg });
    assert.deepEqual(adoptCaptureProducer(root), { capture: root, adopted: false, reason: 'producer already recorded' });
  });
});
