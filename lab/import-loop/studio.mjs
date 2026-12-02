// The loop's Studio, from Node: every import-loop site is a Studio site, run
// through studio.sh (the pinned wp-studio release, with Studio's config and
// site registry in one directory every loop process shares).
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

export const STUDIO = new URL('./studio.sh', import.meta.url).pathname;
// WP-CLI against a loop site: `studio wp --path=<site>` (wordpress.mjs adds the path).
export const STUDIO_WP = `${STUDIO} wp`;

// The Studio CLI studio.sh runs, exported to every child process: a copy of
// these tools without its own install (triage's gate-tools, a Cook gate) then
// runs the same release. `cli` is one recorded by the step that pinned it.
const pinned = path.join(path.dirname(STUDIO), '..', '..', '.studio-cli', 'node_modules', 'wp-studio', 'dist', 'cli', 'main.mjs');
export function useStudio(cli = '') {
  if (process.env.IMPORT_LOOP_STUDIO) return process.env.IMPORT_LOOP_STUDIO;
  const resolved = cli && fs.existsSync(cli) ? cli : fs.existsSync(pinned) ? fs.realpathSync(pinned) : '';
  if (resolved) process.env.IMPORT_LOOP_STUDIO = resolved;
  return resolved;
}
useStudio();

export const studio = (...argv) => spawnSync(STUDIO, argv, { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] });

// Stop a site's server; Studio keeps the site registered.
export const stopSite = (site) => studio('site', 'stop', '--path', site);

// Drop a site from Studio and remove its files. Studio's own removal moves the
// files to the trash, which would keep every pass's site on disk.
export function deleteSite(site) {
  studio('site', 'delete', '--path', site, '--no-files');
  fs.rmSync(site, { recursive: true, force: true });
}

// Studio's server error logs for a site (php -S request lines, `[5xx]` among
// them), found through the shared registry; [] when none.
export function siteErrorLogs(site) {
  const home = path.join(process.env.IMPORT_LOOP_STUDIO_HOME || path.join(os.userInfo().homedir, '.import-loop-studio'), '.studio');
  let id;
  try { id = JSON.parse(fs.readFileSync(path.join(home, 'config.json'), 'utf8')).sites?.find((s) => path.resolve(s.path) === path.resolve(site))?.id; } catch { return []; }
  const logs = path.join(home, 'daemon', 'logs');
  if (!id || !fs.existsSync(logs)) return [];
  return fs.readdirSync(logs).filter((name) => name.startsWith(`studio-site-${id}-error`)).sort().map((name) => path.join(logs, name));
}
