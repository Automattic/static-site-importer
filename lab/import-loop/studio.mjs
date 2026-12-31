// The loop's Studio, from Node: every import-loop site is a Studio site, run
// through studio.sh (the pinned Studio nightly, with Studio's config and
// site registry in one directory every loop process shares).
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

export const STUDIO = new URL('./studio.sh', import.meta.url).pathname;
// WP-CLI against a loop site: `studio wp --path=<site>` (wordpress.mjs adds the path).
export const STUDIO_WP = `${STUDIO} wp`;

// The directory every loop process of this account shares, whatever its HOME
// (studio.sh): from the password database, not $HOME, as gates have private ones.
export const studioHome = (env = process.env) => env.IMPORT_LOOP_STUDIO_HOME || path.join(os.userInfo().homedir, '.import-loop-studio');

// The Studio CLI studio.sh runs, exported to every child process: a copy of
// these tools without its own install (triage's gate-tools, a Cook gate) then
// runs the same build. `cli` is one recorded by the step that pinned it.
const pinned = path.join(path.dirname(STUDIO), '..', '..', '.studio-cli', 'node_modules', 'wp-studio', 'dist', 'cli', 'main.mjs');
export function useStudio(cli = '') {
  if (process.env.IMPORT_LOOP_STUDIO) return process.env.IMPORT_LOOP_STUDIO;
  const resolved = cli && fs.existsSync(cli) ? cli : fs.existsSync(pinned) ? fs.realpathSync(pinned) : '';
  if (resolved) process.env.IMPORT_LOOP_STUDIO = resolved;
  return resolved;
}
useStudio();

// The command that gives a Cook agent the Studio build in `install` (the
// directory above its node_modules) at $TMPDIR/studio-cli, from the gate's
// tools; the current nightly when the install does not record its archive.
export function studioInstallCommand(install) {
  let archive;
  try { archive = JSON.parse(fs.readFileSync(path.join(install, 'node_modules', 'wp-studio', 'package.json'), 'utf8')).archive; } catch {}
  return `bash "$IMPORT_LOOP_TOOLS/lab/import-loop/studio-install.sh" "$TMPDIR/studio-cli"${archive ? ` ${archive}` : ''}`;
}

// The WordPress version every loop site runs (studio.sh passes it to
// `site create --wp`): IMPORT_LOOP_WP_VERSION, or loop.json's `wp_version`
// default, the one place the pin lives. Recorded in run evidence and corpus
// baselines; moving to a new release is a change to that default, then a rebaseline.
export const PINNED_WP_VERSION = JSON.parse(fs.readFileSync(new URL('./loop.json', import.meta.url), 'utf8')).inputs.wp_version.default;
export const wordpressVersion = () => process.env.IMPORT_LOOP_WP_VERSION || PINNED_WP_VERSION;
// Export a step's `wp_version` input (empty: the pin) to every child process,
// as useStudio exports the Studio CLI; returns the resolved version.
export function useWordPress(version = '') {
  if (version) process.env.IMPORT_LOOP_WP_VERSION = String(version);
  return wordpressVersion();
}

// The Studio CLI a WP-CLI command runs through, as argv: `<studio> wp` names
// `<studio>` with any prefix it carries (`studio wp` is the global `studio`,
// `env HOME=/x studio wp` keeps `env HOME=/x`, `<loop>/studio.sh wp` is this
// loop's Studio). Split on whitespace, as wordpress.mjs runs it. Any other
// command (or none) names the loop's Studio.
export function studioOf(wpCli = STUDIO_WP) {
  const words = String(wpCli || '').trim().split(/\s+/);
  return words.length > 1 && words.at(-1) === 'wp' ? words.slice(0, -1) : [STUDIO];
}
const run = ([command, ...prefix], argv) => spawnSync(command, [...prefix, ...argv], { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] });

export const studio = (...argv) => run([STUDIO], argv);

// Start a site's server (a no-op while it runs) through the Studio `wpCli`
// names: the one whose registry holds the site. Do not measure a URL Studio
// says is owned by another site. Leave other failures to the existing checks.
export function startSite(site, wpCli) {
  const started = run(studioOf(wpCli), ['site', 'start', '--path', site, '--skip-browser', '--skip-log-details']);
  if (started.error || started.status !== 0) {
    const collision = `${started.stderr}\n${started.stdout}`.match(/Another WordPress Studio site is using port \d+/);
    if (collision) throw new Error(`gate transport failed: Studio could not start ${site}: ${collision[0]}`);
    process.stderr.write(`studio_start_failed: ${studioOf(wpCli).join(' ')} site start --path ${site} (${started.error?.message || `exit ${started.status}`})\n${started.stderr || ''}`);
  }
  return started;
}

// Stop a site's server; Studio keeps the site registered. `wpCli`, when given,
// names the Studio holding the site (studioOf).
export const stopSite = (site, wpCli) => run(studioOf(wpCli), ['site', 'stop', '--path', site]);

