// Gate processes need the toolchain, not the operator's GitHub credentials.
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { isEntry } from './entry.mjs';

export function gateImportEnv(env, home) {
  return {
    ...Object.fromEntries(Object.entries(env).filter(([key]) => !/^(GH_|GITHUB_(?:ENTERPRISE_)?TOKEN$|XDG_CONFIG_HOME$)/.test(key))),
    HOME: home,
    // Keep the installed browser binaries reachable without keeping the login home.
    ...(env.HOME && env.PLAYWRIGHT_BROWSERS_PATH === undefined ? { PLAYWRIGHT_BROWSERS_PATH: path.join(env.XDG_CACHE_HOME || path.join(env.HOME, '.cache'), 'ms-playwright') } : {}),
  };
}

export const npmCacheDir = (env = process.env) => path.resolve(env.npm_config_cache || env.NPM_CONFIG_CACHE || env.IMPORT_LOOP_NPM_CACHE || path.join(env.HOME || os.homedir(), '.npm'));

export function privateGateEnv(work, env = process.env) {
  fs.mkdirSync(work, { recursive: true });
  // Remember the caller's cache through nested private gate homes.
  return { ...gateImportEnv(env, fs.mkdtempSync(path.join(path.resolve(work), '.gate-home-'))), IMPORT_LOOP_NPM_CACHE: npmCacheDir(env) };
}

// Shell entry points use the same boundary as Node callers.
if (isEntry(import.meta.url)) {
  const [, , work, command, ...args] = process.argv;
  const run = spawnSync(command, args, { env: privateGateEnv(work), stdio: 'inherit' });
  if (run.error) throw run.error;
  process.exitCode = run.status ?? 1;
}
