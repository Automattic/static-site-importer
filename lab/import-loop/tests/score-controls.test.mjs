import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { scoreControls } from '../../fixture-matrix/score-controls.mjs';

const menu = (gap) => `<nav id="n" hidden style="display:grid;gap:${gap}px"><a href="/a">Rooms</a><a href="/b">Prices</a></nav>`;
const pages = {
  '/original': `<style>[hidden]{display:none!important}</style><button id="m" aria-expanded="false" onclick="n.hidden=!n.hidden">Menu</button>${menu(20)}
    <button onclick="p.textContent='Second slide'">Next</button><p id="p">First slide</p>
    <button onclick="d.showModal()">Zoom</button><dialog id="d">A large photo</dialog>
    <button onclick="document.body.append('Saved')">Save</button><button onclick="document.body.append('It is')">Is it open?</button><button>Decoration</button><footer><a href="/a">Rooms</a> <a href="/b">Prices</a></footer>`,
  '/import': `<style>[hidden]{display:none!important}</style><div class="wp-block-navigation"><button aria-label="Open menu" onclick="n.hidden=!n.hidden">=</button></div>${menu(2)}
    <button>Next</button><p>First slide</p>
    <button onclick="document.body.append('Something else')">Zoom</button><button onclick="document.body.append('It is')">Is it open?<span aria-hidden="true">+</span></button><button>Decoration</button><footer><a href="/a">Rooms</a> <a href="/b">Prices</a></footer><script>missing(performance.getEntriesByType('navigation')[0].type, new Date().getFullYear() === 2027 || nope)</script>`,
};

test('a control counts only when the original reacts, and says how the import differs', async () => {
  const server = http.createServer((request, response) => response.writeHead(200, { 'content-type': 'text/html' }).end(`<!doctype html><title>t</title>${pages[request.url] ?? ''}`));
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  const at = `http://127.0.0.1:${server.address().port}`;
  try {
    for (const { reacts, works, broken, rows, script_errors } of await scoreControls({ sourceUrl: `${at}/original`, importUrl: `${at}/import` })) {
      assert.deepEqual([reacts, works], [5, 2]);
      assert.deepEqual(script_errors, ['ReferenceError: missing is not defined']);
      assert.deepEqual(broken.map(({ label, state }) => [label, state]), [['Next', 'dead'], ['Zoom', 'opens_something_else'], ['Save', 'missing']]);
      assert.deepEqual(rows.map(({ label, original, imported }) => [label, original - imported]), [['Menu', 18]]);
    }
  } finally {
    server.close();
  }
});
