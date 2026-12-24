import assert from 'node:assert/strict';
import test from 'node:test';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { measurePresentation, evaluateEditorPresentation, presentationEvidencePassed, markRestingCanvas, measureSelectedPresentation } from '../lib/editor-presentation.mjs';
import { compareVisualParityPngFiles } from '../lab/fixture-matrix/image-comparison.mjs';
import { captureAlignedRegion } from '../lib/aligned-region-capture.mjs';
import { PNG } from 'pngjs';
import pixelmatch from 'pixelmatch';

test('fractional page origins cannot manufacture editor pixel or dimension mismatches', async () => {
  const browser = await chromium.launch();
  try {
    const pages = await Promise.all([browser.newPage(), browser.newPage()]);
    const captures = [];
    for (const [index, page] of pages.entries()) {
      await page.setContent(`<style>body{margin:0;background:#151515;color:#39ff14;font:15.2px/1.6 Arial}.region{width:260px}input{padding:19.2px;border:1px solid #333;background:#222;color:white}label{display:block}</style><div style="height:${index ? '101.9375' : '101.34375'}px"></div><div class="region" style="color:inherit"><label>Example field</label><input placeholder="Type here"><label>Another field</label><input placeholder="Another value"></div>`);
      const locator = page.locator('.region');
      const originalStyle = await locator.getAttribute('style');
      const originalRect = await locator.boundingBox();
      const capture = await captureAlignedRegion(locator);
      assert.equal(await locator.getAttribute('style'), originalStyle);
      assert.deepEqual(await locator.boundingBox(), originalRect);
      assert.equal(capture.evidence.restored, true);
      captures.push(PNG.sync.read(capture.png));
    }
    assert.equal(captures[0].width, captures[1].width);
    assert.equal(captures[0].height, captures[1].height);
    assert.equal(pixelmatch(captures[0].data, captures[1].data, null, captures[0].width, captures[0].height, { threshold: 0.1 }), 0);
    await pages[1].addStyleTag({ content: '.region{color:red!important}' });
    const changed = PNG.sync.read((await captureAlignedRegion(pages[1].locator('.region'))).png);
    assert.ok(pixelmatch(captures[0].data, changed.data, null, changed.width, changed.height, { threshold: 0.1 }) > 0, 'real styling differences still fail');
    await pages[1].addStyleTag({ content: '.region{transform:scale(.9)}' });
    await assert.rejects(captureAlignedRegion(pages[1].locator('.region')), /untransformed/);
    const host = await browser.newPage();
    await host.setContent('<iframe name="canvas" style="height:100px;width:300px"></iframe>');
    const frame = host.frame('canvas');
    await frame.setContent('<div class="region" style="height:150px">Oversized region</div>');
    await assert.rejects(captureAlignedRegion(frame.locator('.region')), /clipped/);
    await host.locator('iframe').evaluate(element => { element.style.height = '200px'; });
    await captureAlignedRegion(frame.locator('.region'));
  } finally { await browser.close(); }
});

test('imported Jetpack control frames paint inputs and phone shells, not label-containing field wrappers', async () => {
  const fixture = JSON.parse(execFileSync('php', ['tests/fixtures/form-editor-control-frame.php'], { encoding: 'utf8' }));
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    // Model provider defaults with higher specificity than the imported control rule:
    // the editor-only frame must override these without changing frontend priority.
    await page.setContent(`<style>
      .editor-styles-wrapper [data-block]{border:0}
      .editor-styles-wrapper [data-block] input,
      .editor-styles-wrapper [data-block] [data-control="phone"]{border:0;border-radius:0;background:transparent}
      ${fixture.css}
    </style><div class="editor-styles-wrapper">${fixture.html}</div>`);
    for (const [field, control] of [
      ['jetpack/field-email', 'input'],
      ['jetpack/field-telephone', '[data-control="phone"]'],
    ]) {
      const wrapper = page.locator(`[data-block="${field}"]`);
      assert.equal(await wrapper.count(), 1, `${field} was seeded`);
      assert.equal(await wrapper.locator('label').count(), 1, 'label remains outside the control');
      assert.equal(await wrapper.evaluate(node => getComputedStyle(node).borderTopWidth), '0px', `${field} wrapper has no frame`);
      const paint = await wrapper.locator(control).evaluate(node => {
        const style = getComputedStyle(node);
        return [style.borderTopWidth, style.borderTopColor, style.borderRadius, style.backgroundColor];
      });
      assert.deepEqual(paint, ['1px', 'rgb(234, 234, 158)', '40px', 'rgb(81, 91, 42)'], `${field} control paints the frame`);
    }
  } finally { await browser.close(); }
});

