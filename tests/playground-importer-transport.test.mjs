import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { JSDOM } from 'jsdom';

const script = await readFile(new URL('../demos/playground-importer/blocks/importer/view.js', import.meta.url), 'utf8');
for (const transport of ['fetch', 'playground', 'other-playground']) {
  test(`import continuation carries the fresh-runtime checkpoint through ${transport}`, async () => {
    const dom = new JSDOM(`<div data-static-site-importer data-static-site-importer-rest-url="https://example.test/scope:one/wp-json/static-site-importer/v1/imports" data-static-site-importer-nonce="nonce"><textarea data-static-site-importer-source-html>&lt;main&gt;Source&lt;/main&gt;</textarea><button data-static-site-importer-submit>Import</button><div data-static-site-importer-status><div data-static-site-importer-progress></div><textarea data-static-site-importer-report></textarea></div></div>`, { url: 'https://example.test/scope:one/import/', runScripts: 'outside-only' });
    const { window } = dom;
    const bodies = [];
    const handle = async (options) => {
      assert.equal(options.headers['X-WP-Nonce'], 'nonce');
      bodies.push(JSON.parse(options.body));
      if (bodies.length === 1) return { success: true, continuation: true, import_id: 'run', result: { runtime_lifecycle_checkpoint: 'checkpoint', fresh_runtime: { request_id: 'prepared-request' } } };
      if (bodies.length === 2) return { success: true, continuation: true, import_id: 'run', continuation_reason: 'deadline_exhausted' };
      return { success: false, error: { code: 'test_complete', message: 'End of transport probe.' } };
    };
    window.Response = Response;
    window.TextEncoder = TextEncoder;
    window.fetch = async (_url, options) => {
      assert.notEqual(transport, 'playground', 'Matching Playground must use its supported request API');
      return Response.json(await handle(options));
    };
    if (transport !== 'fetch') {
      window.playground = {
        absoluteUrl: Promise.resolve(`https://example.test/scope:${transport === 'playground' ? 'one' : 'two'}`),
        request: async (options) => {
          assert.equal(transport, 'playground', 'Another Playground instance must never receive this import');
          return { httpStatusCode: 200, bytes: new TextEncoder().encode(JSON.stringify(await handle({ ...options, body: new TextDecoder().decode(options.body) }))) };
        },
      };
    }
    try {
      window.eval(script);
      window.document.querySelector('[data-static-site-importer-source-html]').value = '<main>Source</main>';
      window.document.querySelector('button').click();
      for (let attempt = 0; attempt < 100 && bodies.length < 3; attempt++) await new Promise(resolve => setTimeout(resolve, 5));
      assert.equal(bodies.length, 3);
      for (const body of bodies.slice(1)) {
        assert.deepEqual(body.source, { type: 'files', import_id: 'run' });
        assert.equal(body.runtime_lifecycle_phase, 'resume');
        assert.equal(body.runtime_lifecycle_checkpoint, 'checkpoint');
        assert.equal(body.runtime_lifecycle_request_id, 'prepared-request');
      }
      assert.equal(window.location.pathname, '/scope:one/import/');
    } finally {
      window.close();
    }
  });
}

test('submit is disabled from the click until the report is written', async () => {
  const dom = new JSDOM(`<div data-static-site-importer data-static-site-importer-rest-url="https://example.test/wp-json/static-site-importer/v1/imports" data-static-site-importer-nonce="nonce"><textarea data-static-site-importer-source-html></textarea><button data-static-site-importer-submit>Import</button><div data-static-site-importer-status><div data-static-site-importer-progress></div><textarea data-static-site-importer-report></textarea></div></div>`, { url: 'https://example.test/import/', runScripts: 'outside-only' });
  const { window } = dom;
  let release;
  const gate = new Promise((resolve) => { release = resolve; });
  let calls = 0;
  window.Response = Response;
  window.TextEncoder = TextEncoder;
  window.fetch = async () => {
    calls++;
    await gate;
    return Response.json({ success: false, error: { code: 'static_site_importer_missing_entrypoint', message: 'The ZIP must include an index.html entry document.' } });
  };
  try {
    window.eval(script);
    const submit = window.document.querySelector('button');
    const report = window.document.querySelector('[data-static-site-importer-report]');
    window.document.querySelector('[data-static-site-importer-source-html]').value = '<main>Source</main>';
    submit.click();
    // Anything that waits for the button to re-enable must find a finished
    // report, so the button has to be disabled before any async source read.
    assert.equal(submit.disabled, true, 'Submit must be disabled synchronously on click');
    submit.click();
    for (let attempt = 0; attempt < 100 && calls < 1; attempt++) await new Promise((resolve) => setTimeout(resolve, 5));
    assert.equal(report.value, '', 'No report exists while the request is in flight');
    release();
    for (let attempt = 0; attempt < 100 && submit.disabled; attempt++) await new Promise((resolve) => setTimeout(resolve, 5));
    assert.equal(submit.disabled, false);
    assert.equal(calls, 1, 'A second click while busy must not start another import');
    assert.equal(JSON.parse(report.value).error.code, 'static_site_importer_missing_entrypoint');
  } finally {
    window.close();
  }
});

