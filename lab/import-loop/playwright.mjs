import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { isEntry } from './entry.mjs';
import { privateGateEnv } from './gate-env.mjs';
import { releasePackage } from './provenance.mjs';

const script = fileURLToPath(import.meta.url);
const INSTALL_FAILED = 78;

export function installChromium(from = import.meta.url, browser = 'chromium-headless-shell') {
  const require = createRequire(from);
  const playwright = createRequire(require.resolve('playwright/package.json'));
  const cli = path.join(path.dirname(playwright.resolve('playwright-core/package.json')), 'cli.js');
  const run = spawnSync(process.execPath, [cli, 'install', browser], {
    // Gate homes (and their npx installations) are disposable, but the cache is shared.
    env: { ...process.env, PLAYWRIGHT_SKIP_BROWSER_GC: '1' },
    stdio: ['ignore', 2, 2],
    timeout: 5 * 60_000,
  });
  if (run.status !== 0) throw new Error(`playwright_browser_unavailable: ${cli} install ${browser}: ${run.error?.message ?? (run.signal || `exit ${run.status}`)}`);
}

const { executable } = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));

export function installClient(pkg, prefix, env = process.env) {
  fs.mkdirSync(prefix, { recursive: true });
  const log = path.join(prefix, 'install.log');
  const installEnv = privateGateEnv(prefix, env);
  // The private HOME would start npm with an empty cache and download the
  // whole client for every replay. Entries are checked by integrity hash.
  if (env.HOME) installEnv.npm_config_cache ??= path.join(env.HOME, '.npm');
  const runs = [];
  const run = (command, args, timeout) => {
    const result = spawnSync(command, args, { env: installEnv, encoding: 'utf8', timeout, maxBuffer: 16 << 20 });
    runs.push(`${command}\n${result.stdout || ''}\n${result.stderr || ''}${result.error ? `\n${result.error.message}` : ''}`);
    return result;
  };
  const fail = (result) => {
    // The cause comes first: a commit status keeps only 140 characters.
    throw new Error(`capture_client_install_failed: ${result.error?.message || (result.stderr || result.stdout || `exit ${result.status}`).trim().slice(-500)}: ${pkg} (${log})`);
  };
  try {
    let spec = pkg;
    const version = pkg.match(/\/releases\/download\/v(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\//)?.[1];
    if (version && pkg === releasePackage({ name: executable, version })) {
      // GitHub redirects release assets to signed URLs. Slow transfers can
      // exhaust npm's install deadline; fetch the exact asset once so npm
      // can resolve it locally and retry without restarting the transfer.
      spec = path.join(path.resolve(prefix), 'client.tgz');
      const download = run('curl', [
        '-q', '-fsSL', '--proto', '=https', '--proto-redir', '=https', '--connect-timeout', '30',
        '--speed-limit', '1024', '--speed-time', '60', '--max-time', '600', '--retry', '1', '--output', spec, '--', pkg,
      ], 15 * 60_000);
      if (download.status !== 0) fail(download);
    }
    const install = () => run('npm', ['install', '--prefix', prefix, '--no-audit', '--no-fund', '--logs-dir', path.join(prefix, 'npm-logs'), '--', spec], 5 * 60_000);
    const first = install();
    if (first.status !== 0) {
      const retry = install();
      if (retry.status !== 0) fail(retry);
    }
  } finally {
    fs.rmSync(installEnv.HOME, { recursive: true, force: true });
    fs.writeFileSync(log, runs.join('\n---\n'));
  }
  const entry = path.join(prefix, 'node_modules', '.bin', executable);
  if (!fs.existsSync(entry)) throw new Error(`capture_client_missing_entry: ${entry} (${log})`);
  return entry;
}

export function clientCommand(entry, ...args) {
  return [process.execPath, script, entry, ...args];
}

const missingBrowser = (text) => String(text || '').split('\n').find((line) => /browserType\.launch: Executable doesn't exist|browser-unavailable:|playwright_browser_unavailable:/.test(line))?.trim();

export function rethrowMissingBrowser(error) {
  const reason = missingBrowser(error.message);
  if (reason) throw new Error(`playwright_browser_unavailable: ${reason}`, { cause: error });
}

export function assertClientBrowser(run, parity, log) {
  // Compare may catch launch errors per cell and write a report rather than crash.
  const missing = [...(parity?.pending || []).map(({ reason }) => reason), run.stderr, run.stdout].map(missingBrowser).find(Boolean);
  if (run.status === INSTALL_FAILED || missing) throw new Error(`playwright_browser_unavailable: ${missing || 'capture client browser setup failed'} (${log})`);
}

// Resolve Playwright from the installed client, not from this checkout.
// The standalone capture steps still supply a binary name via npx's PATH.
if (isEntry(import.meta.url)) {
  const [executable, ...args] = process.argv.slice(2);
  const candidateRoutes = args[0] === '--candidate-routes' ? args.splice(0, 2)[1] : null;
  let entry;
  try {
    const binary = path.isAbsolute(executable) ? executable : process.env.PATH.split(path.delimiter).map((dir) => path.join(dir, executable)).find((file) => fs.existsSync(file));
    if (!binary) throw new Error(`${executable} not on PATH`);
    entry = fs.realpathSync(binary);
    installChromium(entry, 'chromium');
    // A cache entry can be marked installed even if its executable is gone.
    // Check before capture/compare can turn a launch failure into partial evidence.
    const { chromium } = createRequire(entry)('playwright');
    await (await chromium.launch()).close();
  } catch (error) {
    console.error(missingBrowser(error.message) || `playwright_browser_unavailable: ${error.message}`);
    process.exit(INSTALL_FAILED);
  }
  const command = args[0] === '--scoped-compare'
    ? [fileURLToPath(new URL('./scoped-compare.mjs', import.meta.url)), entry, ...args.slice(1)]
    : [entry, ...args];
  const run = candidateRoutes
    ? spawnSync(process.execPath, ['--import', new URL('./candidate-routes.mjs', import.meta.url).href, ...command], {
      stdio: 'inherit', env: { ...process.env, IMPORT_LOOP_CANDIDATE_ROUTES: candidateRoutes, IMPORT_LOOP_CLIENT_ENTRY: entry },
    })
    : spawnSync(process.execPath, command, { stdio: 'inherit' });
  if (run.error) throw run.error;
  process.exitCode = run.status ?? 2;
}
