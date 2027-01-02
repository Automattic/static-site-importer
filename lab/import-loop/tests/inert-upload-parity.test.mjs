import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { checkImport } from '../checks.mjs';

const origin = 'https://example-bakery.test';
const width = 390;
const items = ['Apricot buns', 'Lemon tarts', 'Seeded loaves'];
const page = `<!doctype html><style>
body { margin: 0; font: 16px/24px monospace }
section { height: 200px }
</style><main><div hidden><button>Only pastries</button></div>
${items.map((item) => `<section>${item}</section>`).join('')}</main>
<script>document.querySelector('div').hidden = false;
document.querySelectorAll('section')[2].hidden = true;</script>`;

test('visual parity accepts matching inert upload geometry without excusing a shifted fallback', { timeout: 30_000 }, async (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'inert-parity-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const write = (name, text) => {
    const file = path.join(dir, name);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, typeof text === 'string' ? text : JSON.stringify(text));
    return file;
  };
  const routes = ['/counter/', '/display/'];
  const site = path.join(dir, 'site');
  const source = 'source/example-bakery.test';
  for (const route of routes) {
    write(`${source}/.loop-upload${route}index.html`, page);
    write(`${source}/website${route}index.html`, page.replace(/<script>[\s\S]*<\/script>/, ''));
  }
  write(`${source}/.loop-upload-input`, 'invented-folder\n');
  write(`${source}/capture-receipt.json`, { producer: { name: 'data-liberation', version: '0.67.72' },
    routes: routes.map((route) => ({ path: `website${route}index.html`, url: origin + route })) });
  const view = { viewport: width, profile: 'desktop', state: 'baseline' };
  write(`${source}/fidelity-reference.json`, { entries: routes.map((route) => ({ ...view, route, viewportHeight: 500 })) });
  write('site/wp-content/static-site-importer/run/import-report.json', {});
  write('site/wp-content/static-site-importer/run/materialization-receipt.json', {});
  // A narrow client fixture scores the scripted page and the inert import in
  // Chromium. The second copy has a real text shift at the same document height.
  write('client/capture-engine.bundle.mjs', `
    import fs from 'node:fs';
    import { chromium } from 'playwright';
    export async function checkFidelity({ directory, stage, routes }) {
      if (stage === 'capture') return { pending: [], scores: routes.map(route => ({ ...${JSON.stringify(view)}, route, pass: true, failures: [] })) };
      const scores = [];
      const browser = await chromium.launch();
      try {
        const page = await browser.newPage({ viewport: { width: ${width}, height: 500 } });
        async function read(html) {
          await page.setContent(html);
          return page.evaluate(() => {
            const typography = [], range = document.createRange();
            for (const el of document.querySelectorAll('section, button')) {
              range.selectNodeContents(el);
              const { left, top, width } = range.getBoundingClientRect();
              if (width) typography.push({ key: el.textContent, left: Math.round(left), top: Math.round(top) });
            }
            return { docWidth: document.documentElement.scrollWidth, docHeight: document.documentElement.scrollHeight,
              textChars: document.querySelector('main').innerText.length, typography };
          });
        }
        for (const route of routes) {
          const source = await read(fs.readFileSync(directory + '/.loop-upload' + route + 'index.html', 'utf8'));
          let copy = fs.readFileSync(directory + '/website' + route + 'index.html', 'utf8');
          if (route === '/display/') copy += '<style>section:first-of-type { position: relative; top: 30px }</style>';
          const liberated = await read(copy);
          const from = source.typography.find(t => t.key === 'Apricot buns'), to = liberated.typography.find(t => t.key === from.key);
          const failures = [
            'page height ' + liberated.docHeight + 'px !== source ' + source.docHeight + 'px',
            'text position differs for 1 matched text run(s): source (' + from.left + ',' + from.top + '), copy (' + to.left + ',' + to.top + ')',
            'text ' + liberated.textChars + ' chars !== source ' + source.textChars,
          ];
          scores.push({ ...${JSON.stringify(view)}, route, source, liberated, failures, pass: failures.length === 0 });
        }
      } finally { await browser.close(); }
      return { scores, pending: [] };
    }`);
  const clientEntry = write('client/cli.mjs', '');
  fs.symlinkSync(fileURLToPath(new URL('../../../node_modules', import.meta.url)), path.join(dir, 'client/node_modules'));
  const { result } = await checkImport({ url: `${origin}/`, 'wp-url': 'http://127.0.0.1:1', site,
    source: path.join(dir, 'source'), out: path.join(dir, 'checks'), 'wp-cli': 'false',
    'check-scope': [{ check: 'visual_parity', cells: routes.map((route) => ({ route, width })) }],
  }, { serve: false, clientEntry });
  const occurrences = (subject) => result.findings.find((f) => f.subject === subject)?.occurrences.map((o) => o.source_route).sort();
  assert.deepEqual(occurrences('first_divergence:text_position'), ['/display/']);
  assert.deepEqual(occurrences('text_content'), routes);
  assert.deepEqual(result.visual.find((c) => c.route === '/counter/').scores[0].inert_upload_geometry,
    { height: 600, scripted_height: 500, matched_text_runs: items.length, scripted_controls: 'unavailable' });
  assert.equal(result.visual.find((c) => c.route === '/display/').scores[0].inert_upload_geometry, undefined);
});
