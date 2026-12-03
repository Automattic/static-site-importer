#!/usr/bin/env node
// Isolated probe: reimportSite owns its server until this process exits.
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { args, reimportSite } from './lib.mjs';
import { checkImport } from './checks.mjs';
import { occurrences, UNCHECKED } from './progress.mjs';
import { STUDIO_WP } from './studio.mjs';
const config = JSON.parse(fs.readFileSync(args.config, 'utf8'));
const { commit, dir, clone, paths, importer, reimport, source, url, signatures } = config;
if (importer) {
  // The pass downloads the production release zip; run the same Homeboy
  // WordPress build that publishes it, from an isolated checkout of this SHA.
  const checkout = fs.mkdtempSync(path.join(dir, 'importer-'));
  execFileSync('git', ['-C', importer.clone, 'worktree', 'add', '--detach', checkout, importer.commit], { stdio: 'inherit' });
  try {
    execFileSync('homeboy', ['--placement', 'local', 'review', 'build', 'static-site-importer', '--path', checkout], { cwd: checkout, stdio: 'inherit', timeout: 30 * 60_000 });
    reimport.ssi_zip = path.join(dir, 'static-site-importer.zip');
    fs.copyFileSync(path.join(checkout, 'build', 'static-site-importer.zip'), reimport.ssi_zip);
  } finally {
    execFileSync('git', ['-C', importer.clone, 'worktree', 'remove', '--force', checkout], { stdio: 'inherit' });
  }
}
execFileSync('bash', [new URL('./gates/merge-onto.sh', import.meta.url).pathname, clone, commit, commit, path.join(dir, 'head'), ...paths]);
const site = path.join(dir, 'site');
const wpUrl = reimportSite(path.join(dir, 'head', 'php-transformer'), reimport, site);
const { result } = await checkImport({ url, source, site, 'check-scope': signatures, 'wp-url': wpUrl, 'wp-cli': STUDIO_WP, out: path.join(dir, 'checks') });
if (result.findings.some((f) => UNCHECKED.has(f.check)) || result.visual.some((c) => !c.verified)) throw new Error('probe checks incomplete');
const counts = Object.fromEntries(signatures.map(({ signature, cells }) => [signature, occurrences(result.findings.find((f) => f.signature === signature), cells)]));
fs.writeFileSync(path.join(dir, 'counts.json'), JSON.stringify(counts));
