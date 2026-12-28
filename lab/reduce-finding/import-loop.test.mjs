import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { coreHtmlFindings } from '../import-loop/core-html.mjs';

const root = path.resolve(import.meta.dirname, '../..');

test('import continues only when the capture client kept a capture', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'preview-import-'));
  try {
    const engine = path.join(dir, 'engine');
    fs.mkdirSync(path.join(engine, 'php-transformer'), { recursive: true });
    fs.writeFileSync(path.join(engine, 'php-transformer', 'example.php'), '<?php');
    fs.writeFileSync(path.join(dir, 'gh'), `#!/bin/bash
case "$1 $2" in
  'auth token') echo example-token ;;
  'api repos/Automattic/data-liberation-agent/releases?per_page=10') echo https://example.org/data-liberation.tgz ;;
  'api repos/Automattic/static-site-importer/releases?per_page=10') echo v-example ;;
  'release download')
    # The release zip whose plugin header names the tag; write it to the -O path.
    while [[ $# -gt 0 && "$1" != -O ]]; do shift; done
    php -r '$z = new ZipArchive(); $z->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE); $z->addFromString("static-site-importer/static-site-importer.php", "<?php\n/**\n * Version: example\n */\n"); $z->close();' "$2" ;;
  *) exit 1 ;;
esac
`, { mode: 0o755 });
    fs.writeFileSync(path.join(dir, 'git'), `#!/bin/bash
case "$3" in
  fetch) exit 0 ;;
  rev-parse) echo example-engine-sha ;;
  archive) tar -cf - -C "$ENGINE_ROOT" php-transformer ;;
  *) exit 1 ;;
esac
`, { mode: 0o755 });
    fs.writeFileSync(path.join(dir, 'bash'), `#!/bin/bash
if [[ "$1" == */gates/reimport.sh ]]; then
  [[ -f "$SSI_ZIP" ]] || exit 1
  mkdir -p "$4"
  echo reimported >> "$START_LOG"
  echo http://localhost:9000
  exit 0
fi
exec /bin/bash "$@"
`, { mode: 0o755 });
    fs.writeFileSync(path.join(dir, 'curl'), `#!/bin/bash
while [[ $# -gt 0 && "$1" != --output ]]; do shift; done
[[ "$1" == --output && -n "$2" ]] || exit 1
tar -czf "$2" -C "$ENGINE_ROOT" php-transformer
`, { mode: 0o755 });
    // The first attempt can fail before export. The retry must reuse its work.
    fs.writeFileSync(path.join(dir, 'npx'), `#!/bin/bash
# Match the Playwright launcher after npx's options, then read its output flag.
while [[ $# -gt 0 && "$1" != -- ]]; do shift; done
[[ "$1" == -- && "$2" == node && "$3" == */playwright.mjs && "$4" == data-liberation ]] || exit 1
shift 4
while [[ $# -gt 0 && "$1" != --output ]]; do shift; done
[[ "$1" == --output && -n "$2" ]] || exit 1
if [[ "$CREATE_CAPTURE" == yes ]]; then
  mkdir -p "$2/example.org"
  if [[ "$*" == *--resume* && -f "$2/example.org/browser-state" ]]; then
    echo '{}' > "$2/example.org/capture-receipt.json"
    echo resumed_capture
    exit 0
  fi
  touch "$2/example.org/browser-state"
fi
exit 1
`, { mode: 0o755 });
    const site = path.join(dir, 'loop-p2');
    // The earlier pass's Studio site stops; another slug's loop keeps its site.
    for (const pass of ['loop-p1', 'other-p1']) {
      fs.mkdirSync(path.join(dir, pass, 'site'), { recursive: true });
      fs.writeFileSync(path.join(dir, pass, 'site', 'wp-config.php'), '<?php');
    }
    // The loop's Studio (studio.sh's IMPORT_LOOP_STUDIO seam) logs each call.
    fs.writeFileSync(path.join(dir, 'studio'), '#!/bin/bash\necho "$*" >> "$STUDIO_LOG"\n', { mode: 0o755 });
    const output = path.join(dir, 'output.json');
    const wordpress = '7.1.5';
    const env = { ...process.env, PATH: `${dir}:${process.env.PATH}`, HOMEBOY_STEP_OUTPUT: output, START_LOG: path.join(dir, 'starts'), STUDIO_LOG: path.join(dir, 'studio.log'), IMPORT_LOOP_STUDIO: path.join(dir, 'studio'), IMPORT_LOOP_STUDIO_HOME: path.join(dir, 'studio-home'), IMPORT_LOOP_WP_VERSION: wordpress, ENGINE_ROOT: engine, CREATE_CAPTURE: 'yes' };
    const capture = path.join(dir, 'capture');
    const runCapture = (environment = env, pass = site) => spawnSync('/bin/bash', ['lab/import-loop/capture-step.sh', 'HTTPS://EXAMPLE.ORG:443#top', pass, capture], { cwd: root, env: environment, encoding: 'utf8' });
    const runImport = (environment = env, kept = capture) => spawnSync('/bin/bash', ['lab/import-loop/import-step.sh', 'https://example.org/', site, kept, engine], { cwd: root, env: environment, encoding: 'utf8' });
    const first = runCapture();
    assert.equal(first.status, 1, first.stderr);
    assert.ok(!fs.existsSync(capture));
    assert.ok(!fs.existsSync(env.START_LOG));
    const retry = runCapture();
    assert.equal(retry.status, 0, retry.stderr);
    assert.ok(retry.stderr.includes(`resuming capture in ${site}-capture-source`));
    assert.match(retry.stderr, /resumed_capture/);
    assert.equal(JSON.parse(fs.readFileSync(output)).url, 'https://example.org/');
    const preserved = runImport();
    assert.equal(preserved.status, 0, preserved.stderr);
    assert.deepEqual(JSON.parse(fs.readFileSync(output)), {
      imported: true, wordpress, url: 'https://example.org/', site: `${site}/site`, site_url: 'http://localhost:9000', log: `${site}/reimport.log`, source: `${site}/source`,
      wp_cli: `${root}/lab/import-loop/studio.sh wp`, blocks_engine: 'example-engine-sha', ssi_zip: `${site}/static-site-importer.zip`, ssi_release: 'vexample',
    });
    assert.equal(fs.readFileSync(env.START_LOG, 'utf8'), 'reimported\n');
    assert.equal(fs.readFileSync(env.STUDIO_LOG, 'utf8'), `site stop --path ${path.join(dir, 'loop-p1', 'site')}\n`);
    const { HOMEBOY_STEP_OUTPUT: _, ...byHand } = env;
    byHand.CREATE_CAPTURE = 'no';
    const missing = runCapture(byHand, `${site}-other`);
    assert.equal(missing.status, 1, missing.stderr);
    assert.match(missing.stderr, /the capture client kept no capture/);
    const noReceipt = runImport(byHand, path.join(dir, 'missing'));
    assert.equal(noReceipt.status, 1, noReceipt.stderr);
    assert.match(noReceipt.stderr, /no capture receipt/);
    const manual = runImport(byHand);
    assert.equal(manual.status, 0, manual.stderr);
    assert.equal(JSON.parse(manual.stdout).site_url, 'http://localhost:9000');
    assert.equal(fs.readFileSync(env.START_LOG, 'utf8'), 'reimported\nreimported\n');
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});
test('core HTML findings retain evidence and stable subjects, with route fallback', () => {
  const diagnostic = { type: 'core_html_block', tag_name: 'p', reason_code: 'generated_document_contains_core_html', selector: 'p.source-123', source_path: 'posts/page-home.post_content', html_excerpt: '<p>Example</p>' };
  const findings = coreHtmlFindings({ diagnostics: [diagnostic] }, ['/', '/contact/']);
  assert.equal(findings.length, 1);
  assert.equal(findings[0].route, '/');
  assert.equal(findings[0].stage, 'editability');
  assert.equal(findings[0].check, 'core_html_block_count');
  assert.deepEqual(findings[0].evidence, { selector: diagnostic.selector, source_path: diagnostic.source_path, html_excerpt: diagnostic.html_excerpt });
  assert.equal(coreHtmlFindings({ diagnostics: [{ ...diagnostic, selector: 'p.source-456' }] }, ['/'])[0].subject, findings[0].subject);
  assert.equal(coreHtmlFindings({ diagnostics: [{ ...diagnostic, source_path: 'posts/page-contact.post_content' }] }, ['/', '/contact/'])[0].route, '/contact/');
  assert.equal(coreHtmlFindings({ diagnostics: [{ ...diagnostic, source_path: 'unknown' }] }, ['/', '/contact/']).length, 2);
});

