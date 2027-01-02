// Scores a folder of sites: imports each once, compares it at every width, and
// keeps one row per site and width in its mode's JSONL. A run that stops
// continues with the missing rows. `--compare <old.jsonl> <new.jsonl>` lists
// what changed; `--table <removed.jsonl> <browser.jsonl>` pairs the modes.
import { execFile, execFileSync, spawnSync } from 'node:child_process';
import { appendFileSync, chmodSync, cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { prepareUploadImport, UPLOAD_DATE, withStaticServer } from '../import-loop/upload.mjs';
import { describeEditing, editingCounts, normalizeEditing, unmeasuredEditing } from './editing-results.mjs';

function editingSummary(sites, browser) {
  const totals = (groups) => {
    const counts = [...groups.values()].map(([row]) => editingCounts(row.editing));
    const total = (key) => counts.reduce((sum, count) => sum + Number(count[key]), 0);
    return [total('all'), `${total('passed')} of ${total('tried')}`];
  };
  const [designs, attempts] = totals(sites);
  const [browserDesigns, browserAttempts] = browser ? totals(browser) : [];
  return [
    `- Designs where every edit works: ${designs}${browser ? ` removed; ${browserDesigns} browser` : ''}`,
    `- Edits that work of all tried: ${attempts}${browser ? ` removed; ${browserAttempts} browser` : ''}`,
  ];
}

const runClient = promisify(execFile);

const matrix = path.join(path.dirname(fileURLToPath(import.meta.url)), 'run-fixture-matrix.mjs');

/** One row per width from the operator summary the matrix prints for a single site. */
export const scoreRows = (site, widths, summary, editor, rendering, editing) => widths.map((width, index) => {
  const extra = (reason) => reason.surface_id?.match(/-w(\d+)$/)?.[1];
  const gate_failure_reasons = (summary?.gate_failure_reasons ?? []).filter((reason) => reason.category !== 'visual_mismatch' || (extra(reason) ? Number(extra(reason)) === width : index === 0));
  // The other width can fail alone, so this one passes when it has no reason left.
  const alone = summary?.gate_failure_reasons?.length > 0 && !gate_failure_reasons.length;
  return scoreRow(site, width, summary && { ...summary, gate_failure_reasons, ...(alone ? { passed_fixture_count: 1 } : {}) }, editor, rendering, editing);
});

export function scoreRow(site, width, summary, editor = {}, rendering = null, editing) {
  const reasons = summary?.gate_failure_reasons ?? [];
  const visual = reasons.find((reason) => reason.category === 'visual_mismatch');
  const pixels = visual?.reason.match(/(\d+)\/(\d+) pixels/);
  // A run that failed without saying why never reached the site.
  const ran = Boolean(summary?.passed_fixture_count || reasons.length) && !reasons.some((reason) => reason.category === 'runtime_execution_failed') && !summary.not_run_fixture_count;
  return {
    site,
    width,
    status: !ran ? 'error' : summary.passed_fixture_count ? 'passed' : 'failed',
    // An exact match reports no visual reason; a run that broke has no score.
    mismatch: !ran ? null : pixels ? Number(pixels[1]) / Number(pixels[2]) : visual ? null : 0,
    invalid_blocks: editor.editor_invalid_count ?? null,
    native_rate: editor.native_conversion_rate ?? null,
    // The editor's canvas next to the published page, once per site.
    editor: rendering && { status: rendering.status, mismatch: rendering.mismatch_ratio ?? null, problems: rendering.problems ?? [] },
    ...(editing && { editing: normalizeEditing(editing) }),
    reasons: reasons.map((reason) => `${reason.category}: ${reason.reason}`.slice(0, reason.category === 'runtime_execution_failed' ? 1200 : 300)),
  };
}

/** What got worse and better between two score files, ignoring drawing noise. */
export function compareScores(before, after, tolerance = 0.001) {
  const key = (row) => `${row.site}@${row.width}`;
  const lane = (row) => row.scripts ?? 'removed';
  const old = new Map(before.map((row) => [`${lane(row)}:${key(row)}`, row]));
  const worse = [], better = [];
  let compared = 0;
  for (const row of after) {
    const was = old.get(`${lane(row)}:${key(row)}`);
    if (!was) continue;
    compared++;
    const change = `${key(row)}: ${describe(was)} -> ${describe(row)}`;
    if (rank(row) > rank(was)) worse.push(change);
    else if (rank(row) < rank(was)) better.push(change);
    else if ((row.invalid_blocks ?? 0) !== (was.invalid_blocks ?? 0)) (row.invalid_blocks > (was.invalid_blocks ?? 0) ? worse : better).push(change);
    else if (row.mismatch !== null && was.mismatch !== null && Math.abs(row.mismatch - was.mismatch) > tolerance) (row.mismatch > was.mismatch ? worse : better).push(change);
  }
  return { compared, worse, better };
}

const rank = (row) => (row.status === 'error' ? 2 : row.editor?.status === 'failed' ? 1 : 0);
const describeEditor = (row) => !row?.editor ? '?' : row.editor.status === 'passed' ? 'ok' : `**${row.editor.problems.join(', ') || 'failed'}**`;
const describe = (row) => row.status === 'error' ? 'did not run' : `${((row.mismatch ?? 0) * 100).toFixed(2)}%${row.invalid_blocks ? `, ${row.invalid_blocks} invalid blocks` : ''}${row.editor?.status === 'failed' ? `, editor: ${row.editor.problems.join(', ')}` : ''}`;
/** What the buttons of a site do, per width, with the names of those that fail. */
const describeButtons = (of) => {
  // The buttons are pressed at some of the widths only.
  of = of.filter((row) => row.controls);
  if (!of.length) return '?';
  if (of.some((row) => row.controls?.reacts === undefined)) return '?';
  const broken = [...new Set(of.flatMap((row) => row.controls.broken.map(({ label, state }) => `${label.replaceAll('|', ' ') || 'no name'} (${state.replaceAll('_', ' ')})`)))];
  const errors = new Set(of.flatMap((row) => row.controls.script_errors ?? [])).size;
  return [of.map((row) => `${row.controls.works}/${row.controls.reacts}`).join(', '), broken.slice(0, 6).join(', ') + (broken.length > 6 ? `, ${broken.length - 6} more` : ''), errors ? `${errors} script errors` : ''].filter(Boolean).join(': ');
};
/** The rows of a score file; a repeated site counts with its newest row. */
export const latestRows = (text) => [...new Map(text.split('\n').filter(Boolean).map((line) => JSON.parse(line)).map((row) => [`${row.site}@${row.width}`, row])).values()];
const readScores = (file) => latestRows(readFileSync(file, 'utf8'));

/** Keeps the pictures of a run as <site>-<width>-source.png, -candidate, -diff, <site>-editor.png and
 * <site>-editor-page.png: the published page at the editor's width. */
export function keepImages(site, from, to) {
  if (!existsSync(from)) return;
  mkdirSync(to, { recursive: true });
  for (const file of readdirSync(from, { recursive: true })) {
    const kind = String(file).match(/(presentation-editor|presentation-frontend|source|candidate|diff)\.png$/)?.[1];
    if (!kind || /presentation-diff\.png$/.test(file)) continue;
    // A PNG states its width in bytes 16 to 19.
    const width = readFileSync(path.join(from, file)).readUInt32BE(16);
    cpSync(path.join(from, file), path.join(to, `${site}-${{ 'presentation-editor': 'editor', 'presentation-frontend': 'editor-page' }[kind] ?? `${width}-${kind}`}.png`));
  }
}

const percent = (row) => !row ? '' : row.status === 'error' ? 'did not run' : `${(row.mismatch * 100).toFixed(2)}%${row.invalid_blocks ? `, ${row.invalid_blocks} invalid blocks` : ''}`;
const severity = (row) => !row ? -1 : row.status === 'error' ? 2 : row.mismatch ?? 0;
const worstRow = (rows = []) => rows.reduce((worst, row) => severity(row) > severity(worst) ? row : worst, undefined);
const worst = (rows) => severity(worstRow(rows));

/** A Markdown table with one line per site, the largest difference first. */
export function table(rows) {
  const widths = [...new Set(rows.map((row) => row.width))].sort((a, b) => a - b);
  const sites = Map.groupBy(rows, (row) => row.site);
  const showOpened = rows.some((row) => row.opened);
  const all = [...sites.values()];
  const showEditing = rows.some((row) => row.editing);
  const count = (test) => all.filter(test).length;
  return [
    `${sites.size} sites, importer ${rows[0]?.importer}, engine ${rows[0]?.engine}.`,
    '',
    `- Front page exact at every width, and the editor shows it right: **${count((of) => of.every((row) => row.mismatch === 0 && row.editor?.status === 'passed'))}**`,
    `- Front page exact at every width: ${count((of) => of.every((row) => row.mismatch === 0))}`,
    `- Front page within 1% at every width: ${count((of) => of.every((row) => row.status !== 'error' && row.mismatch < 0.01))}`,
    `- Editor shows the page right: ${count((of) => of[0].editor?.status === 'passed')}`,
    ...(rows.some((row) => row.controls) ? [`- Every button that works in the original works in the import: ${count((of) => of.some((row) => row.controls) && of.every((row) => !row.controls || (row.controls.reacts !== undefined && row.controls.works === row.controls.reacts)))}`, `- Script errors the original does not have: ${count((of) => of.some((row) => row.controls?.script_errors?.length))}`] : []),
    ...(showEditing ? editingSummary(sites) : []),
    `- Did not run: ${count((of) => of.some((row) => row.status === 'error'))}`,
    '',
    'The widths and the editor compare the page at rest. Buttons: how many of those that do something in the original also do it in the import. The editor check only finds large differences from the published page.',
    '',
    `| Site | ${widths.map((width) => `${width} px`).join(' | ')} | Editor | Buttons |${showEditing ? ' Editing |' : ''}${showOpened ? ' Opened |' : ''}`,
    `| --- |${' ---: |'.repeat(widths.length)} --- | --- |${showEditing ? ' --- |' : ''}${showOpened ? ' --- |' : ''}`,
    ...[...sites].sort(([, a], [, b]) => worst(b) - worst(a)).map(([site, of]) => `| ${site} | ${widths.map((width) => percent(of.find((row) => row.width === width))).join(' | ')} | ${describeEditor(of[0])} | ${describeButtons(of)} |${showEditing ? ` ${describeEditing(of[0].editing)} |` : ''}${showOpened ? ` ${of[0].opened ?? ''} |` : ''}`),
  ].join('\n');
}

export function combinedTable(removed, browser) {
  const widths = [...new Set([...removed, ...browser].map((row) => row.width))].sort((a, b) => a - b);
  const raw = Map.groupBy(removed, (row) => row.site);
  const opened = Map.groupBy(browser, (row) => row.site);
  const sites = [...new Set([...raw.keys(), ...opened.keys()])].sort((a, b) => worst(opened.get(b) ?? []) - worst(opened.get(a) ?? []) || a.localeCompare(b));
  const at = (rows, width) => rows?.find((row) => row.width === width);
  const cells = (rows) => widths.map((width) => percent(at(rows, width))).join(' | ');
  const count = (mode, test) => [...mode.values()].filter((rows) => widths.every((width) => {
    const row = at(rows, width);
    return row && row.status !== 'error' && row.mismatch != null && test(row.mismatch);
  })).length;
  const counts = (test) => `${count(raw, test)} removed, ${count(opened, test)} browser`;
  const columns = ['Removed worst', 'Browser worst', ...widths.map((width) => `${width} px`)];
  const showEditing = [...removed, ...browser].some((row) => row.editing);
  return [
    `${sites.length} sites, importer ${(browser[0] ?? removed[0])?.importer}, engine ${(browser[0] ?? removed[0])?.engine}.`,
    '',
    `- Front page within 1% at every width: ${counts((mismatch) => mismatch < 0.01)}`,
    `- Front page exact at every width: ${counts((mismatch) => mismatch === 0)}`,
    '',
    ...(showEditing ? editingSummary(raw, opened) : []),
    'Mismatch against the original site. The width columns are browser scores. Blank cells have no score row.',
    '',
    `| Site | ${columns.join(' | ')} | Opened |${showEditing ? ' Editing (removed; browser) |' : ''}`,
    `| --- |${' ---: |'.repeat(columns.length)} --- |${showEditing ? ' --- |' : ''}`,
    ...sites.map((site) => `| ${site} | ${percent(worstRow(raw.get(site)))} | ${percent(worstRow(opened.get(site)))} | ${cells(opened.get(site))} | ${opened.get(site)?.[0].opened ?? ''} |${showEditing ? ` ${describeEditing(raw.get(site)?.[0].editing)}; ${describeEditing(opened.get(site)?.[0].editing)} |` : ''}`),
  ].join('\n');
}

// Match WP Codebox's visual comparison init script. Freeze Date only, not timers.
function installScoreClock(fixedTimestamp) {
  const NativeDate = Date;
  const FrozenDate = function (...args) {
    if (!new.target) return new NativeDate(fixedTimestamp).toString();
    return Reflect.construct(NativeDate, args.length === 0 ? [fixedTimestamp] : args);
  };
  Object.setPrototypeOf(FrozenDate, NativeDate);
  Object.defineProperty(FrozenDate, 'prototype', { value: NativeDate.prototype });
  Object.defineProperty(FrozenDate, 'now', { value: () => fixedTimestamp });
  Object.defineProperty(globalThis, 'Date', { configurable: true, value: FrozenDate });
}

const clockMarker = 'data-ssi-score-clock';
function scoreClock(parse, date) {
  const timestamp = Date.parse(date);
  if (!Number.isFinite(timestamp)) throw new Error('invalid comparison date');
  const script = `(${installScoreClock})(${timestamp});`;
  const locate = (html) => parse(html, { sourceCodeLocationInfo: true });
  return {
    inject(html) {
      const document = locate(html);
      const root = document.childNodes.find((node) => node.tagName === 'html');
      const head = root.childNodes.find((node) => node.tagName === 'head');
      const doctype = document.childNodes.find((node) => node.nodeName === '#documentType');
      const at = head?.sourceCodeLocation?.startTag.endOffset ?? root.sourceCodeLocation?.startTag.endOffset ?? doctype?.sourceCodeLocation.endOffset ?? Number(html.startsWith('\uFEFF'));
      return `${html.slice(0, at)}<script ${clockMarker}>${script}</script>${html.slice(at)}`;
    },
    strip(html) {
      const locations = [];
      function visit(node) {
        if (node.tagName === 'script' && (node.attrs.some(({ name }) => name === clockMarker) || node.childNodes.some(({ value }) => value?.trim() === script))) locations.push(node.sourceCodeLocation);
        node.childNodes?.forEach(visit);
        if (node.content) visit(node.content);
      }
      visit(locate(html));
      for (const { startOffset, endOffset } of locations.sort((a, b) => b.startOffset - a.startOffset)) {
        html = html.slice(0, startOffset) + html.slice(endOffset);
      }
      return html;
    },
  };
}

async function staticFilesArgs(client, root) {
  // Released clients may predate this option. Some print help on stderr.
  const help = await runClient(process.execPath, [client, '--help'], { timeout: 5_000 }).catch((error) => error);
  const option = `${help.stdout ?? ''}\n${help.stderr ?? ''}`.match(/^[ \t]*--static-files(?=[ \t=,]|$)([^\r\n]*)/m);
  if (!option) return [];
  return /^\s*=?\s*(?:<|\[)/.test(option[1]) ? ['--static-files', root] : ['--static-files'];
}

/** Keep the raw fixture for the comparison; override only the import bytes. */
export async function prepareScoreImport(source, work, scripts, client, date = UPLOAD_DATE) {
  if (scripts !== 'browser') return {};
  try {
    let clock;
    const { input, opened } = await prepareUploadImport(source, async (root, parse) => {
      try {
        const output = path.join(work, 'capture');
        clock = date && scoreClock(parse, date);
        const entry = path.resolve(client);
        const staticFiles = await staticFilesArgs(entry, root);
        const capture = (origin) => runClient(process.execPath, [
          entry, origin, '--output', output, '--trusted-origin', origin,
          '--time-budget', '120000', '--route-reserve', '0', '--json', ...staticFiles,
        ], { encoding: 'utf8', maxBuffer: 8 * 1024 * 1024, timeout: 180_000 });
        const { stdout } = await withStaticServer(root, capture, clock?.inject);
        const { websiteDir } = JSON.parse(stdout);
        const website = realpathSync(websiteDir);
        if (!website.startsWith(realpathSync(output) + path.sep) || path.basename(website) !== 'website') throw new Error('invalid captured website directory');
        return path.dirname(website);
      } catch (error) {
        console.warn(`${path.basename(source)}: browser capture failed: ${captureError(error)}`);
        throw error;
      }
    });
    if (opened !== 'captured') return { opened };
    const importFixtureRoot = path.join(work, 'imports');
    const imported = path.join(importFixtureRoot, path.basename(source));
    cpSync(input, imported, { recursive: true });
    if (clock) {
      for (const entry of readdirSync(imported, { recursive: true, withFileTypes: true })) {
        if (!entry.isFile() || !/\.html?$/i.test(entry.name)) continue;
        const file = path.join(entry.parentPath, entry.name);
        const html = readFileSync(file, 'utf8');
        const clean = clock.strip(html);
        if (clean !== html) writeFileSync(file, clean);
      }
    }
    return { opened, importFixtureRoot };
  } catch (error) {
    console.warn(`${path.basename(source)}: browser capture failed: ${captureError(error)}`);
    return { opened: 'failed' };
  }
}

function captureError(error) {
  return error.stderr?.trim().split('\n').find((line) => /error/i.test(line)) || error.message.split('\n')[0];
}

function lastJson(text) {
  const start = text.lastIndexOf('\n{\n');
  try { return JSON.parse(text.slice(start, text.lastIndexOf('}') + 1)); } catch { return undefined; }
}

async function main(argv) {
  if (argv[0] === '--table') {
    console.log(argv[2] ? combinedTable(readScores(argv[1]), readScores(argv[2])) : table(readScores(argv[1])));
    return;
  }
  if (argv[0] === '--compare') {
    console.log(JSON.stringify(compareScores(readScores(argv[1]), readScores(argv[2])), null, 2));
    return;
  }
  // Capture and both compared pages see this date, so dates score the same tomorrow.
  const options = { widths: '390,768,1024,1280,1920', scripts: 'removed', hours: '8', date: UPLOAD_DATE };
  for (let i = 0; i < argv.length; i += 2) options[argv[i].replace(/^--/, '')] = argv[i + 1];
  for (const name of ['sites', 'importer', 'engine', 'wp-codebox-bin', 'out']) if (!options[name]) throw new Error(`--${name} is required`);
  const head = (dir) => execFileSync('git', ['-C', dir, 'rev-parse', '--short=12', 'HEAD'], { encoding: 'utf8' }).trim();
  if (!['removed', 'kept', 'browser'].includes(options.scripts)) throw new Error('--scripts is removed, kept or browser');
  if (options.scripts === 'browser' && !options['capture-client']) throw new Error('--capture-client is required for --scripts browser');
  const suffix = { removed: '', kept: '+scripts', browser: '+browser' }[options.scripts];
  const versions = { scripts: options.scripts, importer: head(options.importer), engine: head(options.engine) };
  mkdirSync(options.out, { recursive: true });
  const file = path.join(options.out, `${versions.importer}+${versions.engine}${suffix}.jsonl`);
  const done = new Set(existsSync(file) ? readScores(file).filter((row) => row.status !== 'error' && row.editing).map((row) => `${row.site}@${row.width}`) : []);
  const deadline = Date.now() + Number(options.hours) * 3_600_000;
  const busy = () => options['pause-while'] && spawnSync('pgrep', ['-f', options['pause-while']]).status === 0;
  const only = options.only?.split(',').filter(Boolean);
  const sites = readdirSync(options.sites, { withFileTypes: true }).filter((entry) => entry.isDirectory() && (!only?.length || only.includes(entry.name)) && existsSync(path.join(options.sites, entry.name, 'index.html'))).map((entry) => entry.name).sort();
  console.log(`scores: ${file}`);
  const widths = options.widths.split(',').map(Number);
  for (const site of sites) {
    if (widths.every((width) => done.has(`${site}@${width}`))) continue;
    while (busy() && Date.now() < deadline) spawnSync('sleep', ['60']);
    if (Date.now() >= deadline) { console.log('out of time; the next run continues here'); return; }
    const work = mkdtempSync(path.join(tmpdir(), 'ssi-score-'));
    try {
      // The matrix only takes real directories, so the site is copied.
      const source = path.join(work, 'sites', site);
      cpSync(path.join(options.sites, site), source, { recursive: true });
      const { opened, importFixtureRoot } = await prepareScoreImport(source, work, options.scripts, options['capture-client'], options.date);
      if (opened) console.log(`${site}: opened ${opened}`);
      const output = path.join(work, 'workload.json');
      const runId = `score-${site}-${Date.now()}`;
      // Press the controls, then edit while the import of this run is still up.
      const controls = path.join(work, 'controls.json'), editingFile = path.join(work, 'editing.json'), wpCodebox = path.join(work, 'wp-codebox');
      writeFileSync(wpCodebox, `#!/bin/sh\nexec ${[process.execPath, path.join(path.dirname(matrix), 'wp-codebox/press-controls.mjs'), options['wp-codebox-bin'], path.join(work, 'sites', site), controls, editingFile].map((part) => `'${part.replaceAll("'", `'\\''`)}'`).join(' ')} "$@"\n`);
      chmodSync(wpCodebox, 0o755);
      const run = spawnSync(process.execPath, [matrix, '--local', '--static-site-importer', options.importer, '--blocks-engine', options.engine, '--fixture-root', path.join(work, 'sites'), ...(importFixtureRoot ? ['--import-fixture-root', importFixtureRoot] : []), '--wp-codebox-bin', wpCodebox, '--batch-size', '1', '--concurrency', '1', '--visual-parity-viewport-width', String(widths[0]), ...(widths.length > 1 ? ['--visual-parity-extra-widths', widths.slice(1).join(',')] : []), '--visual-parity-frozen-time', options.date, '--client-script-policy', options.scripts === 'kept' ? 'isolated_preview' : 'inert', '--allow-stale-override', '--output', output, '--artifact-root', path.join(work, 'artifacts'), '--run-id', runId], { encoding: 'utf8', maxBuffer: Infinity, timeout: 1_800_000 });
      const result = existsSync(output) ? JSON.parse(readFileSync(output, 'utf8')).data?.result?.payload?.scenarios?.[0]?.metadata?.result_summary : undefined;
      const pressed = existsSync(controls) ? JSON.parse(readFileSync(controls, 'utf8')) : null;
      const editing = existsSync(editingFile) ? JSON.parse(readFileSync(editingFile, 'utf8')) : unmeasuredEditing('The import did not reach the editing check.');
      if (options.images) keepImages(site, path.join(work, 'artifacts'), options.images);
      for (const scored of scoreRows(site, widths, lastJson(run.stdout), result?.editor_quality, result?.editor_rendering?.[0], editing)) {
        const row = { ...scored, controls: Array.isArray(pressed) ? pressed.find(({ width }) => width === scored.width) ?? null : pressed, ...versions, ...(opened ? { opened } : {}), at: new Date().toISOString() };
        if (row.status === 'error' && !row.reasons.length) row.reasons = [run.stderr.trim().split('\n').slice(-3).join(' ').slice(0, 300)];
        appendFileSync(file, `${JSON.stringify(row)}\n`);
        console.log(`${site}@${row.width} ${describe(row)}`);
      }
    } finally {
      rmSync(work, { recursive: true, force: true });
    }
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) await main(process.argv.slice(2));
