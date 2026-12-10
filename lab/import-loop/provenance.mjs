// Which capture client made a capture, and with which options: read from the
// capture's own receipt. Data Liberation Agent v0.42.0 and later record
// `producer` ({ name, version, package? }) and `captureOptions` in every
// `capture-receipt.json`, whoever ran it: lab/import-loop/capture-step.sh, Studio's
// `studio create --from … --keep-source`, or the CLI by hand. Evaluate, triage,
// the corpus and every gate compare with that same client.
import fs from 'node:fs';
import path from 'node:path';

const compareClient = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));
const repos = JSON.parse(fs.readFileSync(new URL('./repos.json', import.meta.url), 'utf8'));
const SEMVER = /^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/;
const PACKAGE_NAME = /^[a-z0-9][a-z0-9._-]*$/;

// The release asset a producer without `package` was published as: the
// release tag `v<version>` of compare-client.json's repository, asset
// `<name>-<version><asset suffix>` (as `npm pack` names it).
export const releasePackage = ({ name, version }) => `https://github.com/${repos[compareClient.owner_repo].github}/releases/download/v${version}/${name}-${version}${compareClient.asset}`;

export function captureProvenance(captureRoot) {
  const file = path.join(captureRoot, 'capture-receipt.json');
  if (!fs.existsSync(file)) throw new Error(`capture_receipt_missing: ${file} (the capture must hold its capture-receipt.json; --source is the directory holding the capture where Data Liberation Agent names it, <host and path of --url>/, see capture-dir.mjs)`);
  const receipt = JSON.parse(fs.readFileSync(file, 'utf8'));
  const producer = receipt.producer;
  if (!producer || typeof producer !== 'object') {
    throw new Error(`capture_producer_missing: ${file} records no producer, so the capture client that made it is unknown. Captures made before Data Liberation Agent v0.42.0 do not record one: capture the site again with a current release (lab/import-loop/import.sh, or studio create --from <url> --keep-source).`);
  }
  if (!PACKAGE_NAME.test(String(producer.name)) || !SEMVER.test(String(producer.version))) throw new Error(`capture_producer_invalid: ${file} producer ${JSON.stringify(producer)}`);
  if (producer.package !== undefined && (typeof producer.package !== 'string' || !producer.package.trim())) throw new Error(`capture_producer_invalid: ${file} producer.package ${JSON.stringify(producer.package)}`);
  return {
    package: producer.package || releasePackage(producer),
    tag: `v${producer.version}`,
    producer,
    captureOptions: receipt.captureOptions ?? null,
    routesOmitted: Number(receipt.summary?.routesOmitted) || 0,
  };
}
