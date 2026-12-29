// The pages of a retained import that routes name, and the summary
// gates/compile-routes.sh prints for them.
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { isEntry } from './entry.mjs';
import { receiptRoute } from './site-metadata.mjs';

export const NOT_COVERED = 'site-wide composition (shared template parts, theme styles, route stylesheet delivery) and materialization in WordPress; the acceptance gate covers both';

const decoded = (route) => { try { return decodeURIComponent(route); } catch { return route; } };
// `/about`, `/about/`, `/about.html` and `/about/index.html` can name one page;
// an exact name wins over these.
const loose = (route) => decoded(route).replace(/(?:\/index)?\.html$/, '').replace(/\/+$/, '') || '/';

/** Each route's page id in the run (`website/about/index.html`), null when it has none. */
export function routePages(run, routes) {
  let pages;
  try { pages = Object.keys(JSON.parse(fs.readFileSync(path.join(run, 'run.json'), 'utf8')).payload.refs.pages); } catch { throw new Error('Missing or corrupt replay checkpoint: run.json'); }
  return routes.map((route) => pages.find((page) => page === route || receiptRoute(page) === decoded(route))
    ?? pages.find((page) => loose(receiptRoute(page)) === loose(route)) ?? null);
}

function resolve(run, routes) {
  const pages = routePages(run, routes);
  const unknown = routes.filter((_, index) => !pages[index]);
  if (unknown.length) throw new Error(`The retained run has no page for: ${unknown.join(', ')}`);
  return [...new Set(pages)];
}

function summarize({ out, scratch, sharedPlan, pages }) {
  const routes = pages.map((page, index) => {
    const dir = path.join(out, page);
    const read = (name) => fs.readFileSync(path.join(scratch, `${index}.${name}`), 'utf8');
    const route = { route: receiptRoute(page), page };
    if (read('status').trim() !== '0') {
      const stderr = read('stderr');
      return { ...route, error: stderr.match(/Uncaught [\w\\]+: (.*?)(?: in \S+:\d+)?$/m)?.[1] ?? (stderr.trim().slice(-500) || 'The compile process was stopped.') };
    }
    const diff = spawnSync('diff', ['-ruN', 'trunk', 'candidate'], { cwd: dir, encoding: 'utf8', maxBuffer: 2 ** 30 });
    if (diff.error || diff.status > 1) return { ...route, error: `diff failed: ${diff.error?.message ?? diff.stderr}` };
    fs.writeFileSync(path.join(dir, 'changes.diff'), diff.stdout);
    return { ...route, seconds: Math.round(JSON.parse(read('stdout')).compile_ms / 100) / 10, changed: [...diff.stdout.matchAll(/^diff -ruN .* candidate\/(.+)$/gm)].map(([, file]) => file.replace(/'$/, '')), diff: path.join(dir, 'changes.diff') };
  });
  return { shared_plan: sharedPlan, routes, not_covered: NOT_COVERED };
}

if (isEntry(import.meta.url)) {
  const [command, ...args] = process.argv.slice(2);
  try {
    if (command === 'pages') console.log(resolve(args[0], args.slice(1)).join('\n'));
    else if (command === 'summary') {
      const [out, scratch, sharedPlan, ...pages] = args;
      const summary = summarize({ out, scratch, sharedPlan, pages });
      const json = JSON.stringify(summary, null, 2);
      fs.writeFileSync(path.join(out, 'summary.json'), `${json}\n`);
      console.log(json);
      if (summary.routes.some(({ error }) => error)) process.exitCode = 1;
    } else throw new Error('Unknown compile-routes command');
  } catch (error) { console.error(`compile-routes: ${error.message}`); process.exitCode = 2; }
}