test('a painted frame with an option list boxes its control and icon below the caption on both surfaces', async () => {
  const fixture = JSON.parse(execFileSync('php', ['tests/smoke-form-listbox-control-frame.php', '--browser-fixture'], { encoding: 'utf8' }));
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const measure = () => page.evaluate(() => {
      const rect = selector => { const r = document.querySelector(selector).getBoundingClientRect(); return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, height: r.height }; };
      const frame = document.querySelector('.pill');
      const row = getComputedStyle(frame, '::before');
      return { caption: rect('label'), frame: rect('.pill'), control: rect('.entry input'), icon: rect('.trail'), list: rect('.choices'), paint: getComputedStyle(frame).backgroundColor, rowHeight: parseFloat(row.height), rowPaint: row.backgroundColor };
    });
    await page.setContent(`<style>${fixture.source}${fixture.css}</style>${fixture.front}`);
    const front = await measure();
    assert.ok(front.caption.bottom <= front.frame.top, 'front-end caption sits above the painted box');
    assert.equal(front.paint, 'rgb(250, 250, 240)');
    await page.setContent(`<style>${fixture.source}${fixture.editorCss}</style><div class="editor-styles-wrapper">${fixture.editor}</div>`);
    const editor = await measure();
    assert.equal(editor.paint, 'rgba(0, 0, 0, 0)', 'the editor frame does not paint behind the caption');
    assert.equal(editor.rowPaint, 'rgb(250, 250, 240)', 'the editor paints the control row');
    const paintedTop = editor.frame.bottom - 1 - editor.rowHeight;
    assert.ok(editor.caption.bottom <= paintedTop, 'editor caption sits above the painted row');
    for (const [name, surface, top] of [['front end', front, front.frame.top], ['editor', editor, paintedTop]]) {
      assert.ok(surface.control.top >= top && surface.control.bottom <= surface.frame.bottom, `${name} box holds the control`);
      assert.ok(surface.icon.left >= surface.control.right && surface.icon.right <= surface.frame.right && surface.icon.top >= top, `${name} box holds the icon beside the control`);
      assert.equal(surface.list.height, 0, `${name} option list stays hidden`);
    }
  } finally { await browser.close(); }
});

test('imported product image links fill source aspect-ratio boxes without affecting native Woo images', async () => {
  const fixture = JSON.parse(execFileSync('php', ['tests/smoke-woo-product-grid-template.php', '--image-browser-fixture'], { encoding: 'utf8' }));
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage();
    const image = '<img width="256" height="340" alt="Product" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22256%22 height=%22340%22/%3E">';
    // Woo's native linked product-image structure; classes come from the import.
    const box = `<div class="wc-block-components-product-image ${fixture.imageClass}"><a href="/product/">${image}</a></div>`;
    const nativeBox = box.replace(' ssi-item-template-card', '');
    await page.setContent(`<style>${fixture.css}</style><article>${box}</article><aside>${nativeBox}</aside>`);
    await page.locator('img').evaluateAll(images => Promise.all(images.map(img => img.decode())));
    const geometry = await page.locator('article .card-img').evaluate(box => {
      const rect = node => { const r = node.getBoundingClientRect(); return [r.x, r.y, r.width, r.height]; };
      return { box: rect(box), link: rect(box.querySelector('a')), image: rect(box.querySelector('img')), fit: getComputedStyle(box.querySelector('img')).objectFit };
    });
    assert.deepEqual(geometry.link, geometry.box);
    assert.deepEqual(geometry.image, geometry.box);
    assert.equal(geometry.fit, 'cover');
    assert.equal(await page.locator('aside a').evaluate(node => getComputedStyle(node).display), 'inline', 'native Woo blocks outside imported cards are untouched');
  } finally { await browser.close(); }
});

const selectors = selector => Object.fromEntries(['source', 'frontend', 'editor'].map(surface => [surface, selector]));
const map = { schema: 'static-site-importer/editor-presentation-map/v1', targets: [
  { id: 'form', role: 'region', selectors: selectors('form'), containers: selectors('main') },
  { id: 'label', role: 'label', selectors: selectors('label'), containers: selectors('main') },
  { id: 'input', role: 'field', selectors: selectors('input'), containers: selectors('main') },
  { id: 'submit', role: 'submit', selectors: selectors('button'), containers: selectors('main') },
  { id: 'required-indicator', role: 'indicator', optional: true, selectors: selectors('.required'), containers: selectors('main') },
] };
const html = `<!doctype html><style>
body{margin:0;font:16px/24px Arial}main{padding:20px}form{width:400px;margin:auto;display:flex;flex-direction:column}
label{margin-bottom:12px}input{height:48px;box-sizing:border-box}button{width:100%;height:48px;margin-top:20px}
</style><main><form><label for="name">Your name</label><input id="name" placeholder="Name"><button>Send</button></form></main>`;

