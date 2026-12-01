import { execFileSync } from 'node:child_process';

// Shared by the editor and authoring collectors against an existing import.
// Callers parse stdout (JSON, ids), so PHP's own notices must not reach it: the
// loop's `php <bare-wp>/wp-cli.phar` (WP-CLI 2.12) prints a deprecation on
// PHP 8.5 to stdout. A `php` command sends displayed errors to stderr instead;
// a flag given after it still wins.
export function wordpressRunner(site, wpCli) {
  const [command, ...rest] = wpCli.split(/\s+/);
  const prefix = /^php[\d.]*$/.test(command.split('/').at(-1)) ? ['-d', 'display_errors=stderr', ...rest] : rest;
  return (...argv) => execFileSync(command, [...prefix, `--path=${site}`, ...argv], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], maxBuffer: Infinity }).trim();
}
