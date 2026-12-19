import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const tools = fileURLToPath(new URL('../', import.meta.url));

test('import measures merged trunk commits or an explicit SHA with the same SSI release', (t) => {
  const dir = mkdtempSync(join(tmpdir(), 'import-loop-engine-'));
  t.after(() => rmSync(dir, { recursive: true, force: true }));
  const upstream = join(dir, 'upstream');
  const clone = join(dir, 'clone');
  const git = (cwd, ...args) => execFileSync('git', args, { cwd, encoding: 'utf8' }).trim();
  git(dir, 'init', '-q', '-b', 'trunk', upstream);
  mkdirSync(join(upstream, 'php-transformer'));
  const commit = (code) => {
    writeFileSync(join(upstream, 'php-transformer', 'VERSION'), code);
    git(upstream, 'add', 'php-transformer');
    git(upstream, '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-qm', code);
    return git(upstream, 'rev-parse', 'HEAD');
  };
  const old = commit('before fix');
  git(dir, 'clone', '-q', upstream, clone);
  const merged = commit('merged fix');

  const runner = join(dir, 'runner');
  const capture = join(dir, 'capture');
  // The loop tools may be reached through a symlinked workspace.
  mkdirSync(join(dir, 'tools', 'gates'), { recursive: true });
  symlinkSync(join(dir, 'tools'), runner);
  mkdirSync(capture);
  for (const file of ['import-step.sh', 'git-network.sh', 'git-network.mjs', 'capture.sh', 'gh.mjs', 'import-failure.mjs', 'lib.mjs', 'studio.mjs', 'decide.mjs', 'tools-paths.mjs', 'gate-env.mjs', 'capture-dir.mjs', 'entry.mjs', 'repos.json', 'compare-client.json', 'studio.sh', 'loop.json']) cpSync(join(tools, file), join(runner, file));
  writeFileSync(join(runner, 'gh'), '#!/bin/bash\ncase "$1" in api) test "$GH_TOKEN" = fixture-token && echo fixture.tgz ;; *) exit 1 ;; esac\n', { mode: 0o755 });
  // A kept capture made by the latest release with compare-client.json's
  // options is current: the import step re-imports it without capturing again.
  const { capture_options: captureOptions } = JSON.parse(readFileSync(join(runner, 'compare-client.json')));
  writeFileSync(join(capture, 'capture-receipt.json'), JSON.stringify({ producer: { name: 'data-liberation', version: '0.42.0', package: 'fixture.tgz' }, captureOptions: { acquisition: 'browser', ...captureOptions } }));
  writeFileSync(join(runner, 'ssi-release.sh'), 'touch "$1"; echo v1.0.0\n');
  writeFileSync(join(runner, 'gates/reimport.sh'), 'set -eu\ntest -f "$SSI_ZIP"\ntest -z "${GH_TOKEN+x}${GITHUB_TOKEN+x}"\ncase "$HOME" in "$(dirname "$3")"/.gate-home-*) ;; *) exit 1 ;; esac\nmkdir -p "$3"\ncp "$1/VERSION" "$3/measured"\necho http://localhost:1234\n');
  const run = (pass, sha) => spawnSync('bash', [join(runner, 'import-step.sh'), 'https://example.com', join(dir, pass), capture, clone, ...(sha ? [sha] : [])], {
    encoding: 'utf8', env: { ...process.env, GH_TOKEN: 'fixture-token', GITHUB_TOKEN: 'fixture-token', PATH: `${runner}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: join(dir, `${pass}.json`) },
  });
  const measure = (pass, sha, expected, code) => {
    const result = run(pass, sha);
    assert.equal(result.status, 0, result.stderr);
    const output = JSON.parse(readFileSync(join(dir, `${pass}.json`)));
    assert.equal(output.blocks_engine, expected);
    assert.equal(output.ssi_release, 'v1.0.0');
    assert.equal(readFileSync(join(output.site, 'measured'), 'utf8'), code);
  };
  measure('site-p1', undefined, merged, 'merged fix');
  measure('site-p2', old, old, 'before fix');
  const remoteOnly = commit('another merged fix');
  measure('site-p3', remoteOnly, remoteOnly, 'another merged fix');
  assert.equal(git(clone, 'rev-parse', 'HEAD'), old);
  const invalid = run('site-p4', 'trunk');
  assert.equal(invalid.status, 2);
  assert.match(invalid.stderr, /expected a full Blocks Engine commit SHA/);
});
