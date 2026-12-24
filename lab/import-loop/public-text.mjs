// What the loop may say in public about the site it imports.
//
// The sites in sites.json are public demos and keep their URL. Any other site
// is named on GitHub only by an opaque id, `site-<12 hex>`: an HMAC of its
// canonical URL, keyed with a secret that stays in the runs directory, so a
// guessed URL cannot be confirmed against an id.
//
// `redact` is the one function that replaces names. A step declares the site it
// works on (`declareSite`), and gh.mjs passes every GitHub write through
// `publicArgv`, which refuses to send text while no site is declared: a new
// write cannot skip it. Files in the runs directory keep the real URL.
import { createHmac, randomBytes } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { domainToUnicode } from 'node:url';

// Source-site identity, not the WordPress path or a comparison route. Keep the
// path and query; URL normalizes the scheme, host, port and empty HTTP path.
export function canonicalSiteUrl(value) {
  if (typeof value !== 'string') return null;
  try {
    const url = new URL(value);
    url.hash = '';
    return url.href;
  } catch { return null; }
}

const bareHost = (url) => new URL(url).hostname.toLowerCase().replace(/^www\./, '');
const sitePath = (url) => { const { pathname, search } = new URL(url); return search ? pathname + search : pathname.replace(/\/+$/, ''); };
const demoKey = (url) => bareHost(url) + sitePath(url);
const demos = Object.values(JSON.parse(fs.readFileSync(new URL('./sites.json', import.meta.url), 'utf8'))).map((site) => site.url).filter(Boolean);
const DEMOS = new Set(demos.map(demoKey));
const DEMO_HOSTS = new Set(demos.map(bareHost));
const named = (url) => { const site = canonicalSiteUrl(url); return site && new URL(site).hostname && !DEMOS.has(demoKey(site)) ? site : null; };

export const siteId = (url, secret) => `site-${createHmac('sha256', secret).update(canonicalSiteUrl(url)).digest('hex').slice(0, 12)}`;

// --- The name label -----------------------------------------------------------

// Host labels that name a purpose, a registry's second level or a platform.
const GENERIC = new Set(`www m en app web shop store blog my dev staging preview co com org net gov edu ac
  wixsite squarespace myshopify wordpress wpcomstaging webflow weebly godaddysites blogspot github gitlab netlify vercel pages lovable bolt base44
  replit framer carrd odoo jimdosite strikingly bigcartel tumblr`.split(/\s+/));
// Ordinary words: those of site pages and code, and those of the loop's own
// markers and prose, which its readers parse.
const ORDINARY = new Set(`about accept acceptance agency agent apartment approach architect architecture article artist author automattic bakery beauty
  block blocker blocks body book books boxes brand business button cafe canvas capture care cell cells check checks choir church class classic clinic coffee
  color column commerce company compose construction consulting contact content cook corpus creative data decision dental design designer desktop detail
  digital doctor document editor education element engine error event events evidence exception failure fashion file finding fitness flower flowers food
  footer form frame from function gallery garden global grid group guidance head header health heading height home homeboy hotel html image images import
  imported importer index instance interior invalid issue journal kitchen landing layout learning lesson liberation library link links list lodge loop
  magazine main market markup massage media menu mobile modern music navigation news null number object office online page painting parity partner pass
  path pattern photo photography photos plugin portfolio post posts poster predicate product production products profile project projects property
  reduced refuted regressed reproduce reroute rerouted restaurant return review route salon school script section service services signature simple site
  sites size slider source space sport sports state static status stream string studio style styles subject success summary table tabs template test text
  theme title tools training transformer travel true trunk value video viewport visual website wedding weight widget width wood world wrapper yoga`.split(/\s+/));

const hostLabels = (host) => (/^[\d.]+$|:|^localhost$/.test(host) ? []
  : host.replace(/\.[^.]*$/, '').split('.').filter((label) => label && !GENERIC.has(label)));
const segmentOnly = (label) => label.length < 4 || ORDINARY.has(label);

// --- Matching -----------------------------------------------------------------

const literal = (char) => char.replace(/[.*+?^${}()|[\]\\/-]/g, '\\$&');
// A character as written, percent-encoded (once or more), or as JSON's `\/`.
const spelledChar = (char) => (/[\x00-\x7f]/.test(char)
  ? `(?:${char === '/' ? '\\\\?\\/' : literal(char)}|%(?:25)*${char.charCodeAt(0).toString(16).padStart(2, '0')})`
  : `(?:${char}|${encodeURIComponent(char)})`);
const spelled = (text) => [...text].map(spelledChar).join('');
// A name starts where no letter or digit touches it. A percent escape or a
// string escape before it (`%2F`, `\n`) ends in one but is no word.
const START = '(?<=^|[^A-Za-z0-9]|%[0-9A-Fa-f]{2}|\\\\[nrt])';
const END = '(?![A-Za-z0-9])';
const SCHEME = `(?:http(?:s|%73)?${spelled(':')})?${spelled('//')}`;

