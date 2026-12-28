import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { isEntry } from './entry.mjs';
import { npmCacheDir } from './gate-env.mjs';
import { withLock } from './lock.mjs';

export const clientCacheDir = (env = process.env) => path.join(npmCacheDir(env), 'import-loop-clients');
export const isReleaseUrl = (pkg) => /^https?:\/\//i.test(pkg);
// Listing a tar can stop before the gzip trailer; check both layers.
function valid(file, env) {
  if (!fs.existsSync(file) || spawnSync('gzip', ['-t', file], { env, stdio: 'ignore', timeout: 60_000 }).status !== 0) return false;
  const list = spawnSync('tar', ['-tzf', file], { env, encoding: 'utf8', timeout: 60_000, maxBuffer: 16 << 20 });
  return list.status === 0 && Boolean(list.stdout.trim());
}

export function clientPackageFile(pkg, env = process.env) {
  if (!isReleaseUrl(pkg)) return pkg;
  const dir = clientCacheDir(env);
  const file = path.join(dir, `${createHash('sha256').update(pkg).digest('hex')}.tgz`);
  const partial = `${file}.part`;
  try {
    fs.mkdirSync(dir, { recursive: true });
    return withLock(`${file}.lock`, () => {
      if (!valid(file, env)) {
        fs.rmSync(file, { force: true });
        for (let attempt = 0; ; attempt++) {
          const resume = fs.statSync(partial, { throwIfNoEntry: false })?.size ? ['--continue-at', '-'] : [];
          const run = spawnSync('curl', ['-q', '--globoff', '--fail', '--silent', '--show-error', '--location', '--proto', '=http,https',
            '--connect-timeout', '15', '--max-time', '300', ...resume, '--output', partial, '--', pkg], { env, encoding: 'utf8', timeout: 301_000 });
          if (run.status === 0 && valid(partial, env)) { fs.renameSync(partial, file); break; }
          if (run.status === 23 || run.error?.code === 'ENOENT') return pkg;
          // A bad complete response, or a host that declines Range, needs a fresh download.
          if ([0, 33, 36].includes(run.status) || /^curl: \(22\).*\b416\b/m.test(run.stderr || '')) fs.rmSync(partial, { force: true });
          if (attempt === 1) throw new Error(run.error?.message || run.stderr?.trim() || 'invalid client archive');
        }
      }
      const now = new Date();
      fs.utimesSync(file, now, now);
      return file;
    }, { purpose: 'capture_client' });
  } catch (error) {
    // A shared cache is optional; npm can still install the original spec.
    if (['EACCES', 'EPERM', 'EROFS', 'ENOSPC', 'ENOTDIR'].includes(error.code)) return pkg;
    throw error;
  }
}

if (isEntry(import.meta.url)) {
  try { console.log(clientPackageFile(process.argv[2])); }
  catch (error) { console.error(`capture_client_download_failed: ${error.message}: ${process.argv[2]}`); process.exitCode = 1; }
}
