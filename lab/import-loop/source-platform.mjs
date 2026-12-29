// content_on_source_platform: resources an imported page still loads from the
// source site or from the platform that hosts it. They are gone when the owner
// closes the old account. Read from the served page and its stylesheets, like
// page_weight, so an image left behind in `srcset` alone is seen too.
import fs from 'node:fs';
import path from 'node:path';
import { parse } from 'parse5';
import { cssUrls, srcsetUrls } from './changed-routes.mjs';
import { fetchBody, JS_TYPES, resolve } from './performance.mjs';

const CHECK = 'content_on_source_platform';
const ATTRIBUTION = 'source-request-attribution.json';
const MAX_URLS = 10;

// The hosts of each platform, by the id the capture detects, with their
// subdomains. The capture's request attribution lists every host the source
// loaded from, third parties included, so it cannot say that a host such as
// filesusr.com is the platform's. Hosts named after the platform are found
// without an entry when the attribution lists them (platformHosts).
const PLATFORM_HOSTS = {
  wix: ['wixsite.com', 'wixstatic.com', 'wixmp.com', 'filesusr.com', 'parastorage.com'],
  squarespace: ['squarespace.com', 'squarespace-cdn.com', 'sqspcdn.com'],
  shopify: ['shopify.com', 'myshopify.com'],
  webflow: ['webflow.com', 'webflow.io', 'website-files.com'],
  weebly: ['weebly.com', 'weeblycloud.com', 'editmysite.com'],
  duda: ['cdn-website.com'],
  'godaddy-wm': ['wsimg.com'],
  hostinger: ['zyrosite.com'],
  blogger: ['blogger.com', 'blogspot.com', 'googleusercontent.com'],
  'google-sites': ['sites.google.com', 'googleusercontent.com'],
  framer: ['framer.website', 'framer.app', 'framer.ai', 'framerusercontent.com'],
  base44: ['base44.app', 'base44.com'],
};

const under = (host, domain) => host === domain || host.endsWith(`.${domain}`);

// The source's own host first, then its platform's. The platform is the one the
// capture detected, or the one whose table entry holds the source's host.
export function platformHosts({ url, receipt, captureRoot }) {
  const own = new URL(url).hostname.replace(/^www\./, '');
  const detected = receipt.source?.platform;
  const platform = detected && detected !== 'unknown' ? detected
    : Object.keys(PLATFORM_HOSTS).find((id) => PLATFORM_HOSTS[id].some((domain) => under(own, domain))) ?? null;
  const file = path.join(captureRoot, ATTRIBUTION);
  const requested = platform && fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')).origins ?? [] : [];
  const named = requested.map(({ origin }) => new URL(origin).hostname.split('.').slice(-2).join('.')).filter((domain) => domain.startsWith(platform));
  return { platform, hosts: [...new Set([own, ...(PLATFORM_HOSTS[platform] ?? []), ...named])] };
}

const SOURCES = {
  iframe: ['frame', 'src'], frame: ['frame', 'src'], embed: ['frame', 'src'], object: ['frame', 'data'],
  img: ['image', 'src'], image: ['image', 'href'], video: ['video', 'src'], audio: ['audio', 'src'], track: ['video', 'src'],
};
const PRELOADS = { font: 'font', image: 'image', script: 'script', style: 'stylesheet', video: 'video', audio: 'audio', track: 'video' };
const linkKind = ({ rel = '', as = '' }) => {
  const rels = rel.toLowerCase().split(/\s+/);
  if (rels.includes('stylesheet')) return 'stylesheet';
  if (rels.includes('modulepreload')) return 'script';
  if (rels.includes('icon')) return 'image';
  return rels.includes('preload') ? PRELOADS[as.toLowerCase()] : undefined;
};

