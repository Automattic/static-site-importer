import { execFileSync } from 'node:child_process';
import { setTimeout as sleep } from 'node:timers/promises';

function killGroup(pid, signal) {
  if (!pid) return;
  try { process.kill(-pid, signal); } catch (error) { if (error.code !== 'ESRCH') throw error; }
}

// Playwright can give its browser its own process group. Find those groups
// before signalling the gate, while the workers still have their parents.
function descendantGroups(pid) {
  const children = new Map();
  for (const line of execFileSync('ps', ['-e', '-o', 'pid=,ppid=,pgid='], { encoding: 'utf8' }).trim().split('\n')) {
    const [child, parent, group] = line.trim().split(/\s+/).map(Number);
    if (!children.has(parent)) children.set(parent, []);
    children.get(parent).push([child, group]);
  }
  const groups = new Set([pid]);
  const visit = (parent) => {
    for (const [child, group] of children.get(parent) ?? []) {
      if (child === group) groups.add(group);
      visit(child);
    }
  };
  visit(pid);
  return groups;
}

export async function stopProcessGroup(pid, { descendants = false } = {}) {
  if (!pid) return;
  let groups = [pid];
  if (descendants) {
    try { groups = descendantGroups(pid); } catch { /* Still stop the gate's own group. */ }
  }
  for (const group of groups) killGroup(group, 'SIGTERM');
  // Also stop grandchildren if the shell exits before its workers.
  await sleep(1000);
  for (const group of groups) killGroup(group, 'SIGKILL');
}
