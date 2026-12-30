// The source side of a compare, shared by every comparison on this machine.
// Compare renders each frozen reference cell twice, source and candidate. A
// client with `--source-observations <dir>` stores what it observed of the
// source and reuses it while the capture, client, browser and host are the same
// (the client keys, checks and writes the entries, so parallel gates can share
// the directory). Nothing about a candidate site is ever stored.
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { studioHome } from './studio.mjs';

// In the home every loop process of this account shares: gates run under
// private HOMEs and do not know the runs directory.
export const sourceObservationsDir = () => path.join(studioHome(), 'source-observations');

// Whether the client's own help names the option. Its version cannot tell:
// v0.57.0 was released without the option while trunk, which has it, carried
// the same version. A client that cannot answer is run without it.
const supported = new Map();
function supportsSourceObservations(entry) {
  if (!supported.has(entry)) {
    const help = spawnSync(process.execPath, [entry, 'compare', '--help'], { encoding: 'utf8', timeout: 60_000 });
    supported.set(entry, help.status === 0 && /--source-observations\b/.test(help.stdout));
  }
  return supported.get(entry);
}

// The directory to pass to the installed client `entry`, or null to leave it out.
export const sourceObservationsFor = (entry) => (entry && supportsSourceObservations(entry) ? sourceObservationsDir() : null);

// Copies the client's reused/rendered/stored lines from a captured stderr to
// this step's log: a gate's compare.log goes with its scratch directory.
export function logSourceObservations(stderr) {
  for (const line of String(stderr || '').split('\n')) if (line.startsWith('[compare] source observations')) console.error(line);
}