// A style sheet's resources as `{ kind, urls }`: its imports, one font per
// @font-face, and every other url() as an image. Strings are matched only so
// that a comment or at-rule inside one is not taken for real.
const CSS_PARTS = /\/\*[\s\S]*?\*\/|@font-face\s*\{[^}]*\}|@import\b(?:"[^"]*"|'[^']*'|\([^)]*\)|[^;"'(])*;?|"(?:\\[\s\S]|[^"\\])*"|'(?:\\[\s\S]|[^'\\])*'/gi;
function cssResources(css, base) {
  const found = [];
  const add = (kind, urls) => found.push({ kind, urls: urls.map((url) => resolve(url, base)).filter(Boolean) });
  const rest = css.replace(CSS_PARTS, (part) => {
    if (part.startsWith('/*')) return '';
    if (!part.startsWith('@')) return part;
    if (/^@font-face/i.test(part)) add('font', cssUrls(part));
    else add('stylesheet', cssUrls(part.replace(/^@import\s*(["'])(.*?)\1/i, '@import url($1$2$1)')));
    return '';
  });
  for (const url of new Set(cssUrls(rest))) add('image', [url]);
  return found;
}

// What a page's HTML loads, one `{ kind, urls }` per element: an image with
// five `srcset` candidates is one image. A `<noscript>` body is text to the
// parser and a `<template>` is inert; neither loads.
function pageResources(html, page) {
  const found = [];
  let base = page, based = false;
  const add = (kind, ...urls) => kind && found.push({ kind, urls: urls.map((url) => resolve(url, base)).filter(Boolean) });
  const visit = (node, parent) => {
    const tag = node.tagName;
    const a = Object.fromEntries((node.attrs || []).map(({ name, value }) => [name, value]));
    if (tag === 'base' && a.href != null && !based) { base = resolve(a.href, page) ?? page; based = true; }
    if (SOURCES[tag]) add(SOURCES[tag][0], a[SOURCES[tag][1]], ...(tag === 'img' ? srcsetUrls(a.srcset) : []));
    if (tag === 'video') add('image', a.poster);
    if (tag === 'source') ['video', 'audio'].includes(parent.tagName) ? add(parent.tagName, a.src) : add('image', ...srcsetUrls(a.srcset));
    if (tag === 'input' && a.type?.toLowerCase() === 'image') add('image', a.src);
    if (tag === 'script' && JS_TYPES.test((a.type || '').trim())) add('script', a.src);
    if (tag === 'link') add(linkKind(a), a.href, ...srcsetUrls(a.imagesrcset));
    if (tag === 'style') found.push(...cssResources((node.childNodes || []).map((child) => child.value).join(''), base));
    if (a.style) found.push(...cssResources(a.style, base));
    if (tag === 'iframe' && a.srcdoc != null) found.push(...pageResources(a.srcdoc, base));
    for (const child of node.childNodes || []) visit(child, node);
  };
  visit(parse(html));
  return found;
}

// One finding per route, kind and platform host, counted by resource. A font
// is advisory: without it the text still shows. A route that is not served, or
// whose own stylesheet could not be read, is unmeasured. A stylesheet that
// answers 4xx loads nothing for a visitor either.
export async function sourcePlatformFindings({ url, wpUrl, captureRoot, receipt, routes, importedRoutes = new Map() }) {
  const { platform, hosts } = platformHosts({ url, receipt, captureRoot });
  const origin = new URL(wpUrl).origin;
  const domainOf = (at) => (new URL(at).origin === origin ? undefined : hosts.find((domain) => under(new URL(at).hostname, domain)));
  const findings = [], failures = new Map(), sheets = new Map();
  const sheet = (at) => {
    if (!sheets.has(at)) sheets.set(at, fetchBody(at, failures).then((body) => (body ? cssResources(body.toString('utf8'), at) : null)));
    return sheets.get(at);
  };
  for (const sourceRoute of routes) {
    const route = importedRoutes.get(sourceRoute) ?? sourceRoute;
    const finding = (subject, evidence, rest) => findings.push({ stage: 'materialization', check: CHECK, subject, route, source_route: sourceRoute, evidence, ...rest });
    const page = new URL(route, wpUrl).href;
    const html = await fetchBody(page, failures);
    if (!html) { finding('source_platform', { route, error: failures.get(page) }, { measured: false }); continue; }
    const resources = pageResources(html.toString('utf8'), page);
    // Stylesheets the import serves, and those they import, each once a page.
    const read = new Set(), unread = [];
    for (const { kind, urls } of resources) {
      if (kind !== 'stylesheet') continue;
      for (const at of urls) {
        if (read.has(at) || new URL(at).origin !== origin) continue;
        read.add(at);
        const nested = await sheet(at);
        if (nested) resources.push(...nested);
        else if (!/^HTTP 4/.test(failures.get(at))) unread.push({ url: at, error: failures.get(at) });
      }
    }
    const left = resources.map(({ kind, urls }) => ({ kind, urls: urls.filter(domainOf) })).filter(({ urls }) => urls.length);
    for (const [subject, group] of Map.groupBy(left, (resource) => `${resource.kind} on ${domainOf(resource.urls[0])}`)) {
      finding(subject, { count: group.length, urls: [...new Set(group.flatMap(({ urls }) => urls))].slice(0, MAX_URLS) },
        { owner_repo: 'data-liberation-agent', ...(group[0].kind === 'font' ? { severity: 'advisory' } : {}) });
    }
    if (unread.length) finding('source_platform', { route, unread }, { measured: false });
  }
  return { findings, coverage: { platform, hosts }, measured: !findings.some((f) => f.measured === false) };
}
