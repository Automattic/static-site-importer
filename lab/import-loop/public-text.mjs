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
// The canonical URL of a site that is no public demo, else null.
export const privateSite = (url) => { const site = canonicalSiteUrl(url); return site && new URL(site).hostname && !DEMOS.has(demoKey(site)) ? site : null; };

// Uploaded sites have an opaque identity assigned when they are staged. It
// travels with the site, independent of the runner's site-id secret.
export const uploadId = (url) => /^https:\/\/(site-[a-f0-9]{12})\.upload\.invalid\/$/.exec(url)?.[1];
export const siteId = (url, secret) => uploadId(canonicalSiteUrl(url)) ?? `site-${createHmac('sha256', secret).update(canonicalSiteUrl(url)).digest('hex').slice(0, 12)}`;

// --- The site's names ---------------------------------------------------------

// Host labels that name a purpose, a registry's second level or a platform.
const GENERIC = new Set(`www m en app web shop store blog my dev staging preview co com org net gov edu ac
  wixsite squarespace myshopify wordpress wpcomstaging webflow weebly godaddysites blogspot github gitlab netlify vercel pages lovable bolt base44
  replit framer carrd odoo jimdosite strikingly bigcartel tumblr`.split(/\s+/));
// Titles that name no site, among them the names the importer falls back to.
const UNNAMED = new Set('home homepage frontpage welcome index untitled default main site mysite website importedsite generatedwordpresswebsite'.split(' '));
const ORDINARY = new Set(fs.readFileSync(new URL('./ordinary-words.txt', import.meta.url), 'utf8').replace(/^#.*$/gm, '').split(/\s+/));
// An ordinary word, also inflected (`bakeries`, `cooking`), or a number.
const ordinary = (word) => /^\d*$/.test(word) || ORDINARY.has(word)
  || [[/ies$/, 'y'], [/e?s$/, ''], [/s$/, ''], [/(?:ed|ing|ly)$/, ''], [/(?:ed|ing)$/, 'e']].some(([end, stem]) => end.test(word) && ORDINARY.has(word.replace(end, stem)));

// Letters no Unicode decomposition reduces to a base letter.
const LIGATURES = { ß: 'ss', æ: 'ae', œ: 'oe', ø: 'o', ł: 'l', đ: 'd', ı: 'i' };
// Lower case, without accents.
const fold = (text) => text.toLowerCase().normalize('NFD').replace(/\p{M}/gu, '').replace(/[ßæœøłđı]/g, (letter) => LIGATURES[letter]);
const words = (text) => fold(text).split(/[^\p{L}\p{N}'’]+/u).map((word) => word.replace(/^['’]+|['’]+$/g, '')).filter(Boolean);
const compactOf = (text) => fold(text).replace(/[^\p{L}\p{N}]/gu, '');
const hostLabels = (host) => (/^[\d.]+$|:|^localhost$/.test(host) ? []
  : host.replace(/\.[^.]*$/, '').split('.').filter((label) => label && !GENERIC.has(label)));

// The names a site goes by, and how each is matched. `names` are those the
// import itself uses (imported-names.mjs): the site title, first, then the
// capture's title, the theme name and the theme slug, which the generated class
// names carry. Without them only the host's label is known.
//
// A name is compared without case, accents or separators, so `examplebakery`,
// `example-bakery`, `Example%20Bakery` and `Éxample Bakery` are one name:
// - a distinctive name (eight letters or more, and not made of ordinary words
//   alone unless it is the host's label) matches wherever it is written, also
//   inside a longer word, and the whole word around it goes with it:
//   `examplebakerycommunity99747` leaves nothing of the name;
// - a shorter name, or a title made of ordinary words, only as a whole token: no
//   letter or digit touches it. `acme-logo.png` loses the name, `acmeware` stays;
// - a name under four letters or a single ordinary word (`art`, `menu`) only as
//   a whole segment of a rooted path (`/menu/`): elsewhere it is just that word.
//
// One word of a several-word title is a name on its own only when it has four
// letters or more and is not an ordinary word (ordinary-words.txt): "Quillmere
// Bakery" is also named by "Quillmere", never by "Bakery". A title that carries
// a tagline ("Quillmere Bakery | Bread in Oakham") gives the words of the part
// that is the site title or holds the host's label; only when no part does, of
// every part.
//
// `certain` marks what a check may refuse text for instead of rewriting it: not
// a name that may be just ordinary words.
function siteNames(url, names) {
  const found = new Map();
  const add = (parts, host = false) => {
    const pieces = parts.flatMap((part) => part.split(/['’]/)).filter(Boolean), compact = pieces.join('');
    if (!host && (UNNAMED.has(compact) || GENERIC.has(compact) || /^\d*$/.test(compact))) return;
    const single = compact.length < 4 || ordinary(compact);
    const certain = !single && (host || !parts.every((part) => ordinary(part.replace(/['’]/g, ''))));
    // Chinese, Japanese and Thai write no space between words.
    const unspaced = /[\p{sc=Han}\p{sc=Hira}\p{sc=Kana}\p{sc=Thai}]/u.test(compact);
    const rule = unspaced && compact.length > 2 ? 'unspaced' : single ? 'segment' : certain && compact.length >= 8 ? 'inside' : 'token';
    const known = found.get(compact) ?? { compact, breaks: new Set(), certain: false, rule };
    pieces.reduce((at, piece) => { if (at) known.breaks.add(at); return at + piece.length; }, 0);
    if (certain && !known.certain) Object.assign(known, { certain, rule });
    found.set(compact, known);
  };
  const host = bareHost(url), labels = [...new Set([host, domainToUnicode(host) || host])].flatMap(hostLabels);
  // On a demo's host the labels are the demo's.
  if (!DEMO_HOSTS.has(host)) for (const label of labels) add(words(label), true);
  const titles = names.map((name) => ({ name, parts: name.split(/\s+[-–—|·•:]\s+|:\s+|\s+\|\s*/u).filter((part) => compactOf(part)) })).filter(({ parts }) => parts.length);
  const isSite = (part) => {
    const compact = compactOf(part);
    return labels.map(compactOf).some((label) => label.length > 3 && (compact.includes(label) || (compact.length > 3 && label.includes(compact))
      || words(part).some((word) => word.length > 3 && !ordinary(word) && label.includes(word))));
  };
  const parts = titles.flatMap((title) => title.parts);
  const own = [...(titles[0]?.parts.length === 1 ? titles[0].parts : []), ...parts.filter(isSite)];
  for (const { name } of titles) add(words(name));
  for (const part of parts) if (own.includes(part) || !words(part).every(ordinary)) add(words(part));
  for (const part of own.length ? own : parts) {
    if (!/\s/.test(part.trim())) continue;
    for (const word of words(part)) if (word.length > 3 && !ordinary(word.replace(/['’]/g, ''))) add([word]);
  }
  return [...found.values()].filter(({ compact }) => compact).sort((x, y) => y.compact.length - x.compact.length);
}

// --- Matching -----------------------------------------------------------------

const literal = (char) => char.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&');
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
// their keys and signatures, which its readers parse, demo URLs and ids already
// in place.
const KEPT = [`https?:\\/\\/(?:${[...DEMO_HOSTS].map(literal).join('|')})(?![\\w.-])[^\\s"'<>\`]*`, 'https?:\\/\\/github\\.com\\/[\\w.-]+\\/[\\w.-]+', '[\\w.-]+\\/[\\w.-]+#\\d+', '<!-- (?:import-loop|homeboy):[\\w-]+',
  '"(?:site|from|signature|path|instance|head|regressed|lines|cells)":', 'Loop signature: `[0-9a-f]+`', 'site-[0-9a-f]{12}(?![0-9a-f])'].join('|');

// Each base letter's accented forms.
const ACCENTED = {};
for (const [from, to] of [[0xc0, 0x24f], [0x1e00, 0x1eff]]) for (let code = from; code <= to; code++) {
  const char = String.fromCharCode(code), base = fold(char);
  if (/^[a-z]$/.test(base)) (ACCENTED[base] ??= []).push(char);
}
// A character percent-encoded (once or more) or as JSON's `\u00e9`.
const escaped = (char) => `${encodeURIComponent(char).replaceAll('%', '%(?:25)*')}|\\\\u${char.charCodeAt(0).toString(16).padStart(4, '0')}`;
// A letter of a name in any spelling: plain, accented, or its accented forms
// escaped (those of Latin-1 and Latin Extended-A) or as an HTML entity.
const letterOf = (letter) => {
  const accented = ACCENTED[letter] ?? [], common = accented.filter((char) => char < '\u0180');
  if (/^[0-9]$/.test(letter)) return letter;
  if (!/^[a-z]$/.test(letter)) return `(?:${letter}\\p{M}?|${escaped(letter)})`;
  if (!common.length) return `[${letter}${accented.join('')}]\\p{M}?`;
  return `(?:[${letter}${accented.join('')}]\\p{M}?|(?=[%\\\\])(?:${common.map(escaped).join('|')})|&${letter}(?:acute|grave|circ|uml|tilde|cedil|ring|slash|caron);)`;
};
const GAP = '(?:[-_+\\s–—]|%(?:25)*(?:20|2D|5F)|%(?:25)*C2%(?:25)*A0|&nbsp;|\\\\u00a0)';
// Between two words of a name: also its punctuation, plain or escaped.
const BREAK = `(?:${GAP}|[&'’|·•:,.]|%(?:25)*(?:26|27)|&(?:amp|apos|rsquo|#0?3[89]|#x27|#8217);|\\\\u(?:002[67]|201[349])){0,4}`;
const DOUBLE = { ss: 'ßẞ', ae: 'æÆ', oe: 'œŒ' };
// `gap` is what may stand between two letters of one word.
function spelledName(name, breaks, gap) {
  const letters = [...name], before = (n) => (n === 0 ? '' : breaks.has(n) ? BREAK : gap);
  let out = '';
  for (let n = 0; n < letters.length; n++) {
    const ligature = !breaks.has(n + 1) && DOUBLE[letters[n] + letters[n + 1]];
    out += before(n) + (ligature ? `(?:[${ligature}]|${letterOf(letters[n])}${gap}${letterOf(letters[++n])})` : letterOf(letters[n]));
  }
  return out;
}

const WORD = '[\\p{L}\\p{N}\\p{M}]';
const WORD_START = `(?:(?<!${WORD})|(?<=%[0-9A-F]{2}|\\\\[nrtbf]|\\\\u[0-9A-F]{4}))`;
function nameMatch({ compact, breaks, rule }) {
  const name = spelledName(compact, breaks, '');
  if (rule === 'unspaced') return name;
  if (rule === 'segment') return `(?<=(?:^|[\\s"'\`(=|])(?:\\/[^\\s"'\`<>/]+)*\\/)${name}(?=[/?#"'\`\\s),|]|$)`;
  if (rule === 'token') return `${WORD_START}${name}(?!${WORD})`;
  // Split at any letter, for a host's label does not say where its words end:
  // only from a word's start, or the end of one word and the next would do.
  return `${name}|${WORD_START}${spelledName(compact, breaks, `${GAP}?`)}`;
}

// Where the whole word around text[from, to) starts and ends. An escape before
// it (`%2F`, `\n`, `\u003c`) ends in a letter or digit but is no part of it.
function wholeWord(text, from, to) {
  const before = text.slice(Math.max(0, from - 200), from);
  const run = before.match(/[\p{L}\p{N}\p{M}]+$/u)?.[0] ?? '';
  const mark = before.at(-run.length - 1);
  const escape = !run ? '' : mark === '%' ? run.match(/^(?:25)*[0-9a-f]{2}/i)?.[0] ?? '' : mark === '\\' ? run.match(/^(?:u[0-9a-f]{4}|[nrtbf])/i)?.[0] ?? '' : '';
  const after = /[\p{L}\p{N}\p{M}]*/uy;
  after.lastIndex = to;
  return [from - run.length + escape.length, to + after.exec(text)[0].length];
}

function replaceNames(text, { rules, any, match }, id) {
  if (!match) return text;
  let out = '', done = 0;
  // Few lines hold a name: one cheap search finds them, and only they are read
  // by the full rules.
  any.lastIndex = 0;
  for (let hit; (hit = any.exec(text));) {
    const start = Math.max(done, text.lastIndexOf('\n', hit.index) + 1), last = text.indexOf('\n', any.lastIndex);
    const stop = last < 0 ? text.length : last;
    out += text.slice(done, start) + replaceInLines(text.slice(start, stop), rules, match, id);
    done = any.lastIndex = stop;
  }
  return out + text.slice(done);
}
function replaceInLines(text, rules, match, id) {
  let out = '', done = 0;
  match.lastIndex = 0;
  for (let found; (found = match.exec(text));) {
    const n = found.findIndex((group, index) => index > 0 && group !== undefined);
    if (n < 0) continue;
    const end = found.index + found[0].length;
    const [from, to] = rules[n - 1] === 'inside' ? wholeWord(text, found.index, end) : [found.index, end];
    out += text.slice(done, Math.max(done, from)) + id;
    done = match.lastIndex = to;
  }
  return out + text.slice(done);
}
const nameRules = (names) => ({
  rules: names.map(({ rule }) => rule),
  any: names.length ? new RegExp(names.map((name) => spelledName(name.compact, name.breaks, name.rule === 'inside' ? `${GAP}?` : '')).join('|'), 'giu') : null,
  match: names.length ? new RegExp(`${KEPT}|${names.map((name) => `(${nameMatch(name)})`).join('|')}`, 'giu') : null,
});

const compiled = new Map();
function patterns(url, names, hideSharedHost) {
  const key = JSON.stringify([url, names, hideSharedHost]);
  if (compiled.has(key)) return compiled.get(key);
  const host = bareHost(url), hosts = [...new Set([host, domainToUnicode(host) || host])];
  const www = `(?:${spelled('www.')})?`;
  const origin = `${START}(?:${SCHEME})?${www}(?:${hosts.map(spelled).join('|')})${END}(?:(?::|%(?:25)*3a)\\d+)?`;
  // The slash that ends a bare site URL goes with it; one before a route stays.
  const slash = `(?:${spelled('/')}(?![\\w.%~?#-]))?`;
  const own = sitePath(url), shared = DEMO_HOSTS.has(host);
  // A URL cut short inside the host (evidence is length-limited).
  const cut = [...host].slice(4, -1).reduceRight((rest, char) => `(?:${spelledChar(char)}${rest})?`, '');
  const known = siteNames(url, names);
  const result = {
    // On a demo's host only the site's whole URL names it.
    full: own ? new RegExp(`${origin}${spelled(own)}(?![\\w-])${slash}`, 'gi') : shared ? new RegExp(`${origin}(?!\\/?[\\w%~?-])${slash}`, 'gi') : null,
    host: shared && !hideSharedHost ? [] : [new RegExp(`${origin}${slash}`, 'gi'), new RegExp(`${START}${SCHEME}${www}${spelled(host.slice(0, 4))}${cut}(?![\\w.%-])`, 'gi')],
    names: nameRules(known),
    certain: nameRules(known.filter((name) => name.certain)),
  };
  compiled.set(key, result);
  return result;
}

// `text` with `site` (a URL, also known by `names`) named by its id, or unchanged
// for a public demo. The id comes from `secret`, or is given (`id`). Every occurrence gets the same id, so a selector rewritten
// in a predicate still matches the page it was rewritten in. `certain` leaves out
// names that may be just words, for a check that refuses text instead.
export function redact(text, { site, names = [], secret, id: given, certain = false, hideSharedHost = false }) {
  const url = privateSite(site);
  if (!url) return String(text);
  const id = given ?? siteId(url, secret), known = patterns(url, names, hideSharedHost);
  let out = String(text);
  for (const pattern of [known.full, ...known.host]) if (pattern) out = out.replace(pattern, id);
  return replaceNames(out, certain ? known.certain : known.names, id);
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
// `names` are the ones its import uses (imported-names.mjs); without them only
// the host names it. A step that works on public demos alone declares `site: null`.
export function declareSite({ site, runs, names = [] }) {
  declared = { url: canonicalSiteUrl(site), runs, ...(privateSite(site) ? { site: privateSite(site), names, secret: siteSecret(runs) } : {}) };
}
// What the running step declared: `url` is null when it works on no one site.
export const declaredSite = () => declared ?? { url: null, runs: null };
// The id the declared site is posted under, null for a demo or another site.
export const publicId = (url = declared?.site) => (declared?.site && canonicalSiteUrl(url) === declared.site ? siteId(url, declared.secret) : null);
export const publicText = (text) => (declared?.site ? redact(text, declared) : String(text));
export const publicDiffNames = (diff) => (declared?.site ? namesInDiff(diff, declared) : []);
// What a Cook is told about naming the site: nothing for a public demo.
export const namingRule = () => (publicId() ? [`- The imported site is private. Do not name it in code, tests, fixtures, comments, commits, branch names, or the pull request's title and body: not its URL, its host, its title or any word that stands for them, in any spelling. The import builds the theme slug from the site's title, so generated class names, block names and file names (\`<theme slug>-…\`, \`ssi-<theme slug>\`) carry its name too: replace them with invented ones in tests. Write \`${publicId()}\` where the site must be named, and use an invented host such as \`example-bakery.test\` in tests. The loop refuses a change whose added lines name the site in any of these forms.`] : []);
// What a Cook is told about the page's content, for every site; the second line
// for a site that is no public demo.
export const contentRule = () => [
  '- Tests and fixtures use invented content with the same structure as the page. Never copy text or images from it, also not from the reduced page.',
  ...(publicId() ? ['- What you publish (code, comments, commits, the pull request\'s title and body, and so your review form) describes the defect by its structure and measurements. It never quotes the page: no HTML, text, route, asset URL or failure string from it. Only the `Decision:` line of a Cook that changes nothing is posted; the rest of that summary stays with the loop, so give the full evidence there.'] : []),
];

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
