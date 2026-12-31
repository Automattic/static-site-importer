#!/usr/bin/env node
// The developer baseline behind quality.mjs's thresholds: measure the
// templates and patterns of block themes from WordPress.org, and optionally
// imported sites, with the measures the loop's checks use.
//
//   node calibrate.mjs [--wp-cli <command>] [--site <WordPress dir>]... <theme slug>...
//   node calibrate.mjs --corpus <capture dir> <imported site dir> <served URL> [--corpus ...]
//
// --corpus measures the performance limits on frozen corpus sites: each
// captured route's imported page weight against its source page, and the
// import's wall time per page from its receipt (performance.mjs).
//
// Each theme's templates and patterns of 25 or more blocks count as pages.
// Prints, per source, each measure's 50th and 90th percentile and maximum, and
// the site-wide share of literal style values. A theme also prints the counts
// behind the plugin scorecard's design_scale and proportionate_assets limits:
// its palette colors, font sizes and functions.php bytes. A theme argument is
// a WordPress.org slug or a local theme directory.
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { wrapperWeight, styleTokens, QUALITY } from './quality.mjs';
import { captureRoutes } from './checks.mjs';
import { captureBody, fetchBody, measurePage, pageWeight, resourceProducer, siteImportTime, withBrowser } from './performance.mjs';
const { parse } = createRequire(import.meta.url)('@wordpress/block-serialization-default-parser');

const flat = (markup) => {
  const all = [];
  const walk = (list, depth, parent) => list.forEach((b) => {
    if (!b.blockName) return;
    walk(b.innerBlocks, depth + 1, all.push({ name: b.blockName, depth, parent }) - 1);
  });
  walk(parse(markup), 1, -1);
  return all;
};

function themeDir(slug) {
  if (fs.existsSync(path.join(slug, 'style.css'))) return slug;
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'calibrate-'));
  execFileSync('curl', ['-fsSL', '-o', `${dir}/theme.zip`, `https://downloads.wordpress.org/theme/${slug}.zip`]);
  execFileSync('unzip', ['-q', `${dir}/theme.zip`, '-d', dir]);
  return path.join(dir, slug);
}

const themeMarkup = (dir) => ['templates', 'patterns'].flatMap((sub) => {
  const at = path.join(dir, sub);
  return fs.existsSync(at) ? fs.readdirSync(at).filter((f) => /\.(html|php)$/.test(f)).map((f) => fs.readFileSync(path.join(at, f), 'utf8').replace(/<\?php[^]*?\?>/g, 'x')) : [];
});

const themeJson = (dir) => JSON.parse(fs.readFileSync(path.join(dir, 'theme.json'), 'utf8'));

function themeScale(dir) {
  const { color, typography } = themeJson(dir).settings || {};
  const functions = path.join(dir, 'functions.php');
  return { palette_count: color?.palette?.length || 0, font_size_count: typography?.fontSizes?.length || 0, functions_php_bytes: fs.existsSync(functions) ? fs.statSync(functions).size : 0 };
}

let wpCli = ['wp'];
const wp = (site, ...a) => execFileSync(wpCli[0], [...wpCli.slice(1), `--path=${site}`, '--skip-plugins', '--skip-themes', ...a], { encoding: 'utf8', maxBuffer: 64 << 20 });
const siteThemeJson = (site) => themeJson(path.join(site, 'wp-content/themes', wp(site, 'option', 'get', 'stylesheet').trim()));
function siteMarkup(site) {
  return JSON.parse(wp(site, 'post', 'list', '--post_type=page,wp_template,wp_template_part', '--post_status=publish', '--fields=post_content', '--format=json')).map((p) => p.post_content);
}

const percentile = (values, p) => { const s = [...values].sort((a, b) => a - b); return s[Math.min(s.length - 1, Math.floor(p * s.length))]; };
function summarize(label, markups, theme) {
  const pages = markups.map(flat).filter((blocks) => blocks.length >= QUALITY.min_blocks).map((blocks) => {
    const w = wrapperWeight(blocks);
    return { groups_per_leaf: +(w.groups / Math.max(1, w.leaves)).toFixed(2), depth: Math.max(...blocks.map((b) => b.depth)) };
  });
  const tokens = styleTokens(markups.join('\n'), theme);
  console.log(`${label}: ${pages.length} pages, literal style share ${tokens.share}`);
  for (const key of ['groups_per_leaf', 'depth']) if (pages.length) console.log(`  ${key}: p50 ${percentile(pages.map((p) => p[key]), 0.5)}, p90 ${percentile(pages.map((p) => p[key]), 0.9)}, max ${percentile(pages.map((p) => p[key]), 1)}`);
}

const performance = { page_weight_ratio: [], import_wall_ms: [], page_compile_ms: [], peak_memory_bytes: [] };
async function corpusSite(capture, site, url) {
  const producer = resourceProducer(site);
  await withBrowser(async (browser) => { for (const route of captureRoutes(capture)) {
    const [imported, source] = [await measurePage(new URL(route, url).href, fetchBody, browser), await measurePage(new URL(route, 'https://capture.invalid').href, captureBody(capture), browser)];
    if (imported && source) performance.page_weight_ratio.push(pageWeight(imported, source, producer).measure.value);
    console.log(`${site} ${route}: imported ${imported ? `${imported.bytes} B / ${imported.requests} requests` : 'unmeasured'}, source ${source ? `${source.bytes} B / ${source.requests} requests` : 'unmeasured'}`);
  } });
  const time = siteImportTime(site);
  if (time) performance.import_wall_ms.push(time.wall_ms);
  if (time?.page_compile) performance.page_compile_ms.push(time.page_compile.heaviest.value);
  if (time?.peak_memory_bytes) performance.peak_memory_bytes.push(time.peak_memory_bytes);
  console.log(`${site}: import ${time ? `${time.wall_ms} ms over ${time.pages} pages` : 'unmeasured'}`);
}

const argv = process.argv.slice(2);
for (let i = 0; i < argv.length; i++) {
  if (argv[i] === '--wp-cli') wpCli = argv[++i].split(' ');
  else if (argv[i] === '--corpus') { await corpusSite(argv[i + 1], argv[i + 2], argv[i + 3]); i += 3; }
  else if (argv[i] === '--site') { const site = argv[++i]; summarize(site, siteMarkup(site), siteThemeJson(site)); }
  else {
    const dir = themeDir(argv[i]);
    summarize(argv[i], themeMarkup(dir), themeJson(dir));
    console.log(`  scale: ${JSON.stringify(themeScale(dir))}`);
  }
}
for (const [key, values] of Object.entries(performance)) if (values.length) console.log(`${key}: p50 ${percentile(values, 0.5)}, p90 ${percentile(values, 0.9)}, max ${percentile(values, 1)} over ${values.length}`);
console.log(`thresholds: ${JSON.stringify(QUALITY)}`);