test('predicate counts materialized remnants, not the engine form fallback', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'core-html-'));
  try {
    const candidate = path.join(dir, 'index.html');
    const transformer = path.join(root, 'vendor/automattic/blocks-engine-php-transformer');
    const run = (trap, body = `<form action="/submit" method="post"><label>Email <input type="email" name="email"></label>${trap}<button type="submit">Send</button></form>`) => {
      fs.writeFileSync(candidate, `<!doctype html><html><head><title>Contact</title></head><body>${body}</body></html>`);
      return spawnSync('node', ['lab/import-loop/predicates/core_html_block_count.mjs', transformer, candidate], {
        cwd: root, encoding: 'utf8', env: { ...process.env, WORDPRESS_PATH: dir, WP_CLI: `php ${root}/tests/fixtures/core-html-predicate-wp.php`, PREDICATE_TARGET: '{"subject":"P:generated_document_contains_core_html"}' },
      });
    };
    // core/html outside a materialized form has another owner: reduction must not drift onto it.
    const loose = run('', '<p><input></p>');
    assert.equal(loose.status, 1, loose.stderr);
    const clean = run('');
    assert.equal(clean.status, 1, clean.stderr);
    // The current materializer already suppresses optional hidden controls.
    // Do not count the engine's whole-form fallback as leftover core/html.
    const hidden = run('<p style="display:none"><label>Optional field <input name="extra-field"></label></p>');
    assert.equal(hidden.status, 1, hidden.stderr);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});