// Restart a site whose running server lost its auto_prepend_file: Studio writes
// it under the TMPDIR of the command that started the server, and a removed
// TMPDIR leaves a server that answers every request with this PHP error (HTTP
// 200, "in Unknown": before any script ran), which `site start` takes for a
// running site. Returns whether it restarted the site.
export async function restartBrokenSite(url, site, wpCli) {
  let body;
  try { body = await (await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(10_000) })).text(); } catch { return false; }
  if (!/Failed opening required [^\n]* in (?:<b>)?Unknown\b/.test(body)) return false;
  process.stderr.write(`studio_server_broken: ${url} lost its auto_prepend_file; restarting ${site}\n`);
  stopSite(site, wpCli);
  return startSite(site, wpCli).status === 0;
}

const answers = async (url) => {
  try { return await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(10_000) }); } catch { return null; }
};

// The import's server does not outlive a runner restart, and a caller of
// checkImport other than evaluate.mjs (a gate measuring a finished pass) does
// not start it. Every check that reads the site over HTTP would then record a
// measurement gap. Start a Studio site that does not answer at its URL, or
// whose server lost its files (restartBrokenSite), and stop it again once
// measured; any other running server is left as is.
// evaluate.mjs starts and stops the site itself and passes { serve: false }:
// a second start would only wait out a URL that does not answer.
async function serveSite({ site, 'wp-url': url, 'wp-cli': wpCli }) {
  if (!fs.existsSync(path.join(site, 'wp-config.php'))) return false;
  if (await answers(url)) {
    if (!await restartBrokenSite(url, site, wpCli)) return false;
  } else if (startSite(site, wpCli).status !== 0) return false;
  for (let tries = 0; tries < 30 && !(await answers(url)); tries += 1) await new Promise((resolve) => setTimeout(resolve, 1000));
  return true;
}

// Whether a measurement (checkImport's) has a check or a page it could not measure.
const lostPages = ({ measuredResult: { findings, visual } }) => findings.some((f) => f.measured === false) || visual.some((cell) => !cell.verified);

// Run `measure` while the site is served. `serve` says what the caller needs:
// true: start the site if it is down, and measure whatever it serves.
// 'answering': also throw site_not_serving when it still gives no answer. When a
// measurement lost pages and the site has stopped, start it and measure once more.
// 'required': as 'answering', and a server error (5xx) is no answer either.
// A site found running is left running, also after such a restart.
export async function whileServed(args, measure, serve = true) {
  const url = args['wp-url'];
  const refusal = async () => {
    const status = (await answers(url))?.status;
    return !status ? 'does not answer' : serve === 'required' && status >= 500 ? `answers ${status}` : null;
  };
  const started = await serveSite(args);
  try {
    if (serve === true) return await measure();
    for (let repeated = false; ; repeated = true) {
      const refused = await refusal();
      if (refused) throw new Error(`site_not_serving: ${url} ${refused}`);
      const result = await measure();
      if (!lostPages(result) || (!await serveSite(args) && !await refusal())) return result;
      if (repeated) throw new Error(`site_not_serving: ${url} stopped again while it was measured`);
      process.stderr.write(`studio_site_stopped: ${url} stopped while it was measured; measuring again\n`);
    }
  } finally { if (started) stopSite(args.site, args['wp-cli']); }
}

// Drop a site from Studio and remove its files. Studio's own removal moves the
// files to the trash, which would keep every pass's site on disk.
export function deleteSite(site) {
  studio('site', 'delete', '--path', site, '--no-files');
  fs.rmSync(site, { recursive: true, force: true });
}

// Every site registered in the loop's Studio, as { path, running }
// (`studio site list --format json`, one JSON array line among its progress
// output); null when Studio cannot be asked.
export function listSites() {
  const run = studio('site', 'list', '--format', 'json');
  if (run.status !== 0) return null;
  const line = String(run.stdout).split('\n').map((l) => l.trim()).filter((l) => l.startsWith('[')).at(-1);
  if (!line) return null;
  try { return JSON.parse(line).filter((s) => s && s.path).map((s) => ({ path: s.path, running: Boolean(s.running) })); } catch { return null; }
}

// Studio's server error logs for a site (php -S request lines, `[5xx]` among
// them), found through the shared registry; [] when none.
export function siteErrorLogs(site) {
  const home = path.join(studioHome(), '.studio');
  let id;
  try { id = JSON.parse(fs.readFileSync(path.join(home, 'config.json'), 'utf8')).sites?.find((s) => path.resolve(s.path) === path.resolve(site))?.id; } catch { return []; }
  const logs = path.join(home, 'daemon', 'logs');
  if (!id || !fs.existsSync(logs)) return [];
  return fs.readdirSync(logs).filter((name) => name.startsWith(`studio-site-${id}-error`)).sort().map((name) => path.join(logs, name));
}