test('real browser geometry rejects the observed editor defects while the frontend stays correct', async () => {
  const browser = await chromium.launch();
  const output = await mkdtemp(path.join(tmpdir(), 'ssi-editor-presentation-'));
  try {
    const source = await browser.newPage({ viewport: { width: 600, height: 800 } });
    const frontend = await browser.newPage({ viewport: { width: 600, height: 800 } });
    const editor = await browser.newPage({ viewport: { width: 1000, height: 1000 } });
    await source.setContent(html);
    await frontend.setContent(html);
    await editor.setContent('<iframe name="editor-canvas" style="width:600px;height:800px;border:0"></iframe>');
    const frame = editor.frame('editor-canvas');
    await frame.setContent(html);
    const baseline = { source: await measurePresentation(source, map, 'source'), frontend: await measurePresentation(frontend, map, 'frontend'), editor: await measurePresentation(frame, map, 'editor') };
    assert.equal(baseline.editor.viewport.width, 600, 'measure the iframe, not the 1000px browser');
    assert.equal(evaluateEditorPresentation(map, baseline).status, 'passed');
    // A block wrapper around identical label text is not a larger text range.
    await frame.setContent(html.replace('<label for="name">Your name</label>', '<label for="name"><span style="display:block">Your name</span></label>'));
    assert.equal(evaluateEditorPresentation(map, { ...baseline, editor: await measurePresentation(frame, map, 'editor') }).status, 'passed');
    await frame.setContent(html);
    const regionMap = { ...map, targets: [map.targets[0]] };
    const proof = { ...evaluateEditorPresentation(regionMap, baseline), map: regionMap, measurements: baseline, selection_checks: [], artifacts: [] };
    for (const [surface, page] of Object.entries({ source, frontend, editor: frame })) {
      const file = path.join(output, `${surface}.png`);
      await page.locator('form').screenshot({ path: file });
      proof.artifacts.push({ surface, target: 'form', file });
    }
    proof.pixel_comparisons = ['frontend', 'editor'].map(surface => ({ target: 'form', surface, ...compareVisualParityPngFiles(path.join(output, 'source.png'), path.join(output, `${surface}.png`), path.join(output, `${surface}-diff.png`)) }));
    assert.equal(presentationEvidencePassed(proof), true);
    assert.equal(presentationEvidencePassed({ ...proof, artifacts: [] }), false);
    const contradictory = structuredClone(proof);
    contradictory.measurements.editor.targets[0].rect.width += 30;
    assert.equal(presentationEvidencePassed(contradictory), false, 'a passing status cannot conceal bad raw geometry');
    const badPixels = structuredClone(proof);
    badPixels.pixel_comparisons[1].mismatch_ratio = 0.1;
    assert.equal(presentationEvidencePassed(badPixels), false, 'pixel mismatch gates even with identical geometry');

    for (const [css, id, property] of [
      ['form{width:100%}', 'form', 'rect.width'],
      ['label{margin-bottom:-8px}', 'input', 'rect.y'],
      ['button{width:150px}', 'submit', 'rect.width'],
      ['label{font-weight:700}', 'label', 'styles.font-weight'],
    ]) {
      await frame.setContent(`${html}<style>${css}</style>`);
      const result = evaluateEditorPresentation(map, { ...baseline, editor: await measurePresentation(frame, map, 'editor') });
      assert.equal(result.status, 'failed', css);
      assert.ok(result.findings.some(f => f.target === id && f.property === property && f.surface === 'editor'), JSON.stringify(result.findings));
      assert.ok(!result.findings.some(f => f.surface === 'frontend'));
    }
    await frame.setContent(html.replace('</label>', '<span class="required">(required)</span></label>'));
    let result = evaluateEditorPresentation(map, { ...baseline, editor: await measurePresentation(frame, map, 'editor') });
    assert.ok(result.findings.some(f => f.target === 'required-indicator' && f.property === 'unique_match'));
    assert.ok(result.findings.some(f => f.target === 'label' && f.property === 'text'));

    await frame.setContent(`${html}<style>label::after{content:"(required)"}</style>`);
    result = evaluateEditorPresentation(map, { ...baseline, editor: await measurePresentation(frame, map, 'editor') });
    assert.ok(result.findings.some(f => f.target === 'label' && f.property === 'styles.after-content'));
    await frame.setContent(html.replace('</form>', '<span class="required" hidden>(required)</span></form>'));
    assert.equal(evaluateEditorPresentation(map, { ...baseline, editor: await measurePresentation(frame, map, 'editor') }).status, 'passed');

    for (const broken of [html.replace('<input id=', '<input hidden id='), html.replace('</form>', '<input></form>'), html.replace(/<input[^>]*>/, '')]) {
      await frame.setContent(broken);
      result = evaluateEditorPresentation(map, { ...baseline, editor: await measurePresentation(frame, map, 'editor') });
      assert.equal(result.status, 'failed');
      assert.ok(result.findings.some(f => f.target === 'input' && f.kind === 'evidence_gap'));
      assert.ok(result.coverage.matched < result.coverage.expected);
    }
    const wrongWidth = structuredClone(baseline);
    wrongWidth.editor.viewport.width = 1000;
    assert.equal(evaluateEditorPresentation(map, wrongWidth).status, 'failed');
  } finally { await browser.close(); await rm(output, { recursive: true, force: true }); }
});