const importer = (body, answer) => {
  const dom = new JSDOM(`<div data-static-site-importer data-static-site-importer-rest-url="https://example.test/wp-json/static-site-importer/v1/imports" data-static-site-importer-samples-url="https://example.test/samples/" data-static-site-importer-nonce="nonce">${body}<button data-static-site-importer-submit>Import</button><div data-static-site-importer-status hidden><p data-static-site-importer-progress></p><div data-static-site-importer-result hidden><a data-static-site-importer-view-site></a><ul data-static-site-importer-notes></ul></div><textarea data-static-site-importer-report></textarea></div></div>`, { url: 'https://example.test/import/', runScripts: 'outside-only' });
  const { window } = dom;
  const sent = [];
  window.Response = Response;
  window.TextEncoder = TextEncoder;
  window.Element.prototype.scrollIntoView = () => {};
  window.fetch = async (url, options) => {
    if (String(url).startsWith('https://example.test/samples/')) {
      return String(url).endsWith('/shop.zip') ? { ok: true, blob: async () => new window.Blob(['sample bytes']) } : { ok: false };
    }
    sent.push(JSON.parse(options.body));
    return Response.json(answer);
  };
  window.eval(script);
  const find = (name) => window.document.querySelector(`[data-static-site-importer-${name}]`);
  const submit = async () => {
    find('submit').click();
    for (let attempt = 0; attempt < 200 && find('submit').disabled; attempt++) await new Promise((resolve) => setTimeout(resolve, 5));
    assert.equal(find('submit').disabled, false);
  };
  return { window, sent, find, submit };
};
const conversion = (chosen) => ['original_html', 'blocks'].map((value) => `<input type="radio" name="c" value="${value}" data-static-site-importer-conversion ${value === chosen ? 'checked' : ''}>`).join('');
const sample = (id) => `<input type="radio" name="s" value="${id}" data-static-site-importer-sample checked>`;
const finished = (codes = []) => ({ success: true, result: { page_count: 2, import_report_summary: { diagnostics: codes.map((code) => ({ code, message: `About ${code}.`, ...(code.endsWith('left_alone') ? { advice: 'Look at the form.' } : {}) })) } } });

test('a sample design is imported as its ZIP, in the chosen way, and then linked', async () => {
  const page = importer(conversion('original_html') + sample('shop'), finished(['static_site_importer_original_html_forms_connected', 'unrelated']));
  try {
    await page.submit();
    assert.equal(page.sent.length, 1);
    assert.equal(page.sent[0].conversion, 'original_html');
    assert.equal(page.sent[0].overwrite, true, 'Trying the same design both ways must work');
    assert.equal(page.sent[0].source.archive.path, 'shop.zip');
    assert.equal(atob(page.sent[0].source.archive.content_base64), 'sample bytes');
    assert.equal(page.find('result').hidden, false);
    assert.match(page.find('progress').textContent, /Pages imported: 2/);
    assert.equal(page.find('notes').children.length, 1);
    assert.match(page.find('notes').textContent, /does not send email/, 'A connected form must not promise mail in Playground');
    assert.equal(page.window.location.pathname, '/import/');
  } finally {
    page.window.close();
  }
});

test('the normal conversion asks for nothing special', async () => {
  const page = importer(conversion('blocks') + sample('shop'), finished());
  try {
    await page.submit();
    assert.equal('conversion' in page.sent[0], false);
    assert.equal(page.find('notes').children.length, 0);
  } finally {
    page.window.close();
  }
});

