// wp-login.php focuses and selects the username 200 ms after it loads
// (wp_attempt_focus). When that landed while the password was being typed, the
// password replaced the username, the empty required field blocked the submit,
// and the editor check waited 120 seconds for a login never sent.
import test from 'node:test';
import assert from 'node:assert/strict';
import { loginEditor, submitLogin } from '../editor.mjs';

test('no page task runs between filling the login form and submitting it', async () => {
  const fields = { '#user_login': { value: '' }, '#user_pass': { value: '' } };
  const sent = [];
  fields['#wp-submit'] = { click: () => sent.push([fields['#user_login'].value, fields['#user_pass'].value]) };
  const document = { querySelector: (selector) => fields[selector] };
  let tasks = 0;
  // Playwright serializes the function into the page. Each call into the page
  // is a task, and the page's own timers run between two of them.
  const page = { evaluate: async (fn, arg) => { tasks++; return new Function('document', `return (${fn})`)(document)(arg); } };
  await submitLogin(page, 'admin', 'secret');
  assert.deepEqual(sent, [['admin', 'secret']]);
  assert.equal(tasks, 1);
});

test('a caller can request a site-relative login return path', async () => {
  const page = {
    goto: async (url) => assert.equal(new URL(url).searchParams.get('redirect_to'), '/wp-admin/index.php'),
    url: () => 'http://preview.test/wp-admin/index.php',
  };
  await loginEditor(page, 'http://preview.test', 'admin', 'password', { redirectTo: '/wp-admin/index.php' });
});

test('an authenticated redirect to wp-admin needs no login form submission', async () => {
  const page = {
    goto: async (url) => assert.equal(url, 'http://preview.test/wp-login.php'),
    url: () => 'http://preview.test/wp-admin/',
    evaluate: () => assert.fail('The browser is already authenticated.'),
  };
  await loginEditor(page, 'http://preview.test', 'admin', 'password');
});
