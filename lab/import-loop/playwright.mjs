import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { isEntry } from './entry.mjs';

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

export function clientCommand(pkg, executable, ...args) {
  return ['--yes', `--package=${pkg}`, '--', 'node', script, executable, ...args];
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

// Run inside npx's package environment. Resolve from the actual client, not
// this checkout or another Playwright CLI on PATH.
if (isEntry(import.meta.url)) {
  const [executable, ...args] = process.argv.slice(2);
  let entry;
  try {
    const binary = process.env.PATH.split(path.delimiter).map((dir) => path.join(dir, executable)).find((file) => fs.existsSync(file));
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
    ? [fileURLToPath(new URL('./bisect-compare.mjs', import.meta.url)), entry, ...args.slice(1)]
    : [entry, ...args];
  const run = spawnSync(process.execPath, command, { stdio: 'inherit' });
  if (run.error) throw run.error;
  process.exitCode = run.status ?? 2;
}