test('what an import could not do is said next to its links', async () => {
  const codes = ['static_site_importer_original_html_forms_not_connected', 'static_site_importer_original_html_unavailable', 'original_html_form_left_alone', 'original_html_article_lists_fixed'];
  const page = importer(conversion('original_html') + sample('shop'), finished(codes));
  try {
    await page.submit();
    const notes = [...page.find('notes').children].map((note) => note.textContent);
    assert.equal(notes.length, 3, 'A row without advice leaves nothing to decide');
    notes.forEach((note, index) => assert.match(note, new RegExp(`About ${codes[index]}`)));
    assert.match(notes[2], /Look at the form/);
    assert.match(notes[0], /does not work in this Playground/);
  } finally {
    page.window.close();
  }
});

test('a sample that cannot be loaded says so and imports nothing', async () => {
  const page = importer(conversion('original_html') + sample('missing'), finished());
  try {
    await page.submit();
    assert.equal(page.sent.length, 0);
    assert.match(page.find('progress').textContent, /could not be loaded/);
    assert.equal(page.find('result').hidden, true);
  } finally {
    page.window.close();
  }
});

test('a public address is offered for the normal conversion only', () => {
  const page = importer(`${conversion('original_html')}<input data-static-site-importer-source-url><p hidden data-static-site-importer-kept-notice></p>`, finished());
  try {
    assert.equal(page.find('source-url').disabled, true);
    assert.equal(page.find('kept-notice').hidden, false);
    const normal = page.window.document.querySelector('[value="blocks"]');
    normal.checked = true;
    normal.dispatchEvent(new page.window.Event('change'));
    assert.equal(page.find('source-url').disabled, false);
    assert.equal(page.find('kept-notice').hidden, true);
  } finally {
    page.window.close();
  }
});

test('a design whose address is taken by an earlier one points to an empty WordPress', async () => {
  const page = importer(conversion('original_html') + sample('shop'), { success: false, error: { code: 'static_site_importer_original_html_address_taken', message: 'The address [path] already belongs to another page (22).' } });
  try {
    await page.submit();
    assert.match(page.find('progress').textContent, /in a new tab for an empty WordPress/);
    assert.equal(page.find('result').hidden, true);
  } finally {
    page.window.close();
  }
});

test('dropped files replace what was chosen before, and are named', async () => {
  const page = importer(conversion('original_html') + sample('shop') + '<input type="file" data-static-site-importer-source-files><fieldset data-static-site-importer-dropzone></fieldset><p hidden data-static-site-importer-selected></p>', finished());
  const { window } = page;
  const drop = async (files) => {
    const event = new window.Event('drop', { cancelable: true });
    event.dataTransfer = { files };
    page.find('dropzone').dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    await new Promise((resolve) => setTimeout(resolve, 5));
  };
  try {
    const input = page.find('source-files');
    let chosen = [new window.File(['zip'], 'first.zip')];
    Object.defineProperty(input, 'files', { get: () => chosen });
    Object.defineProperty(input, 'value', { set: () => { chosen = []; } });
    input.dispatchEvent(new window.Event('change'));
    assert.equal(page.find('selected').textContent, 'Chosen: first.zip');
    await drop([]);
    assert.equal(page.find('selected').textContent, 'Chosen: first.zip', 'Dropping something else changes nothing');
    await drop([new window.File(['<h1>A</h1>'], 'index.html'), new window.File(['a{}'], 'site.css')]);
    assert.equal(page.find('selected').textContent, '2 files chosen: index.html, site.css');
    assert.equal(page.find('selected').hidden, false);
    assert.equal(page.find('sample').checked, false);
    await page.submit();
    assert.deepEqual(page.sent[0].source.files.map((file) => file.path), ['index.html', 'site.css']);
    assert.equal(page.sent[0].source.archive, null, 'The ZIP chosen before is not sent');
  } finally {
    window.close();
  }
});

test('the demo says next to its button that importing again replaces edits', async () => {
  const block = await readFile(new URL('../demos/playground-importer/includes/block.php', import.meta.url), 'utf8');
  assert.match(block, /replaces its pages here, with the changes you made in them[^\n]*\n\s*<button[^>]*data-static-site-importer-submit/);
});
