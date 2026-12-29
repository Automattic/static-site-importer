import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';

const script = resolve('scripts/release/push-refreshed-pins.sh');

// Merge `changes` to main while the pin commit is being tested, then push it.
function pushWhileMainGains(t, changes) {
	const root = mkdtempSync(join(tmpdir(), 'refreshed-pins-'));
	t.after(() => rmSync(root, { recursive: true, force: true }));
	const run = (repo) => (...args) => execFileSync('git', ['-C', join(root, repo), '-c', 'user.name=T', '-c', 'user.email=t@example.test', ...args], { encoding: 'utf8' }).trim();
	const commit = (repo, file, content, message) => {
		writeFileSync(join(root, repo, file), content);
		run(repo)('add', '.');
		run(repo)('commit', '-qm', message);
	};
	execFileSync('git', ['init', '-q', '--bare', '-b', 'main', join(root, 'remote')]);
	for (const repo of ['release', 'other']) execFileSync('git', ['clone', '-q', join(root, 'remote'), join(root, repo)], { stdio: 'ignore' });
	const release = run('release');
	const other = run('other');
	release('checkout', '-qB', 'main');
	writeFileSync(join(root, 'release/composer.json'), '{}');
	commit('release', 'composer.lock', 'old pins', 'base');
	release('push', '-q', 'origin', 'main');
	commit('release', 'composer.lock', 'new pins', 'fix(deps): refresh Blocks Engine pins to latest release');

	other('pull', '-q', 'origin', 'main');
	for (const [file, content] of Object.entries(changes)) {
		commit('other', file, content, `fix: change ${file}`);
		other('push', '-q', 'origin', 'HEAD:main');
	}
	const outcome = execFileSync('bash', [script], {
		cwd: join(root, 'release'),
		encoding: 'utf8',
		env: { ...process.env, GIT_AUTHOR_NAME: 'T', GIT_AUTHOR_EMAIL: 't@example.test', GIT_COMMITTER_NAME: 'T', GIT_COMMITTER_EMAIL: 't@example.test' },
	}).trim();
	return { outcome, remote: run('remote'), tested: release('rev-parse', 'HEAD'), merged: other('rev-parse', 'HEAD') };
}

test('main receives the tested pin commit unchanged when a PR merges meanwhile', (t) => {
	const { outcome, remote, tested, merged } = pushWhileMainGains(t, { 'includes.php': 'new code' });
	assert.equal(outcome, 'pushed');
	assert.equal(remote('show', '-s', '--format=%P', 'main'), `${merged} ${tested}`);
	assert.equal(remote('show', 'main:composer.lock'), 'new pins');
	assert.equal(remote('show', 'main:includes.php'), 'new code');
});

test('the pin commit lands directly when main did not move', (t) => {
	const { outcome, remote, tested } = pushWhileMainGains(t, {});
	assert.equal(outcome, 'pushed');
	assert.equal(remote('rev-parse', 'main'), tested);
});

test('pins that main changed meanwhile are left alone', (t) => {
	const { outcome, remote, merged } = pushWhileMainGains(t, { 'composer.lock': 'other pins' });
	assert.equal(outcome, 'superseded');
	assert.equal(remote('rev-parse', 'main'), merged);
});
