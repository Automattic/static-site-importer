import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { GH_ATTEMPTS, ghRunner, isTransientGhError } from '../gh.mjs';

// The loop's cadences run for days, and GitHub's API fails now and then
// ("TLS handshake timeout", "HTTP 502"). gh.mjs holds the one retry policy;
// a script that runs `gh` itself fails its whole step on the first one
// (corpus-pr.mjs and the release download did).
const failure = (stderr, status = 1) => Object.assign(new Error(`Command failed: gh\n${stderr}`), { stderr, status });
const TLS = 'Get "https://api.github.com/repos/Automattic/static-site-importer/releases/tags/v1.47.17": net/http: TLS handshake timeout';
const BAD_GATEWAY = 'HTTP 502: Server Error (https://api.github.com/repos/Automattic/static-site-importer/releases/assets/841699052)';
const NOT_FOUND = 'HTTP 404: Not Found (https://api.github.com/repos/Automattic/static-site-importer/releases/tags/v0.0.0)';

// A fake gh runner: each call answers with the next outcome, the last repeating.
const fakeGh = (outcomes) => {
  const calls = [];
  const sleeps = [];
  const run = (argv) => {
    const outcome = outcomes[Math.min(calls.length, outcomes.length - 1)];
    calls.push(argv);
    if (outcome instanceof Error) throw outcome;
    return outcome;
  };
  return { calls, sleeps, gh: ghRunner({ run, sleep: (ms) => sleeps.push(ms) }) };
};

const cases = [
  { name: 'a transient error then success succeeds after one retry', outcomes: [failure(TLS), 'ok\n'], result: 'ok\n', calls: 2 },
  { name: 'a 502 then success succeeds after one retry', outcomes: [failure(BAD_GATEWAY), 'ok\n'], result: 'ok\n', calls: 2 },
  { name: 'a persistent transient error fails after the bound', outcomes: [failure(BAD_GATEWAY)], error: /HTTP 502/, calls: GH_ATTEMPTS },
  { name: 'a 429 is transient', outcomes: [failure('HTTP 429: Too Many Requests'), 'ok\n'], result: 'ok\n', calls: 2 },
  { name: 'a secondary rate limit is transient', outcomes: [failure('HTTP 403: You have exceeded a secondary rate limit.'), 'ok\n'], result: 'ok\n', calls: 2 },
  { name: 'a connection reset is transient', outcomes: [failure('read tcp 10.0.0.1:443: read: connection reset by peer'), 'ok\n'], result: 'ok\n', calls: 2 },
  { name: 'an i/o timeout is transient', outcomes: [failure('dial tcp: i/o timeout'), 'ok\n'], result: 'ok\n', calls: 2 },
  { name: 'a 404 fails at once, with no retry', outcomes: [failure(NOT_FOUND), 'ok\n'], error: /HTTP 404/, calls: 1 },
  { name: 'a 403 that is not a rate limit fails at once', outcomes: [failure('HTTP 403: Resource not accessible by integration'), 'ok\n'], error: /HTTP 403/, calls: 1 },
  { name: 'an authentication error fails at once', outcomes: [failure('HTTP 401: Bad credentials (https://api.github.com/user)'), 'ok\n'], error: /HTTP 401/, calls: 1 },
  { name: 'not logged in fails at once', outcomes: [failure('To get started with GitHub CLI, please run:  gh auth login', 4), 'ok\n'], error: /gh auth login/, calls: 1 },
];

for (const c of cases) {
  test(`gh retry: ${c.name}`, () => {
    const fake = fakeGh(c.outcomes);
    if (c.error) assert.throws(() => fake.gh('api', 'repos/x'), (error) => c.error.test(error.stderr));
    else assert.equal(fake.gh('api', 'repos/x'), c.result);
    assert.equal(fake.calls.length, c.calls);
    assert.deepEqual(fake.calls[0], ['api', 'repos/x']);
    // Bounded, growing backoff between attempts; none after the last.
    assert.equal(fake.sleeps.length, c.calls - 1);
    fake.sleeps.forEach((ms, i) => assert.ok(i === 0 || ms > fake.sleeps[i - 1]));
  });
}

test('the transient classifier reads stderr and the message', () => {
  assert.ok(isTransientGhError(failure(TLS)));
  assert.ok(isTransientGhError(new Error('HTTP 503: Service Unavailable')));
  assert.ok(!isTransientGhError(failure(NOT_FOUND)));
});

test('loop scripts reach GitHub only through gh.mjs, which retries transient failures', () => {
  const dir = new URL('../', import.meta.url);
  const files = fs.readdirSync(dir).filter((f) => /\.(mjs|sh)$/.test(f) && f !== 'gh.mjs');
  const direct = files.filter((f) => {
    const text = fs.readFileSync(new URL(f, dir), 'utf8');
    if (f.endsWith('.mjs')) return /(execFileSync|spawnSync|spawn|execSync|execFile|exec)\(\s*['"]gh['"]/.test(text);
    // A shell step's gh command (outside comments) must be `node gh.mjs ...`.
    return text.split('\n').some((line) => !/^\s*#/.test(line) && /(^|[\s$(`;|&])gh\s+(api|release|pr|issue|run|search|repo)\b/.test(line));
  });
  assert.deepEqual(direct, []);
});