test('block predicate sees blocks the importer emits inside a materialized form', () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'form-blocks-'));
  try {
    const candidate = path.join(dir, 'index.html');
    const transformer = path.join(root, 'vendor/automattic/blocks-engine-php-transformer');
    const run = (fields, subject) => {
      fs.writeFileSync(candidate, `<!doctype html><html><head><title>Contact</title></head><body><form action="/submit" method="post">${fields}<button type="submit">Send</button></form></body></html>`);
      return spawnSync('node', ['lab/import-loop/predicates/non_core_block.mjs', transformer, candidate], {
        cwd: root, encoding: 'utf8', env: { ...process.env, WORDPRESS_PATH: dir, WP_CLI: `php ${root}/tests/fixtures/core-html-predicate-wp.php`, PREDICATE_TARGET: JSON.stringify({ subject }) },
      }).status;
    };
    const wrapped = '<input type="hidden" name="form-name" value="contact"><div class="field"><label>Email <input type="email" name="email"></label></div>';
    const plain = '<label>Email <input type="email" name="email"></label>';
    // Controls lower to provider blocks and wrappers to native core/groups.
    // Keep a positive assertion on the materialized provider form: the engine
    // emits the whole form as core/html, not this contact-form block.
    assert.equal(run(wrapped, 'contact-form'), 0);
    assert.equal(run(plain, 'contact-form'), 0);
    assert.equal(run(wrapped, 'authored-input'), 1);
    assert.equal(run(plain, 'authored-input'), 1);
    assert.equal(run(wrapped, 'layout-shell@div'), 1);
    assert.equal(run(plain, 'layout-shell@div'), 1);
  } finally { fs.rmSync(dir, { recursive: true, force: true }); }
});
