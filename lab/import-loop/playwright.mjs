import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { isEntry } from './entry.mjs';
import { privateGateEnv } from './gate-env.mjs';
import { clientPackageFile } from './client-cache.mjs';
import { isUploadCapture, UPLOAD_DATE } from './upload.mjs';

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

export async function launchChromium() {
  const { chromium } = createRequire(import.meta.url)('playwright');
  try { return await chromium.launch(); }
  catch (error) {
    if (!missingBrowser(error.message)) throw error;
    installChromium();
    return chromium.launch();
  }
}

const { executable } = JSON.parse(fs.readFileSync(new URL('./compare-client.json', import.meta.url), 'utf8'));

export function installClient(pkg, prefix, env = process.env) {
  fs.mkdirSync(prefix, { recursive: true });
  const log = path.join(prefix, 'install.log');
  let packageFile;
  try { packageFile = clientPackageFile(pkg, env); }
  catch (error) {
    fs.writeFileSync(log, `${error.message}\n`);
    throw new Error(`capture_client_install_failed: ${error.message}: ${pkg} (${log})`);
  }
  const installEnv = privateGateEnv(prefix, env);
  // The private HOME would start npm with an empty cache and download the
  // whole client for every replay. Entries are checked by integrity hash.
  if (env.HOME) installEnv.npm_config_cache ??= path.join(env.HOME, '.npm');
  // Keep npm diagnostics outside the disposable HOME.
  const install = () => spawnSync('npm', ['install', '--prefix', prefix, '--no-audit', '--no-fund', '--logs-dir', path.join(prefix, 'npm-logs'), '--', packageFile], {
    env: installEnv, encoding: 'utf8', timeout: 5 * 60_000, maxBuffer: 16 << 20,
  });
  // One failed npm install would leave the whole site unmeasured; try again once.
  const runs = [install()];
  if (runs[0].status !== 0) runs.push(install());
  const run = runs.at(-1);
  fs.rmSync(installEnv.HOME, { recursive: true, force: true });
  fs.writeFileSync(log, runs.map((r) => `${r.stdout || ''}\n${r.stderr || ''}${r.error ? `\n${r.error.message}` : ''}`).join('\n--- retry ---\n'));
  // The cause comes first: a commit status keeps only 140 characters.
  if (run.status !== 0) throw new Error(`capture_client_install_failed: ${run.error?.message || (run.stderr || run.stdout || `exit ${run.status}`).trim().slice(-500)}: ${pkg} (${log})`);
  const entry = path.join(prefix, 'node_modules', '.bin', executable);
  if (!fs.existsSync(entry)) throw new Error(`capture_client_missing_entry: ${entry} (${log})`);
  return entry;
}

export function clientCommand(entry, ...args) {
  return [process.execPath, script, entry, ...args];
}

export const withUploadDate = ([program, wrapper, entry, ...args], date = UPLOAD_DATE) => [program, wrapper, entry, '--date', date, ...args];
export const forCapture = (capture, command) => isUploadCapture(capture) ? withUploadDate(command) : command;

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
  let candidateRoutes, date;
  while (['--candidate-routes', '--date'].includes(args[0])) {
    const [option, value] = args.splice(0, 2);
    if (option === '--date') date = value;
    else candidateRoutes = value;
  }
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
  const preload = (module) => ['--import', new URL(module, import.meta.url).href];
  const run = spawnSync(process.execPath, [
    ...(date ? preload('./upload-clock.mjs') : []),
    ...(candidateRoutes ? preload('./candidate-routes.mjs') : []),
    ...command,
  ], { stdio: 'inherit', env: { ...process.env, IMPORT_LOOP_CANDIDATE_ROUTES: candidateRoutes || '', IMPORT_LOOP_UPLOAD_DATE: date || '', IMPORT_LOOP_CLIENT_ENTRY: entry } });
  if (run.error) throw run.error;
  process.exitCode = run.status ?? 2;
}
