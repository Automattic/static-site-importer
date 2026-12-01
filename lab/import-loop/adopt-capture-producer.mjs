#!/usr/bin/env node
// Record the producer of a capture made before Data Liberation Agent v0.42.0.
//
// Those captures have no `producer` in capture-receipt.json, so provenance.mjs
// refuses them (`capture_producer_missing`). The import loop that made them
// wrote the client it captured with to `.capture-client.json` beside the
// receipt at capture time. This copies that recorded client into the receipt
// as `producer` ({ name, version, package }) and leaves everything else as
// captured. A receipt that already names a producer, or a capture without the
// sidecar, is left alone and reported. Re-running is a no-op.
//
// Usage: node adopt-capture-producer.mjs <capture dir>...
//   e.g. node adopt-capture-producer.mjs /data/corpus/*/capture
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// `<name>-<version>.tgz`, as `npm pack` names the release asset.
const ASSET = /\/([a-z0-9][a-z0-9._-]*?)-(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\.tgz$/;

export function adoptCaptureProducer(captureRoot) {
  const receiptFile = path.join(captureRoot, 'capture-receipt.json');
  const sidecar = path.join(captureRoot, '.capture-client.json');
  if (!fs.existsSync(receiptFile)) return { capture: captureRoot, adopted: false, reason: 'no capture-receipt.json' };
  const receipt = JSON.parse(fs.readFileSync(receiptFile, 'utf8'));
  if (receipt.producer) return { capture: captureRoot, adopted: false, reason: 'producer already recorded' };
  if (!fs.existsSync(sidecar)) return { capture: captureRoot, adopted: false, reason: 'no .capture-client.json recorded at capture time; capture the site again' };
  const { package: pkg } = JSON.parse(fs.readFileSync(sidecar, 'utf8'));
  const match = typeof pkg === 'string' && pkg.match(ASSET);
  if (!match) return { capture: captureRoot, adopted: false, reason: `.capture-client.json package ${JSON.stringify(pkg)} names no <name>-<version>.tgz release asset` };
  const producer = { name: match[1], version: match[2], package: pkg };
  fs.writeFileSync(receiptFile, `${JSON.stringify({ ...receipt, producer }, null, 2)}\n`);
  return { capture: captureRoot, adopted: true, producer };
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const roots = process.argv.slice(2);
  if (!roots.length) throw new Error('usage: adopt-capture-producer.mjs <capture dir>...');
  for (const root of roots) console.log(JSON.stringify(adoptCaptureProducer(path.resolve(root))));
}
