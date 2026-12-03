import { execFileSync } from 'node:child_process';
import { gh } from './lib.mjs';
import { captureProvenance } from './provenance.mjs';

// Resolve the commits behind the exact release zip and capture this pass used.
export function measuredBases(engine, { capture, ssi_zip }, repos, client) {
  const version = execFileSync('unzip', ['-p', ssi_zip, 'static-site-importer/static-site-importer.php'], { encoding: 'utf8', maxBuffer: 16 << 20 }).match(/^\s*\*\s*Version:\s*(\S+)/m)?.[1];
  if (!version) throw new Error('ssi_release_version_missing');
  const release = (repo, tag) => gh('api', `repos/${repos[repo].github}/commits/${tag}`, '--jq', '.sha').trim();
  return {
    'blocks-engine': engine,
    'static-site-importer': release('static-site-importer', `v${version}`),
    [client.owner_repo]: release(client.owner_repo, captureProvenance(capture).tag),
  };
}
