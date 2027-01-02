// Local release-reuse evidence. A cache problem is never a corpus verdict.
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { corpusSites } from './corpus-sites.mjs';
import { privateGateEnv } from './gate-env.mjs';
import { withLock } from './lock.mjs';
import { wordpressVersion } from './studio.mjs';

const staging = fileURLToPath(new URL('./gates/stage-importer.sh', import.meta.url));
const LIMIT = 256;
const digest = () => createHash('sha256');
const prAddress = /^https:\/\/github\.com\/([\w.-]+\/[\w.-]+)\/pull\/(\d+)$/;
const commitAddress = /^https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/commit\/[a-f0-9]{40}$/;
const validAddress = (url, state) => typeof url === 'string' && (prAddress.test(url) || (state !== 'green' && commitAddress.test(url)));
const isHash = (value) => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
const valid = (r) => r && isHash(r.engine) && isHash(r.importer) && isHash(r.baseline?.engine)
  && validAddress(r.pr, r.state) && typeof r.wordpress === 'string'
  && Array.isArray(r.sites) && r.sites.every((s) => typeof s === 'string')
  && ['green', 'red', 'flaky'].includes(r.state);

// Normalize only the release-managed version values, not nearby code.
const withoutVersion = (constant) => (bytes) => Buffer.from(bytes.toString('latin1')
  .replace(/^(\s*\*\s*Version:\s*)[\w.+-]+/m, '$1<version>')
  .replace(new RegExp(`(define\\(\\s*'${constant}'\\s*,\\s*')[\\w.+-]+('\\s*\\))`), '$1<version>$2'), 'latin1');

function treeHash(root, entries, { exclude, bootstrap, constant }) {
  const hash = digest(), normalize = withoutVersion(constant);
  const add = (file) => {
    if (exclude(file)) return;
    const full = path.join(root, file), stat = fs.lstatSync(full);
    if (stat.isDirectory()) {
      for (const name of fs.readdirSync(full).sort()) add(`${file}/${name}`);
    } else {
      if (!stat.isFile()) throw new Error(`unsupported package entry: ${file}`);
      const bytes = fs.readFileSync(full);
      hash.update(JSON.stringify([file, digest().update(file === bootstrap ? normalize(bytes) : bytes).digest('hex')]));
    }
  };
  entries.sort().forEach(add);
  return hash.digest('hex');
}

export function corpusMeasurements({ corpus, sites, replayOut, log = () => {} }) {
  const file = path.join(path.resolve(corpus), '.pr-measurements-v1.json');
  const read = () => {
    const records = JSON.parse(fs.readFileSync(file, 'utf8'));
    if (!Array.isArray(records) || records.length > LIMIT || !records.every(valid)) throw new Error('invalid corpus measurements');
    return records;
  };
  const fingerprints = new Map();
  const once = (key, hash) => {
    if (!fingerprints.has(key)) fingerprints.set(key, hash());
    return fingerprints.get(key);
  };
  let enginePaths;
  const engine = (dir) => once(dir, () => {
    enginePaths ??= execFileSync('bash', [staging, '--engine-paths'], { encoding: 'utf8' }).trim().split('\n');
    return treeHash(dir, [...enginePaths], {
      exclude: (file) => file === 'VERSION' || /(?:^|\/)(?:tests?|docs|changelog(?:\.[^/]*)?)(?:\/|$)/i.test(file),
      bootstrap: 'php-transformer.php', constant: 'BLOCKS_ENGINE_PHP_TRANSFORMER_VERSION',
    });
  });
  const importer = (head, triage) => once(JSON.stringify([triage.reimport.ssi_zip, head.importer]), () => {
    const scratch = fs.mkdtempSync(path.join(replayOut, 'fingerprint-'));
    try {
      const env = privateGateEnv(scratch, { ...process.env, SSI_ZIP: triage.reimport.ssi_zip, SSI_SOURCE: head.importer || '' });
      execFileSync('bash', [staging, head.transformer, scratch], { env, timeout: 60_000, stdio: 'pipe' });
      const plugin = path.join(scratch, 'static-site-importer');
      return treeHash(plugin, fs.readdirSync(plugin), {
        exclude: (file) => file === 'vendor/automattic/blocks-engine-php-transformer',
        bootstrap: 'static-site-importer.php', constant: 'STATIC_SITE_IMPORTER_VERSION',
      });
    } finally { fs.rmSync(scratch, { recursive: true, force: true }); }
  });
  const identity = (head, triage) => ({ engine: engine(head.transformer), importer: importer(head, triage) });
  const wordpress = (triage) => triage.wordpress || triage.reimport.wordpress || wordpressVersion();

  return {
    recordReplay(head, triage, outcome, sites, status) {
      const state = status.state === 'failure' ? 'red' : outcome.flaky.length ? 'flaky' : 'green';
      if (state === 'green' && (head.releaseRequest || status.state !== 'success')) return;
      const measuredSites = [...new Set(outcome.metrics.map(({ site }) => site).filter((site) => sites.includes(site)))].sort();
      if (!validAddress(head.key, state) || !measuredSites.length) return;
      try {
        const record = { ...identity(head, triage), baseline: { engine: engine(triage.transformer), commit: triage.trunk, importer: triage.bases?.['static-site-importer'] },
          sites: measuredSites, wordpress: wordpress(triage), state, pr: head.key };
        if (!valid(record)) return;
        withLock(`${file}.lock`, () => {
          let records;
          try { records = read(); } catch { records = []; }
          // A new red/flaky result revokes any older green proof for these bytes.
          const next = records.filter((r) => r.engine !== record.engine || r.importer !== record.importer || r.wordpress !== record.wordpress
            || (state === 'green' && r.state === 'green' && !(r.baseline.engine === record.baseline.engine && r.sites.join(',') === record.sites.join(','))));
          const temp = `${file}.${process.pid}.tmp`;
          try {
            fs.writeFileSync(temp, JSON.stringify([...next, record].slice(-LIMIT)), { mode: 0o600 });
            fs.renameSync(temp, file);
          } finally { fs.rmSync(temp, { force: true }); }
        }, { purpose: 'corpus_measurements' });
      } catch (error) { log('could not store corpus measurement:', error.message); }
    },
    releaseStatus(head, triage) {
      try {
        const records = read();
        const known = corpusSites(corpus);
        const required = sites ? sites.split(',') : fs.readdirSync(corpus).filter((site) => known[site]);
        if (!required.length || required.some((site) => !known[site])) return;
        const green = records.filter((r) => r.state === 'green' && r.wordpress === wordpress(triage) && required.every((s) => r.sites.includes(s)));
        if (!green.length) return;
        const wanted = identity(head, triage);
        // Grow only from the last release. Unanchored cycles cannot qualify.
        const connected = new Set([engine(triage.transformer)]);
        for (let size = 0; size !== connected.size;) {
          size = connected.size;
          for (const record of green) if (connected.has(record.baseline.engine)) connected.add(record.engine);
        }
        const match = green.findLast((r) => r.engine === wanted.engine && r.importer === wanted.importer && connected.has(r.baseline.engine));
        if (match) return { state: 'success', description: `same code as measured for ${match.pr.replace(prAddress, '$1#$2')}` };
      } catch { /* Missing, corrupt or unreadable evidence: replay as usual. */ }
    },
  };
}