// Never rewritten by a name label: GitHub references, the loop's markers with
// their keys and signatures, which its readers parse, and ids already in place.
const KEPT = ['https?:\\/\\/github\\.com\\/[\\w.-]+\\/[\\w.-]+', '[\\w.-]+\\/[\\w.-]+#\\d+', '<!-- (?:import-loop|homeboy):[\\w-]+',
  '"(?:site|from|signature|path|instance|head|regressed|lines|cells)":', 'Loop signature: `[0-9a-f]+`', 'site-[0-9a-f]{12}(?![0-9a-f])'].join('|');

// The name label rule. A bare label is replaced only where it stands as a whole:
// - as a whole token: no letter or digit touches it. `example-bakery-logo.png`
//   loses the name; `example-bakeryware` is another word and stays;
// - a label under four letters or an ordinary word (`art`, `menu`) only as a
//   whole segment of a rooted path (`/menu/`): elsewhere it is just that word.
const labelMatch = (label) => new RegExp(`${KEPT}|(${segmentOnly(label)
  ? `(?<=(?:^|[\\s"'\`(=|])(?:\\/[^\\s"'\`<>/]+)*\\/)${spelled(label)}(?=[/?#"'\`\\s),|]|$)`
  : `${START}${spelled(label)}${END}`})`, 'gi');

const compiled = new Map();
function patterns(url) {
  if (compiled.has(url)) return compiled.get(url);
  const host = bareHost(url), hosts = [...new Set([host, domainToUnicode(host) || host])];
  const www = `(?:${spelled('www.')})?`;
  const origin = `${START}(?:${SCHEME})?${www}(?:${hosts.map(spelled).join('|')})${END}(?:(?::|%(?:25)*3a)\\d+)?`;
  // The slash that ends a bare site URL goes with it; one before a route stays.
  const slash = `(?:${spelled('/')}(?![\\w.%~?#-]))?`;
  const own = sitePath(url), shared = DEMO_HOSTS.has(host);
  // A URL cut short inside the host (evidence is length-limited).
  const cut = [...host].slice(4, -1).reduceRight((rest, char) => `(?:${spelledChar(char)}${rest})?`, '');
  const result = {
    // On a demo's host only the site's whole URL names it.
    full: own ? new RegExp(`${origin}${spelled(own)}(?![\\w-])${slash}`, 'gi') : shared ? new RegExp(`${origin}(?!\\/?[\\w%~?-])${slash}`, 'gi') : null,
    host: shared ? [] : [new RegExp(`${origin}${slash}`, 'gi'), new RegExp(`${START}${SCHEME}${www}${spelled(host.slice(0, 4))}${cut}(?![\\w.%-])`, 'gi')],
    labels: shared ? [] : [...new Set(hosts.flatMap(hostLabels))].map((label) => ({ certain: !segmentOnly(label), match: labelMatch(label) })),
  };
  compiled.set(url, result);
  return result;
}

// `text` with `site` (a URL) named by its id, or unchanged for a public demo.
// `certain` leaves out labels that may be just a word, for a check that refuses
// text instead of rewriting it.
export function redact(text, { site, secret, certain = false }) {
  const url = named(site);
  if (!url) return String(text);
  const id = siteId(url, secret), { full, host, labels } = patterns(url);
  let out = String(text);
  for (const pattern of [full, ...host]) if (pattern) out = out.replace(pattern, id);
  for (const label of labels) if (label.certain || !certain) out = out.replace(label.match, (found, name) => (name === undefined ? found : id));
  return out;
}

// Where a unified diff's added lines, or the path of a file it adds or renames,
// name the site: [{ file, line }], `line` null for a path.
export function namesInDiff(diff, options) {
  const names = (text) => redact(text, { ...options, certain: true }) !== text;
  const found = [];
  let file = null, added = false, line = 0, before = 0, after = 0;
  for (const text of String(diff).split('\n')) {
    if (before > 0 || after > 0) {
      if (text.startsWith('+')) { if (names(text.slice(1))) found.push({ file, line }); line++; after--; }
      else if (text.startsWith('-')) before--;
      else if (!text.startsWith('\\')) { line++; before--; after--; }
      continue;
    }
    const hunk = text.match(/^@@ -\d+(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/);
    if (hunk) { before = Number(hunk[1] ?? 1); line = Number(hunk[2]); after = Number(hunk[3] ?? 1); }
    else if (text.startsWith('diff --git ')) added = false;
    else if (text.startsWith('new file mode')) added = true;
    else if (text.startsWith('rename to ') && names(text.slice(10))) found.push({ file: text.slice(10), line: null });
    else if (text.startsWith('+++ ')) { file = text.slice(4).replace(/^"?b\//, '').replace(/"?\t?$/, ''); if (added && names(file)) found.push({ file, line: null }); }
  }
  return found;
}

// --- The running step's site --------------------------------------------------

export const SITE_SECRET = 'site-id-secret';
// One file in the runs directory, created once: written whole under a private
// name, then linked into place, which fails if another step got there first.
export function siteSecret(runs) {
  const file = path.join(runs, SITE_SECRET);
  if (!fs.existsSync(file)) {
    const staged = `${file}.${process.pid}`;
    fs.writeFileSync(staged, randomBytes(32).toString('hex'), { flag: 'wx', mode: 0o600 });
    try { fs.linkSync(staged, file); } catch (error) { if (error.code !== 'EEXIST') throw error; } finally { fs.rmSync(staged, { force: true }); }
  }
  const secret = fs.readFileSync(file, 'utf8').trim();
  if (!/^[0-9a-f]{64}$/.test(secret)) throw new Error(`site_id_secret_invalid: ${file}`);
  return secret;
}

let declared = null;
// The site this process works on and the runs directory that holds the secret.
// A step that works on public demos alone declares `site: null`.
export function declareSite({ site, runs }) {
  declared = named(site) ? { site: named(site), secret: siteSecret(runs) } : {};
}
// The id the declared site is posted under, null for a demo or another site.
export const publicId = (url = declared?.site) => (declared?.site && canonicalSiteUrl(url) === declared.site ? siteId(url, declared.secret) : null);
export const publicText = (text) => (declared?.site ? redact(text, declared) : String(text));
export const publicDiffNames = (diff) => (declared?.site ? namesInDiff(diff, declared) : []);
// What a Cook is told about naming the site: nothing for a public demo.
export const namingRule = () => (publicId() ? [`- The imported site is private. Do not name it in code, tests, fixtures, comments, commits, branch names, or the pull request's title and body: not its URL, its host or the name in its host. Write \`${publicId()}\` where the site must be named, and use an invented host such as \`example-bakery.test\` in tests. The loop refuses a change whose added lines name the site.`] : []);

// --- GitHub writes ------------------------------------------------------------

const READS = { search: null, auth: null, run: ['list', 'view', 'download', 'watch'], repo: ['view', 'list', 'clone'], release: ['view', 'list', 'download'],
  issue: ['view', 'list', 'status'], pr: ['view', 'list', 'status', 'diff', 'checks', 'checkout'] };
const FIELD = /^(-f|-F|--field|--raw-field|--input)(=|$)/;
function isRead(argv) {
  const [command, action] = argv;
  if (command === 'api') {
    const at = argv.findIndex((arg) => /^(-X|--method)(=|$)/.test(arg));
    const method = at < 0 ? null : (argv[at].split('=')[1] ?? argv[at + 1]);
    return method ? method.toUpperCase() === 'GET' : !argv.some((arg) => FIELD.test(arg));
  }
  return Object.hasOwn(READS, command) && (READS[command] === null || READS[command].includes(action));
}

// A gh command line as it may be sent: a write's text and text files carry the
// site's id. What addresses the write (its target, repository, a status's state
// and context) stays.
export function publicArgv(argv) {
  if (isRead(argv)) return argv;
  const api = argv[0] === 'api';
  const file = api ? /^--input(?:=|$)/ : /^(?:-F|--body-file|--notes-file)(?:=|$)/;
  const text = (value) => {
    if (!declared) throw new Error(`gh_site_undeclared: \`gh ${argv.slice(0, 2).join(' ')}\` sends text before declareSite named the site it is about`);
    return publicText(value);
  };
  const published = (source) => {
    if (source === '-') throw new Error('gh_text_from_stdin: pass the text or a file');
    const out = `${source}.public`;
    fs.writeFileSync(out, text(fs.readFileSync(source, 'utf8')));
    return out;
  };
  return argv.map((arg, n) => {
    const flag = argv[n - 1] ?? '';
    if (n < 2 || flag === '-R' || flag === '--repo') return arg;
    if (file.test(flag) && !flag.includes('=')) return published(arg);
    if (file.test(arg) && arg.includes('=')) return `${arg.slice(0, arg.indexOf('=') + 1)}${published(arg.slice(arg.indexOf('=') + 1))}`;
    if (/^-[A-Za-z]$|^--[\w-]+$/.test(arg) || /^https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/(issues|pull)\/\d+$/.test(arg) || /^\d+$/.test(arg)) return arg;
    if (api && (/^(state|context|sha)=/.test(arg) || ['-X', '--method', '-H', '--header', '-q', '--jq', '--hostname'].includes(flag))) return arg;
    if (api && /^(-F|--field)$/.test(flag) && /^[^=]*=@/.test(arg)) throw new Error('gh_field_from_file: pass the text with -f');
    return text(arg);
  });
}
