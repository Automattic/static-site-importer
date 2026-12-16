import { execFileSync } from 'node:child_process';

// Keep these diagnostics and the retry budget in sync with git-network.sh.
// Check permanent failures first: Git also prefixes HTTP 4xx with "unable to access".
const permanent = /authentication failed|authorization failed|permission denied|access denied|could not read (username|password)|terminal prompts disabled|repository not found|couldn't find remote ref|not our ref|(returned error: |HTTP(\/[0-9.]+)? (code )?)4[0-9][0-9]([^0-9]|$)/i;
const transport = /unable to access|timed out|connection (timeout|reset|refused|closed|aborted)|failed to connect|could not resolve (host|proxy)|temporary failure in name resolution|(SSL|TLS|gnutls)[ _-](connect|error|handshake|certificate|alert|recv|read|write)|certificate verification failed|(returned error: |HTTP(\/[0-9.]+)? (code )?)5[0-9][0-9]([^0-9]|$)/i;

// These callers already use synchronous Git. Capture stderr so only the last
// attempt's diagnostics reach the caller, and never retry local Git commands.
export function gitNetwork(args, { env = process.env, quiet = false } = {}) {
  const delay = env.IMPORT_LOOP_GIT_RETRY_DELAY;
  const delayMs = /^(?:[0-9]|10)$/.test(delay) ? Number(delay) * 1000 : 1000;
  for (let attempt = 1; ; attempt++) {
    try {
      return execFileSync('git', args, { env: { ...env, LC_ALL: 'C' }, encoding: 'utf8', stdio: 'pipe' });
    } catch (error) {
      const stderr = error.stderr || '';
      if (attempt === 3 || !error.status || permanent.test(stderr) || !transport.test(stderr)) {
        if (!quiet && stderr) process.stderr.write(stderr);
        throw error;
      }
      if (delayMs) Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, attempt * delayMs);
    }
  }
}