test('selecting a block may add editor affordances, and nothing else', async () => {
  const browser = await chromium.launch();
  try {
    const source = await browser.newPage({ viewport: { width: 600, height: 800 } });
    const frontend = await browser.newPage({ viewport: { width: 600, height: 800 } });
    const editor = await browser.newPage({ viewport: { width: 1000, height: 1000 } });
    await source.setContent(html);
    await frontend.setContent(html);
    await editor.setContent('<iframe name="editor-canvas" style="width:600px;height:800px;border:0"></iframe>');
    const frame = editor.frame('editor-canvas');
    await frame.setContent(html);
    const baseline = { source: await measurePresentation(source, map, 'source'), frontend: await measurePresentation(frontend, map, 'frontend'), editor: await measurePresentation(frame, map, 'editor') };
    assert.equal(evaluateEditorPresentation(map, baseline).status, 'passed');
    assert.ok((await markRestingCanvas(frame)) > 0);

    // A provider's help-text authoring row is in flow and moves real content.
    await frame.evaluate(() => {
      const hints = document.createElement('div');
      hints.className = 'provider-field-hints';
      hints.style.height = '19.59375px';
      hints.textContent = 'Add help text…';
      document.querySelector('label').after(hints);
    });
    const shifted = await measurePresentation(frame, map, 'editor');
    assert.equal(evaluateEditorPresentation(map, { ...baseline, editor: shifted }, { viewport: 'width' }).status, 'failed', 'an unaccounted affordance still moves content');

    const selected = await measureSelectedPresentation(frame, map);
    assert.deepEqual(selected.affordances.map(row => row.class_name), ['provider-field-hints']);
    assert.equal(Math.round(selected.affordances[0].height * 100) / 100, 19.59);
    assert.equal(evaluateEditorPresentation(map, { ...baseline, editor: selected.measurements }, { viewport: 'width' }).status, 'passed');
    assert.equal(await frame.locator('.provider-field-hints').isVisible(), true, 'neutralization is restored');
    assert.equal(await frame.locator('.provider-field-hints').evaluate(node => node.getAttribute('data-ssi-affordance')), null);

    // Editor chrome may take canvas height; it may never take canvas width.
    const shortCanvas = structuredClone(baseline);
    shortCanvas.editor = structuredClone(selected.measurements);
    shortCanvas.editor.viewport.height -= 46;
    assert.equal(evaluateEditorPresentation(map, shortCanvas, { viewport: 'width' }).status, 'passed');
    assert.equal(evaluateEditorPresentation(map, shortCanvas).status, 'failed', 'a resting canvas still owes exact viewport height');
    shortCanvas.editor.viewport.width -= 1;
    assert.equal(evaluateEditorPresentation(map, shortCanvas, { viewport: 'width' }).status, 'failed');

    // Neutralization never reaches content that existed before selection.
    for (const [css, id, property] of [
      ['label{font-weight:700}', 'label', 'styles.font-weight'],
      ['input{height:60px}', 'input', 'rect.height'],
      ['button{width:150px}', 'submit', 'rect.width'],
    ]) {
      const style = await frame.addStyleTag({ content: css });
      const guarded = await measureSelectedPresentation(frame, map);
      const result = evaluateEditorPresentation(map, { ...baseline, editor: guarded.measurements }, { viewport: 'width' });
      assert.equal(result.status, 'failed', css);
      assert.ok(result.findings.some(finding => finding.target === id && finding.property === property), JSON.stringify(result.findings));
      await style.evaluate(node => node.remove());
    }
    assert.throws(() => evaluateEditorPresentation(map, baseline, { viewport: 'anything' }), /exact or width/);
  } finally { await browser.close(); }
});
