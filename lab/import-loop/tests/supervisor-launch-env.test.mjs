// The supervisor's own tools pin a Studio CLI, which studio.mjs exports on
// load. A chain it launched admitted that path for every pass, so a chain kept
// the supervisor's Studio install instead of the one its own tools pin.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';

const loop = path.resolve(import.meta.dirname, '..');

test('the supervisor launches a chain without its own Studio CLI', () => {
  const root = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'supervisor-env-')));
  try {
    // A pinned copy of the tools with its Studio CLI beside it, as tools.sh lays out.
    const tools = path.join(root, 'pin', 'lab', 'import-loop');
    fs.cpSync(loop, tools, { recursive: true, filter: (src) => !src.includes(`${path.sep}tests`) });
    const cli = path.join(root, 'pin', '.studio-cli', 'node_modules', 'wp-studio', 'dist', 'cli');
    fs.mkdirSync(cli, { recursive: true });
    fs.writeFileSync(path.join(cli, 'main.mjs'), '');
    const bin = path.join(root, 'bin');
    fs.mkdirSync(bin);
    fs.writeFileSync(path.join(bin, 'homeboy'), '#!/bin/sh\necho \'{"data":{"entities":[]}}\'\n', { mode: 0o755 });
    const seen = path.join(root, 'launch-env');
    const launcher = path.join(root, 'launch.sh');
    fs.writeFileSync(launcher, `#!/bin/sh\necho "studio=\${IMPORT_LOOP_STUDIO-unset}" > ${seen}\necho wf-import-findings-loop-0123456789ab\n`, { mode: 0o755 });
    // A launched chain that never scored is retried: the supervisor launches.
    const runs = path.join(root, 'runs');
    fs.mkdirSync(runs);
    fs.writeFileSync(path.join(runs, '.supervisor.json'), JSON.stringify({ sites: { site: { launched: 'site-s1', instance: 'wf-import-findings-loop-ffffffffffff' } }, reported: [] }));
    const env = { ...process.env, PATH: `${bin}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: path.join(root, 'out.json') };
    delete env.IMPORT_LOOP_STUDIO;
    execFileSync('node', [path.join(tools, 'supervise.mjs'), '--sites', 'site', '--runs', runs, '--launcher', launcher, '--repo', root], { env, stdio: 'ignore' });
    assert.equal(fs.readFileSync(seen, 'utf8').trim(), 'studio=unset');
  } finally { fs.rmSync(root, { recursive: true, force: true }); }
});
