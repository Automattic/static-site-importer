#!/usr/bin/env node
// The loop's one way to reach GitHub through `gh`, and its one retry policy.
//
// A loop runs for days and GitHub's API fails transiently now and then (a 502,
// a TLS handshake timeout). A transient failure retries with bounded
// exponential backoff, then fails with the last error; any other failure (a
// 404, an authentication error) fails at once.
//
// Every write leaves here with the imported site's name replaced by its id
// (public-text.mjs `publicArgv`), whoever wrote the text.
//
// lib.mjs's `gh` is `ghRunner()`. Shell steps run `node gh.mjs <gh args...>`:
// it runs gh with the same policy, passing gh's stdout through and, on
// failure, its stderr and exit status.

import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';
import { publicArgv } from './public-text.mjs';

// HTTP 5xx, 429 and secondary rate limits, and network failures. 4xx other
// than 429 (outside a secondary rate limit) and auth errors are not here.
const TRANSIENT = /HTTP 5\d\d|HTTP 429|secondary rate limit|Server Error|Bad Gateway|Service Unavailable|Gateway Time-?out|TLS handshake timeout|i\/o timeout|timeout awaiting response|connection (reset|refused)|unexpected EOF|EOF$|no such host/im;

export const GH_ATTEMPTS = 5;
// Waits between attempts: 4s, 8s, 16s, 32s.
export const ghBackoff = (attempt) => 2000 * 2 ** attempt;
const sleepSync = (ms) => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, ms);

export const ghErrorText = (error) => `${error?.stderr ?? ''}\n${error?.message ?? error ?? ''}`;
export const isTransientGhError = (error) => TRANSIENT.test(ghErrorText(error));

const execGh = (argv) => execFileSync('gh', argv, { encoding: 'utf8', maxBuffer: 64 << 20, stdio: ['ignore', 'pipe', 'pipe'] });

// A gh caller with the retry policy over `run` (argv => stdout, throwing on failure).
export function ghRunner({ run = execGh, attempts = GH_ATTEMPTS, backoff = ghBackoff, sleep = sleepSync, onRetry = () => {} } = {}) {
  return (...given) => {
    const argv = publicArgv(given);
    for (let attempt = 1; ; attempt++) {
      try {
        return run(argv);
      } catch (error) {
        if (attempt >= attempts || !isTransientGhError(error)) throw error;
        onRetry(error, attempt);
        sleep(backoff(attempt));
      }
    }
  };
}

// Compare real paths: the loop tools may be reached through a symlink.
const isMain = () => { try { return fs.realpathSync(process.argv[1]) === fs.realpathSync(fileURLToPath(import.meta.url)); } catch { return false; } };
if (process.argv[1] && isMain()) {
  const gh = ghRunner({ onRetry: (error, attempt) => process.stderr.write(`gh: transient failure (attempt ${attempt}/${GH_ATTEMPTS}), retrying: ${String(error.stderr || error.message).trim().split('\n').pop()}\n`) });
  try {
    process.stdout.write(gh(...process.argv.slice(2)));
  } catch (error) {
    process.stderr.write(String(error.stderr || error.message));
    process.exit(typeof error.status === 'number' && error.status > 0 ? error.status : 1);
  }
}
